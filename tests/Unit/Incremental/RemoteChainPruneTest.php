<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Unit\Incremental;

use Closure;
use DateTimeImmutable;
use Nowo\SiteBackupBundle\Backup\BackupArchiver;
use Nowo\SiteBackupBundle\Contract\RetentionSuspensionInterface;
use Nowo\SiteBackupBundle\Incremental\IncrementalOptions;
use Nowo\SiteBackupBundle\Model\BackupArtifact;
use Nowo\SiteBackupBundle\Model\BackupOptions;
use Nowo\SiteBackupBundle\Remote\BackupRemoteTargetInterface;
use Nowo\SiteBackupBundle\Remote\InMemoryRemoteTarget;
use Nowo\SiteBackupBundle\Remote\RemoteBackupPublisher;
use Nowo\SiteBackupBundle\Remote\RemoteObject;
use Nowo\SiteBackupBundle\Retention\RetentionPolicy;
use Nowo\SiteBackupBundle\Tests\Unit\Engine\EngineFixtures;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

use function array_keys;
use function array_map;
use function array_unique;
use function array_values;
use function file_put_contents;
use function fopen;
use function fwrite;
use function in_array;
use function json_decode;
use function json_encode;
use function rewind;
use function stream_get_contents;
use function strlen;
use function touch;

use const DATE_ATOM;

final class RemoteChainPruneTest extends TestCase
{
    private string $root;

    private MockClock $clock;

    private BackupArchiver $archiver;

