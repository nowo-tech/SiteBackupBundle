<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Unit\Engine;

use DateTimeImmutable;
use Nowo\SiteBackupBundle\Backup\BackupArchiver;
use Nowo\SiteBackupBundle\Event\RemoteBackupPrunedEvent;
use Nowo\SiteBackupBundle\Event\RemoteBackupUploadedEvent;
use Nowo\SiteBackupBundle\Exception\RemoteTargetException;
use Nowo\SiteBackupBundle\Model\BackupArtifact;
use Nowo\SiteBackupBundle\Model\BackupOptions;
use Nowo\SiteBackupBundle\Remote\BackupRemoteTargetInterface;
use Nowo\SiteBackupBundle\Remote\InMemoryRemoteTarget;
use Nowo\SiteBackupBundle\Remote\RemoteBackupPublisher;
use Nowo\SiteBackupBundle\Remote\RemoteObject;
use Nowo\SiteBackupBundle\Remote\RemoteStream;
use Nowo\SiteBackupBundle\Remote\VerifyMode;
use Nowo\SiteBackupBundle\Retention\RetentionPolicy;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

use function array_fill;
use function count;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function iterator_to_array;
use function json_decode;
use function stream_get_contents;
use function stream_get_meta_data;
use function stream_set_timeout;
use function stream_socket_pair;
use function strlen;
use function substr;

use const DATE_ATOM;
use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;

final class RemotePublisherTest extends TestCase
{
    private string $root;
    private MockClock $clock;
    private BackupArchiver $archiver;

    /** @var list<object> */
    private array $events = [];