    protected function setUp(): void
    {
        $this->root  = EngineFixtures::tempDir('sbb-remote-chain-');
        $this->clock = new MockClock(new DateTimeImmutable('-10 days'));
        (new Filesystem())->mkdir($this->root . '/project/config');
        file_put_contents($this->root . '/project/config/app.yaml', 'a: b');
        touch($this->root . '/project/config/app.yaml', $this->clock->now()->getTimestamp() - 100);
        $this->archiver = new BackupArchiver($this->root . '/project', $this->root . '/storage', ['config'], [], null, 60, clock: $this->clock);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    public function testRemotePruneKeepsChainsWholeAndTheNextIncrementalNeedsOnlyTheSidecar(): void
    {
        $target    = new InMemoryRemoteTarget(false);
        $publisher = new RemoteBackupPublisher(clock: $this->clock);

        $a  = $this->publish($publisher, $target, $this->archiver->create(new BackupOptions(includeDatabase: false, recordFileManifest: true)));
        $a1 = $this->publish($publisher, $target, $this->archiver->create(IncrementalOptions::fromParentMeta($a->getId(), $a->getMeta())));
        $b  = $this->publish($publisher, $target, $this->archiver->create(new BackupOptions(includeDatabase: false, recordFileManifest: true)));

        // The sidecar's chain block is enough to continue a chain whose local copy is gone.
        $sidecar = $this->sidecar($target, 'p/' . $b->getId() . '.tar.gz');
        self::assertSame($b->getId(), $sidecar['chain']['chain_id']);
        // PP-M5: the sidecar stays small (no manifest); continuing a chain whose local copy is gone reads the archive.
        self::assertArrayNotHasKey('file_manifest', $sidecar['chain']);
        self::assertSame($b->getMeta()['file_manifest_sha256'], $sidecar['chain']['file_manifest_sha256']);
        self::assertGreaterThan(0, $sidecar['chain']['file_manifest_bytes']);
        $parent = $this->archiver->readArchiveMeta($b->getAbsolutePath());
        self::assertSame($b->getId(), $parent['id']);
        $next = IncrementalOptions::fromParentMeta($parent['id'], $parent['meta']);
        self::assertSame($b->getMeta()['file_manifest_sha256'], $next->baseManifest?->sha256());
        $b1 = $this->publish($publisher, $target, $this->archiver->create($next));
        self::assertArrayNotHasKey('chain', $publisher->sidecar($this->archiver->create()));

        // keepLast 1 keeps b1, hence b; a is a chain of its own: pruned whole.
        $report = $publisher->prune($target, 'p/', new RetentionPolicy(keepLast: 1), $b1->getId());
        self::assertEqualsCanonicalizing(['p/' . $a->getId() . '.tar.gz', 'p/' . $a1->getId() . '.tar.gz'], $report->deletedKeys);

        // An untrusted sidecar of a chain keeps that chain (fail safe).
        $c                = $this->publish($publisher, $target, $this->archiver->create(new BackupOptions(includeDatabase: false, recordFileManifest: true)));
        $c1               = $this->publish($publisher, $target, $this->archiver->create(IncrementalOptions::fromParentMeta($c->getId(), $c->getMeta())));
        $d                = $this->publish($publisher, $target, $this->archiver->create(new BackupOptions(includeDatabase: false, recordFileManifest: true)));
        $tampered         = $this->sidecar($target, 'p/' . $c1->getId() . '.tar.gz');
        $tampered['size'] = 1;
        $this->put($target, 'p/' . $c1->getId() . '.tar.gz.backup.json', (string) json_encode($tampered));

        $report = $publisher->prune($target, 'p/', new RetentionPolicy(keepLast: 1), $d->getId());
        self::assertNotContains('p/' . $c->getId() . '.tar.gz', $report->deletedKeys);
        self::assertContains('p/' . $b->getId() . '.tar.gz', $report->deletedKeys);
    }

    /**
     * 1.44.1: the filter takes one plan (the full backups); the incrementals of another plan stay in the prefix.
     */
    public function testAFullBackupStaysWhileAnIncrementalTheFilterRejectsIsStillThere(): void
    {
        $target    = new InMemoryRemoteTarget(false);
        $publisher = new RemoteBackupPublisher(clock: $this->clock);
        $old       = $this->publish($publisher, $target, $this->full());
        $full      = $this->publish($publisher, $target, $this->full());
        $first     = $this->publish($publisher, $target, $this->incremental($full));
        $second    = $this->publish($publisher, $target, $this->incremental($first));
        $last      = $this->publish($publisher, $target, $this->full());
        $before    = $this->sidecar($target, $this->key($second));

        // Both incrementals are outside the filter.
        $report = $publisher->prune($target, 'p/', new RetentionPolicy(keepLast: 1), $last->getId(), $this->rejecting($first, $second));
        self::assertSame([$this->key($old)], $report->deletedKeys, 'a full backup without incrementals still goes');
        self::assertSame([$this->key($full) => 'DependentNotDeleted'], $report->errors);
        self::assertSame(0, $report->kept);
        $this->assertStored($target, $full, $first, $second, $last);
        self::assertSame($before, $this->sidecar($target, $this->key($second)), 'an archive the filter rejects is not touched');

        // Only the newest one is outside it: everything below it stays.
        $report = $publisher->prune($target, 'p/', new RetentionPolicy(keepLast: 1), $last->getId(), $this->rejecting($second));
        self::assertSame([], $report->deletedKeys);
        self::assertSame([$this->key($first) => 'DependentNotDeleted', $this->key($full) => 'DependentNotDeleted'], $report->errors);
        $this->assertStored($target, $full, $first, $second, $last);

        // Only the middle one: the newest incremental goes, the full backup stays for the middle one.
        $report = $publisher->prune($target, 'p/', new RetentionPolicy(keepLast: 1), $last->getId(), $this->rejecting($first));
        self::assertSame([$this->key($second)], $report->deletedKeys);
        self::assertSame([$this->key($full) => 'DependentNotDeleted'], $report->errors);
        $this->assertStored($target, $full, $first, $last);

        // The host application deletes it: nothing needs the full backup any more.
        $target->delete($this->key($first));
        $target->delete($this->key($first) . RemoteBackupPublisher::SIDECAR_SUFFIX);
        $report = $publisher->prune($target, 'p/', new RetentionPolicy(keepLast: 1), $last->getId(), $this->rejecting($first));
        self::assertSame([$this->key($full)], $report->deletedKeys);
        self::assertSame([], $report->errors);
    }

    /**
     * The sidecar of the rejected incremental does not have to be trusted to protect what it depends on.
     */
    public function testARejectedIncrementalWithAnUntrustedSidecarStillProtectsItsFullBackup(): void
    {
        $target      = new InMemoryRemoteTarget(false);
        $publisher   = new RemoteBackupPublisher(clock: $this->clock);
        $full        = $this->publish($publisher, $target, $this->full());
        $incremental = $this->publish($publisher, $target, $this->incremental($full));
        $last        = $this->publish($publisher, $target, $this->full());
        $this->editSidecar($target, $this->key($incremental), ['size' => 1]);

        $report = $publisher->prune($target, 'p/', new RetentionPolicy(keepLast: 1), $last->getId(), $this->rejecting($incremental));
        self::assertSame([], $report->deletedKeys);
        self::assertSame([$this->key($full) => 'DependentNotDeleted'], $report->errors);
        $this->assertStored($target, $full, $incremental, $last);
    }

    /**
     * Under a suspended retention, `kept` counts what the suspension keeps and `errors` what a dependent keeps.
     */
    public function testKeptDoesNotCountAnArchiveARejectedIncrementalNeeds(): void
    {
        $target    = new InMemoryRemoteTarget(false);
        $publisher = new RemoteBackupPublisher(clock: $this->clock);
        $this->publish($publisher, $target, $this->full());
        $full        = $this->publish($publisher, $target, $this->full());
        $incremental = $this->publish($publisher, $target, $this->incremental($full));
        $last        = $this->publish($publisher, $target, $this->full());

        $suspended = new RemoteBackupPublisher(clock: $this->clock, retentionSuspension: new class implements RetentionSuspensionInterface {
            public function suspended(): bool
            {
                return true;
            }
        });
        $report = $suspended->prune($target, 'p/', new RetentionPolicy(keepLast: 1), $last->getId(), $this->rejecting($incremental));
        self::assertSame([], $report->deletedKeys);
        self::assertSame(1, $report->kept);
        self::assertSame([$this->key($full) => 'DependentNotDeleted'], $report->errors);
    }

    /**
     * The same backup under two keys: both copies are one backup, and each key is reported once.
     */
    public function testEveryCopyOfABackupCountsAsADependentAndIsReportedOnce(): void
    {
        $target      = new InMemoryRemoteTarget(false);
        $publisher   = new RemoteBackupPublisher(clock: $this->clock);
        $full        = $this->publish($publisher, $target, $this->full());
        $incremental = $this->publish($publisher, $target, $this->incremental($full));
        $copy        = 'p/copy/' . $incremental->getId() . '.tar.gz';
        $publisher->publish($incremental, $target, 'p/', $copy);
        $last = $this->publish($publisher, $target, $this->full());

        // One copy cannot be deleted: the full backup stays, whatever happens to the other copy.
        foreach ([$copy => $this->key($incremental), $this->key($incremental) => $copy] as $refused => $other) {
            $storage = $this->refusing($target, $refused);
            $report  = $publisher->prune($storage, 'p/', new RetentionPolicy(keepLast: 1), $last->getId());
            self::assertSame([$other], $report->deletedKeys);
            self::assertSame([$refused => RuntimeException::class, $this->key($full) => 'DependentNotDeleted'], $report->errors);
            $this->assertStored($target, $full);
            $publisher->publish($incremental, $target, 'p/', $other);
        }

        $report = $publisher->prune($target, 'p/', new RetentionPolicy(keepLast: 1), $last->getId());
        self::assertEqualsCanonicalizing([$copy, $this->key($incremental), $this->key($full)], $report->deletedKeys);
        self::assertSame($this->key($full), $report->deletedKeys[2]);
        self::assertSame([], $report->errors);
    }

    /**
     * Clock skew: a parent dated after its incremental is still deleted after it, in the same run.
     */
    public function testAParentDatedAfterItsIncrementalGoesInTheSameRun(): void
    {
        $target    = new InMemoryRemoteTarget(false);
        $publisher = new RemoteBackupPublisher(clock: $this->clock);
        $full      = $this->publish($publisher, $target, $this->full());
        $first     = $this->publish($publisher, $target, $this->incremental($full));
        $second    = $this->publish($publisher, $target, $this->incremental($first));
        $last      = $this->publish($publisher, $target, $this->full());
        $this->editSidecar($target, $this->key($full), ['created_at' => $second->getCreatedAt()->modify('+2 seconds')->format(DATE_ATOM)]);
        $this->editSidecar($target, $this->key($first), ['created_at' => $second->getCreatedAt()->modify('+1 second')->format(DATE_ATOM)]);

        $report = $publisher->prune($target, 'p/', new RetentionPolicy(keepLast: 1), $last->getId());
        self::assertSame([$this->key($second), $this->key($first), $this->key($full)], $report->deletedKeys);
        self::assertSame([], $report->errors);
    }

    /**
     * Two sidecars that name each other as parent: neither can go first, both stay and are reported.
     */
    public function testAParentCycleIsKeptAndReported(): void
    {
        $target      = new InMemoryRemoteTarget(false);
        $publisher   = new RemoteBackupPublisher(clock: $this->clock);
        $full        = $this->publish($publisher, $target, $this->full());
        $incremental = $this->publish($publisher, $target, $this->incremental($full));
        $last        = $this->publish($publisher, $target, $this->full());
        $chain       = $this->sidecar($target, $this->key($full))['chain'];
        $this->editSidecar($target, $this->key($full), ['chain' => ['parent_id' => $incremental->getId()] + $chain]);

        $report = $publisher->prune($target, 'p/', new RetentionPolicy(keepLast: 1), $last->getId());
        self::assertSame([], $report->deletedKeys);
        self::assertEqualsCanonicalizing([$this->key($full), $this->key($incremental)], array_keys($report->errors));
        self::assertSame(['DependentNotDeleted'], array_values(array_unique($report->errors)));
    }

    private function full(): BackupArtifact
    {
        return $this->archiver->create(new BackupOptions(includeDatabase: false, recordFileManifest: true));
    }

    private function incremental(BackupArtifact $parent): BackupArtifact
    {
        return $this->archiver->create(IncrementalOptions::fromParentMeta($parent->getId(), $parent->getMeta()));
    }

    private function key(BackupArtifact $artifact): string
    {
        return 'p/' . $artifact->getId() . '.tar.gz';
    }

    private function rejecting(BackupArtifact ...$artifacts): Closure
    {
        $ids = array_map(static fn (BackupArtifact $a): string => $a->getId(), $artifacts);

        return static fn (array $sidecar): bool => !in_array($sidecar['id'], $ids, true);
    }

    private function assertStored(InMemoryRemoteTarget $target, BackupArtifact ...$artifacts): void
    {
        foreach ($artifacts as $artifact) {
            self::assertInstanceOf(RemoteObject::class, $target->head($this->key($artifact)));
            self::assertInstanceOf(RemoteObject::class, $target->head($this->key($artifact) . RemoteBackupPublisher::SIDECAR_SUFFIX));
        }
    }

    /**
     * @param array<string, mixed> $changes
     */
    private function editSidecar(InMemoryRemoteTarget $target, string $key, array $changes): void
    {
        $this->put($target, $key . RemoteBackupPublisher::SIDECAR_SUFFIX, (string) json_encode($changes + $this->sidecar($target, $key)));
    }

    private function refusing(InMemoryRemoteTarget $target, string $refused): BackupRemoteTargetInterface
    {
        $storage = $this->createStub(BackupRemoteTargetInterface::class);
        $storage->method('list')->willReturnCallback($target->list(...));
        $storage->method('head')->willReturnCallback($target->head(...));
        $storage->method('openRead')->willReturnCallback($target->openRead(...));
        $storage->method('delete')->willReturnCallback(static function (string $key) use ($target, $refused): void {
            if ($key === $refused) {
                throw new RuntimeException('503 Service Unavailable');
            }
            $target->delete($key);
        });

        return $storage;
    }

    private function publish(RemoteBackupPublisher $publisher, InMemoryRemoteTarget $target, BackupArtifact $artifact): BackupArtifact
    {
        $publisher->publish($artifact, $target, 'p/', 'p/' . $artifact->getId() . '.tar.gz');
        $this->clock->sleep(3600);

        return $artifact;
    }

    /**
     * @return array<string, mixed>
     */
    private function sidecar(InMemoryRemoteTarget $target, string $key): array
    {
        $stream = $target->openRead($key . '.backup.json');
        $data   = json_decode((string) stream_get_contents($stream), true);
        self::assertIsArray($data);

        return $data;
    }

    private function put(InMemoryRemoteTarget $target, string $key, string $data): void
    {
        $target->delete($key);
        $stream = fopen('php://memory', 'r+');
        self::assertIsResource($stream);
        fwrite($stream, $data);
        rewind($stream);
        $target->upload($stream, $key, strlen($data), []);
    }
}