    protected function setUp(): void
    {
        $this->root = EngineFixtures::tempDir('sbb-remote-');
        // Relative to the real time: InMemoryRemoteTarget stamps uploads with the wall clock, and orphans() compares
        // those stamps with this clock (a fixed date turned the orphan assertions into a time bomb on 2026-11-08).
        $this->clock = new MockClock(new DateTimeImmutable('-1 day'));
        (new Filesystem())->mkdir($this->root . '/project/config');
        file_put_contents($this->root . '/project/config/app.yaml', 'a: b');
        $this->archiver = new BackupArchiver($this->root . '/project', $this->root . '/storage', ['config'], [], null, 60, clock: $this->clock);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    public function testPublishVerifiesAndWritesASidecarWithoutLocalPaths(): void
    {
        $target   = new InMemoryRemoteTarget();
        $artifact = $this->archiver->create(new BackupOptions(label: 'Nightly', extraMeta: ['plan' => 'p1']));

        $stored = $this->publisher()->publish($artifact, $target, 'backups/prod/', 'backups/prod/2026/11/a.tar.gz', ['beacon-run' => 'r1'], VerifyMode::FullRehash);

        self::assertSame($artifact->getSizeBytes(), $stored->sizeBytes);
        self::assertSame($artifact->getArchiveSha256(), $stored->metadata['nowo-sha256']);
        self::assertSame('r1', $stored->metadata['beacon-run']);
        self::assertSame('0', $stored->metadata['nowo-encrypted']);
        $sidecarStream = $target->openRead('backups/prod/2026/11/a.tar.gz' . RemoteBackupPublisher::SIDECAR_SUFFIX);
        $raw           = (string) stream_get_contents($sidecarStream);
        $sidecar       = json_decode($raw, true);
        self::assertIsArray($sidecar);
        self::assertSame($artifact->getId(), $sidecar['id']);
        self::assertSame(['plan' => 'p1'], $sidecar['extra_meta']);
        self::assertStringNotContainsString($this->root, $raw, 'no local paths in the remote sidecar');
        self::assertInstanceOf(RemoteBackupUploadedEvent::class, $this->events[0]);
        self::assertSame($stored, $this->events[0]->getObject());
        self::assertSame($artifact, $this->events[0]->getArtifact());
    }

    public function testVerifyModesDetectBadUploads(): void
    {
        $artifact = $this->archiver->create();

        // A target that stores something else than what it was given.
        $corrupting = new class extends ForwardingTarget {
            public function upload($stream, string $key, int $sizeBytes, array $metadata): RemoteObject
            {
                $object = parent::upload($stream, $key, $sizeBytes, $metadata);
                if (!str_ends_with($key, '.json')) {
                    $this->inner->overwrite($key, str_repeat('x', $sizeBytes));
                }

                return $object;
            }
        };
        try {
            $this->publisher()->publish($artifact, $corrupting, '', 'a.tar.gz', [], VerifyMode::FullRehash);
            self::fail('Expected RemoteTargetException');
        } catch (RemoteTargetException $e) {
            self::assertStringContainsString('stored bytes differ', $e->getMessage());
        }
        self::assertSame([], iterator_to_array($corrupting->list('')), 'a bad upload is deleted and gets no sidecar');

        // Size only accepts it, size + metadata catches a wrong sha in the metadata.
        $this->publisher()->publish($artifact, $corrupting, '', 'b.tar.gz', [], VerifyMode::Size);
        $lying = new class extends ForwardingTarget {
            public function head(string $key): ?RemoteObject
            {
                $object = parent::head($key);

                return $object instanceof RemoteObject ? new RemoteObject($object->key, $object->sizeBytes, $object->lastModified, ['nowo-sha256' => 'nope']) : null;
            }
        };
        $this->expectException(RemoteTargetException::class);
        $this->publisher()->publish($artifact, $lying, '', 'c.tar.gz');
    }

    public function testUploadFailuresAreRedactedAndCleanedUp(): void
    {
        $artifact = $this->archiver->create();
        $failing  = new class extends ForwardingTarget {
            public function upload($stream, string $key, int $sizeBytes, array $metadata): RemoteObject
            {
                throw new RuntimeException('PUT https://bucket.s3/x?X-Amz-Signature=CANARYSIG&X-Amz-Credential=AKIACANARY failed');
            }
        };

        try {
            $this->publisher()->publish($artifact, $failing, '', 'a.tar.gz');
            self::fail('Expected RemoteTargetException');
        } catch (RemoteTargetException $e) {
            self::assertStringNotContainsString('CANARY', $e->getMessage());
            self::assertNull($e->getPrevious());
        }

        $missing = new class extends ForwardingTarget {
            public function head(string $key): ?RemoteObject
            {
                return null;
            }
        };
        try {
            $this->publisher()->publish($artifact, $missing, '', 'a.tar.gz');
            self::fail('Expected RemoteTargetException');
        } catch (RemoteTargetException $e) {
            self::assertStringContainsString('size mismatch or object missing', $e->getMessage());
        }

        $gone = new BackupArtifact('x', 'x.tar.gz', $this->root . '/missing.tar.gz', new DateTimeImmutable(), 1, 'x');
        $this->expectException(RemoteTargetException::class);
        $this->publisher()->publish($gone, new InMemoryRemoteTarget(), '', 'x.tar.gz');
    }

    public function testKeyAndMetadataValidation(): void
    {
        $artifact = $this->archiver->create();
        $target   = new InMemoryRemoteTarget();

        foreach ([
            ['p/', 'other/a.tar.gz', []],
            ['p', 'p/a.tar.gz', []],
            ['p/', 'p/', []],
            ['p/', 'p/../a.tar.gz', []],
            ['/p/', '/p/a.tar.gz', []],
            ['p/', "p/a\n.tar.gz", []],
            ['p/', 'p/a.tar.gz.backup.json', []],
            ['p/', 'p/a.tar.gz', ['nowo-sha256' => 'x']],
            ['p/', 'p/a.tar.gz', ['Bad Key' => 'x']],
            ['p/', 'p/a.tar.gz', ['ok' => "\x01"]],
        ] as [$prefix, $key, $meta]) {
            try {
                $this->publisher()->publish($artifact, $target, $prefix, $key, $meta);
                self::fail('Expected refusal of ' . $key);
            } catch (RemoteTargetException) {
                self::addToAssertionCount(1);
            }
        }
        self::assertSame([], iterator_to_array($target->list('')));
    }

    public function testPruneKeepsTheNewestAndOnlyTouchesSidecaredArchives(): void
    {
        $target    = new InMemoryRemoteTarget(false);
        $publisher = $this->publisher();
        $ids       = [];
        for ($i = 0; $i < 4; ++$i) {
            $artifact = $this->archiver->create();
            $publisher->publish($artifact, $target, 'b/', 'b/' . $artifact->getId() . '.tar.gz');
            $ids[] = $artifact->getId();
            $this->clock->sleep(86400);
        }
        // Foreign objects and a sidecar-less archive under the prefix, and one outside it.
        $this->put($target, 'b/foreign.bin');
        $this->put($target, 'b/orphan.tar.gz');
        $this->put($target, 'c/x.tar.gz');
        $this->put($target, 'b/broken.tar.gz');
        $this->put($target, 'b/broken.tar.gz.backup.json', '{not json');

        $report = $publisher->prune($target, 'b/', new RetentionPolicy(keepLast: 2), $ids[3]);

        // 1.36+ (PP-M5 / PP-D1-I1): an unreadable sidecar is reported; without any chain under the prefix pruning
        // goes on as in 1.35.
        self::assertSame(['b/' . $ids[0] . '.tar.gz', 'b/' . $ids[1] . '.tar.gz'], $report->deletedKeys);
        self::assertSame(['b/broken.tar.gz.backup.json' => 'UnreadableSidecar'], $report->errors);
        $target->delete('b/broken.tar.gz.backup.json');
        $left = array_map(static fn (RemoteObject $o): string => $o->key, iterator_to_array($target->list(''), false));
        self::assertContains('b/foreign.bin', $left);
        self::assertContains('b/orphan.tar.gz', $left);
        self::assertContains('c/x.tar.gz', $left);
        self::assertNotContains('b/' . $ids[0] . '.tar.gz.backup.json', $left);
        self::assertInstanceOf(RemoteBackupPrunedEvent::class, $this->events[count($this->events) - 1]);

        // A failed run (id not uploaded) prunes nothing; a filter limits the plan.
        self::assertSame([], $publisher->prune($target, 'b/', new RetentionPolicy(keepLast: 0), 'never-uploaded')->deletedKeys);
        self::assertSame([], $publisher->prune($target, 'b/', new RetentionPolicy(keepLast: 0), $ids[3], static fn (array $s): false => false)->deletedKeys);
        self::assertSame(['b/' . $ids[2] . '.tar.gz'], $publisher->prune($target, 'b/', new RetentionPolicy(keepLast: 0), $ids[3])->deletedKeys);

        $orphans = array_map(static fn (RemoteObject $o): string => $o->key, $publisher->orphans($target, 'b/', 0));
        self::assertEqualsCanonicalizing(['b/foreign.bin', 'b/orphan.tar.gz', 'b/broken.tar.gz'], $orphans);
        self::assertSame([], $publisher->orphans($target, 'b/', 999_999_999));
    }

    /**
     * 1.44.3: signing does not stop copies of the newest archive under other keys; they must not use up the policy.
     */
    public function testCopiesDoNotUseUpThePolicy(): void
    {
        $target    = new InMemoryRemoteTarget();
        $publisher = $this->publisher();
        $artifacts = [];
        for ($i = 0; $i < 4; ++$i) {
            $artifacts[$i] = $this->archiver->create();
            $publisher->publish($artifacts[$i], $target, 'b/', 'b/' . $artifacts[$i]->getId() . '.tar.gz');
            $this->clock->sleep(86400);
        }
        foreach (['b/copy1/', 'b/copy2/'] as $directory) {
            $publisher->publish($artifacts[3], $target, 'b/', $directory . $artifacts[3]->getId() . '.tar.gz');
        }

        $report = $publisher->prune($target, 'b/', new RetentionPolicy(keepLast: 3), $artifacts[3]->getId());
        self::assertSame(['b/' . $artifacts[0]->getId() . '.tar.gz'], $report->deletedKeys);
        self::assertSame([], $report->errors);
    }

    /**
     * 1.44.3: PHP turns an array key made only of digits into an integer.
     */
    public function testObjectNamesMadeOnlyOfDigits(): void
    {
        $target    = new InMemoryRemoteTarget(false);
        $publisher = $this->publisher();
        $ids       = [];
        for ($i = 0; $i < 2; ++$i) {
            $artifact = $this->archiver->create();
            $publisher->publish($artifact, $target, '', $artifact->getId() . '.tar.gz');
            $ids[] = $artifact->getId();
            $this->clock->sleep(86400);
        }
        $this->put($target, '20261230');
        $this->put($target, '20261231');
        $this->put($target, '20261231.backup.json', '{not json');
        $this->put($target, '20270101');
        $this->put($target, '20270101.backup.json', (string) json_encode(['id' => '7', 'created_at' => $this->clock->now()->format(DATE_ATOM)]));

        $orphans = array_map(static fn (RemoteObject $o): string => $o->key, $publisher->orphans($target, '', 0));
        self::assertSame(['20261230'], $orphans);
        $report = $publisher->prune($target, '', new RetentionPolicy(keepLast: 1), $ids[1]);
        self::assertSame([$ids[0] . '.tar.gz'], $report->deletedKeys);
        self::assertSame(['20261231.backup.json' => 'UnreadableSidecar'], $report->errors);
    }

    /**
     * 1.44.3: valid JSON that does not describe a backup counts as an unreadable sidecar.
     */
    public function testASidecarOfAnotherShapeIsUnreadable(): void
    {
        $target   = new InMemoryRemoteTarget();
        $artifact = $this->archiver->create();
        $key      = 'b/' . $artifact->getId() . '.tar.gz';
        $this->publisher()->publish($artifact, $target, 'b/', $key);
        $good = ['id' => $artifact->getId(), 'created_at' => $artifact->getCreatedAt()->format(DATE_ATOM), 'size' => $artifact->getSizeBytes()];
        foreach ([null, 5, [], ['a'], ['id' => 7] + $good, ['chain' => 'x'] + $good, ['chain' => ['chain_id' => 1]] + $good, ['chain' => ['chain_id' => 'c', 'parent_id' => ['x']]] + $good] as $case => $data) {
            $target->overwrite($key . '.backup.json', (string) json_encode($data));
            $report = $this->publisher()->prune($target, 'b/', new RetentionPolicy(keepLast: 1), $artifact->getId());
            self::assertSame([$key . '.backup.json' => 'UnreadableSidecar'], $report->errors, 'case ' . $case);
            self::assertSame([], $report->deletedKeys);
        }
    }

    /**
     * 1.44.3: a stream that sends nothing and never ends does not block a run.
     */
    public function testSilentAndFailingStreamsEnd(): void
    {
        $inner     = new InMemoryRemoteTarget();
        $publisher = $this->publisher();
        $artifact  = $this->archiver->create();
        $key       = $artifact->getId() . '.tar.gz';
        $target    = static fn (bool $fails): BackupRemoteTargetInterface => new class($inner, $fails) extends ForwardingTarget {
            public function __construct(InMemoryRemoteTarget $inner, private readonly bool $fails)
            {
                parent::__construct($inner);
            }

            public function openRead(string $key)
            {
                return SilentReadStream::open('{"id":', $this->fails);
            }
        };

        foreach ([[false, 'stalled'], [true, 'failed']] as [$fails, $message]) {
            try {
                $publisher->publish($artifact, $target($fails), '', $key, [], VerifyMode::FullRehash);
                self::fail('Expected RemoteTargetException');
            } catch (RemoteTargetException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
            // Nothing is known about the stored bytes: the copy stays, without a sidecar.
            self::assertNotNull($inner->head($key));
            self::assertNull($inner->head($key . '.backup.json'));
            $inner->delete($key);
        }

        $publisher->publish($artifact, $inner, '', $key);
        foreach ([false, true] as $fails) {
            $report = $publisher->prune($target($fails), '', new RetentionPolicy(keepLast: 1), $artifact->getId());
            self::assertSame([$key . '.backup.json' => 'UnreadableSidecar'], $report->errors);
        }
    }

    /**
     * 1.44.3: a slow connection, with pauses below the limit, is verified as usual.
     */
    public function testAFullRehashWaitsForASlowStream(): void
    {
        $inner    = new InMemoryRemoteTarget();
        $artifact = $this->archiver->create();
        $bytes    = (string) file_get_contents($artifact->getAbsolutePath());
        // 20,000 empty reads of 10 ms each: 200 seconds on the test clock.
        $pieces = [substr($bytes, 0, 10), ...array_fill(0, 20_000, ''), substr($bytes, 10, 10), ...array_fill(0, 20_000, ''), substr($bytes, 20)];
        $slow   = new class($inner, $pieces) extends ForwardingTarget {
            /**
             * @param list<string> $pieces
             */
            public function __construct(InMemoryRemoteTarget $inner, private readonly array $pieces)
            {
                parent::__construct($inner);
            }

            public function openRead(string $key)
            {
                return SilentReadStream::open($this->pieces, ends: true);
            }
        };
        $before = $this->clock->now()->getTimestamp();
        $stored = $this->publisher()->publish($artifact, $slow, '', $artifact->getId() . '.tar.gz', [], VerifyMode::FullRehash);
        self::assertSame($artifact->getSizeBytes(), $stored->sizeBytes);
        self::assertGreaterThan(390, $this->clock->now()->getTimestamp() - $before);
        self::assertNotNull($inner->head($stored->key . '.backup.json'));
    }

    /**
     * 1.44.3: a read timeout of a PHP socket is no failure: the connection may still go on.
     */
    public function testAReadTimeoutOfASocketCountsAsNothingYet(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($pair);
        [$reader, $writer] = $pair;
        stream_set_timeout($reader, 0, 1000);
        self::assertSame('', RemoteStream::read($reader, 100, $this->clock));
        self::assertTrue(stream_get_meta_data($reader)['timed_out']);
        fwrite($writer, 'abc');
        self::assertSame('abc', RemoteStream::read($reader, 100, $this->clock));
        fclose($writer);
        fclose($reader);
    }

    public function testPruneReportsDeleteErrorsAndListFailuresAreWrapped(): void
    {
        $inner     = new InMemoryRemoteTarget();
        $publisher = $this->publisher();
        $ids       = [];
        for ($i = 0; $i < 2; ++$i) {
            $artifact = $this->archiver->create();
            $publisher->publish($artifact, $inner, '', $artifact->getId() . '.tar.gz');
            $ids[] = $artifact->getId();
            $this->clock->sleep(60);
        }
        $undeletable = new class($inner) extends ForwardingTarget {
            public function delete(string $key): void
            {
                throw new RuntimeException('denied');
            }
        };

        $report = $publisher->prune($undeletable, '', new RetentionPolicy(keepLast: 0), $ids[1]);
        self::assertSame([$ids[0] . '.tar.gz' => RuntimeException::class], $report->errors);

        $unlistable = new class extends ForwardingTarget {
            public function list(string $prefix): iterable
            {
                throw new RuntimeException('token=CANARYTOKEN');
            }
        };
        try {
            $publisher->orphans($unlistable, '');
            self::fail('Expected RemoteTargetException');
        } catch (RemoteTargetException $e) {
            self::assertStringNotContainsString('CANARYTOKEN', $e->getMessage());
        }
    }

    public function testInMemoryTarget(): void
    {
        $target = new InMemoryRemoteTarget();
        self::assertNull($target->head('x'));
        $target->delete('x');
        $target->overwrite('x', 'y');
        $this->expectException(RemoteTargetException::class);
        $target->openRead('x');
    }

    private function put(BackupRemoteTargetInterface $target, string $key, string $data = 'x'): void
    {
        $stream = fopen('php://memory', 'r+');
        self::assertIsResource($stream);
        fwrite($stream, $data);
        rewind($stream);
        $target->upload($stream, $key, strlen($data), []);
    }

    private function publisher(): RemoteBackupPublisher
    {
        $events = &$this->events;

        return new RemoteBackupPublisher(new class($events) implements EventDispatcherInterface {
            /** @var list<object> */
            private array $events;

            /** @param list<object> $events */
            public function __construct(array &$events)
            {
                $this->events = &$events;
            }

            public function dispatch(object $event): object
            {
                $this->events[] = $event;

                return $event;
            }

            /** @return list<object> */
            public function all(): array
            {
                return $this->events;
            }
        }, $this->clock);
    }
}
