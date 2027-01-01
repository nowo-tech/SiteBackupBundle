<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Unit\Backup;

use DateTimeImmutable;
use Nowo\SiteBackupBundle\Backup\BackupArchiver;
use Nowo\SiteBackupBundle\Exception\CorruptArchiveException;
use Nowo\SiteBackupBundle\Model\BackupArtifact;
use Nowo\SiteBackupBundle\Model\BackupOptions;
use Nowo\SiteBackupBundle\Tests\Unit\Engine\EngineFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use ReflectionMethod;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

use function array_diff;
use function array_diff_key;
use function array_flip;
use function array_map;
use function array_merge;
use function array_values;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function fileperms;
use function glob;
use function hash_file;
use function is_array;
use function json_decode;
use function json_encode;
use function link;
use function mkdir;
use function rmdir;
use function scandir;
use function substr;
use function touch;

/**
 * 1.44.3: `.meta.json` files that do not describe a backup, and how the bundle writes them.
 */
final class LocalSidecarTest extends TestCase
{
    private string $root;

    private string $storage;

    private MockClock $clock;

    private BackupArchiver $archiver;

    protected function setUp(): void
    {
        $this->root    = EngineFixtures::tempDir('sbb-sidecar-');
        $this->storage = $this->root . '/storage';
        $this->clock   = new MockClock();
        (new Filesystem())->mkdir($this->root . '/project/config');
        file_put_contents($this->root . '/project/config/app.yaml', 'a: b');
        $this->archiver = new BackupArchiver($this->root . '/project', $this->storage, ['config'], [], null, 60, clock: $this->clock, preflightDiskCheck: true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>|string}> the whole content, or fields to replace
     */
    public static function damagedSidecars(): iterable
    {
        yield 'null' => ['null'];
        yield 'number' => ['5'];
        yield 'text' => ['"x"'];
        yield 'object without fields' => ['{}'];
        yield 'list' => ['["a", "b"]'];
        yield 'empty file' => [''];
        yield 'id' => [['id' => 7]];
        yield 'empty id' => [['id' => '']];
        yield 'filename' => [['filename' => null]];
        yield 'path' => [['absolute_path' => ['x']]];
        yield 'date with a NUL byte' => [['created_at' => "2026-12-31T00:00:00+00:00\0"]];
        yield 'negative size' => [['size_bytes' => -1]];
    }

    /**
     * @param array<string, mixed>|string $damage
     */
    #[DataProvider('damagedSidecars')]
    public function testADamagedSidecarIsLeftOutAndTheNextBackupWorks(string|array $damage): void
    {
        $damaged = $this->archiver->create();
        $path    = $this->storage . '/' . $damaged->getId() . '.meta.json';
        $content = $damage;
        if (is_array($damage)) {
            $content = (string) json_encode(array_merge((array) json_decode((string) file_get_contents($path), true), $damage));
        }
        file_put_contents($path, $content);
        $this->clock->sleep(60);

        $next = $this->archiver->create();
        self::assertSame([$next->getId()], $this->ids());
        self::assertNull($this->archiver->find($damaged->getId()));
        self::assertSame([$damaged->getId() . '.meta.json'], $this->archiver->unreadableSidecars());
        self::assertFileExists($damaged->getAbsolutePath());
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: list<string>, 2: bool}> fields to replace, fields to remove, whether its dependencies are known
     */
    public static function unusualSidecars(): iterable
    {
        yield 'size as text' => [['size_bytes' => '123'], [], true];
        yield 'no size' => [[], ['size_bytes'], true];
        yield 'no checksum' => [[], ['archive_sha256'], true];
        yield 'no date' => [[], ['created_at'], true];
        yield 'date with milliseconds' => [['created_at' => '2026-12-31T10:00:00.000Z'], [], true];
        yield 'date as a number' => [['created_at' => 20261231], [], true];
        yield 'label' => [['label' => ['x']], [], true];
        yield 'checksums' => [['checksums' => 'x'], [], true];
        yield 'optional fields' => [[], ['checksums', 'meta', 'label', 'created_by'], true];
        yield 'meta' => [['meta' => 'x'], [], false];
        yield 'chain id' => [['meta' => ['chain_id' => 5]], [], false];
        yield 'parent id' => [['meta' => ['chain_id' => 'c', 'parent_id' => ['x']]], [], false];
    }

    /**
     * Sidecars written by a script or by hand stay usable; only the retention treats unknown dependencies with care.
     *
     * @param array<string, mixed> $replace
     * @param list<string> $remove
     */
    #[DataProvider('unusualSidecars')]
    public function testAnUnusualSidecarIsStillListedAndDeleted(array $replace, array $remove, bool $known): void
    {
        $artifact = $this->archiver->create();
        $path     = $this->storage . '/' . $artifact->getId() . '.meta.json';
        $data     = array_merge((array) json_decode((string) file_get_contents($path), true), $replace);
        file_put_contents($path, (string) json_encode(array_diff_key($data, array_flip($remove))));

        self::assertSame([$artifact->getId()], $this->ids());
        self::assertSame($known ? [] : [$artifact->getId() . '.meta.json'], $this->archiver->unreadableSidecars());
        self::assertTrue($this->archiver->delete($artifact->getId()));
        self::assertSame([], $this->files());
    }

    public function testAGoodSidecarIsReadAsBefore(): void
    {
        $artifact = $this->archiver->create('nightly', 'ops');
        $path     = $this->storage . '/' . $artifact->getId() . '.meta.json';
        self::assertEquals($artifact->toArray(), $this->archiver->find($artifact->getId())?->toArray());
        self::assertSame(0o600, fileperms($path) & 0o777);
        self::assertSame([], $this->archiver->unreadableSidecars());
    }

    public function testTheSidecarIsReplacedInOneStep(): void
    {
        $artifact = $this->archiver->create();
        $path     = $this->storage . '/' . $artifact->getId() . '.meta.json';
        // Another name of the old file: writing in place would change it, a rename does not.
        self::assertTrue(link($path, $this->root . '/old.json'));
        $before = (string) file_get_contents($path);

        $this->write(BackupArtifact::fromArray(['label' => 'changed'] + $artifact->toArray()));
        self::assertSame($before, (string) file_get_contents($this->root . '/old.json'));
        self::assertSame('changed', $this->archiver->find($artifact->getId())?->getLabel());
        self::assertSame(0o600, fileperms($path) & 0o777);
        self::assertSame([$artifact->getId() . '.meta.json', $artifact->getFilename()], $this->files());
    }

    public function testAFailedWriteThrowsAndLeavesNoFile(): void
    {
        $artifact = $this->archiver->create();
        $before   = $this->files();
        // A directory with the name of the sidecar: the last step fails.
        mkdir($this->storage . '/blocked.meta.json');
        try {
            $this->write(BackupArtifact::fromArray(['id' => 'blocked'] + $artifact->toArray()));
            self::fail('Expected RuntimeException');
        } catch (RuntimeException $e) {
            self::assertSame('Unable to write backup sidecar.', $e->getMessage());
        }
        rmdir($this->storage . '/blocked.meta.json');
        self::assertSame($before, $this->files());
    }

    /**
     * The backup and the import fail, and remove only what they made.
     */
    public function testABackupOrImportWithoutASidecarFailsAndRemovesOnlyItsOwnArchive(): void
    {
        $older  = $this->archiver->create();
        $source = $this->root . '/source.tar.gz';
        (new Filesystem())->copy($older->getAbsolutePath(), $source);
        $before = [];
        foreach ([...$this->files(), '../source.tar.gz'] as $file) {
            $before[$file] = hash_file('sha256', $this->storage . '/' . $file);
        }

        $storage = $this->storage;
        // Reads of the clock follow the move of the archive: from then on a folder blocks the name of its sidecar.
        $clock = new class($storage) implements ClockInterface {
            public int $blocked = 0;

            public function __construct(private readonly string $storage)
            {
            }

            public function now(): DateTimeImmutable
            {
                foreach (glob($this->storage . '/*.tar.gz') ?: [] as $archive) {
                    $sidecar = substr($archive, 0, -7) . '.meta.json';
                    if (!file_exists($sidecar)) {
                        mkdir($sidecar);
                        touch($sidecar . '/x');
                        ++$this->blocked;
                    }
                }

                return new DateTimeImmutable();
            }
        };
        $archiver = new BackupArchiver($this->root . '/project', $storage, ['config'], [], null, 60, clock: $clock);
        foreach ([static fn (): BackupArtifact => $archiver->create(), static fn (): BackupArtifact => $archiver->import($source)] as $index => $run) {
            try {
                $run();
                self::fail('Expected RuntimeException');
            } catch (RuntimeException $e) {
                self::assertSame('Unable to write backup sidecar.', $e->getMessage());
            }
            self::assertSame($index + 1, $clock->blocked);
            self::assertCount(2, $this->files());
            foreach ($before as $file => $hash) {
                self::assertSame($hash, hash_file('sha256', $storage . '/' . $file));
            }
        }
    }

    public function testAnImportWithChainIdsOfAnotherTypeIsRefused(): void
    {
        $full = $this->archiver->create(new BackupOptions(includeDatabase: false, recordFileManifest: true));
        $dir  = $this->root . '/unpacked';
        mkdir($dir);
        (new Process(['tar', '-xzf', $full->getAbsolutePath(), '-C', $dir]))->mustRun();
        $entries  = array_values(array_diff(scandir($dir) ?: [], ['.', '..']));
        $original = (string) file_get_contents($dir . '/MANIFEST.json');
        $before   = $this->files();
        foreach ([['chain_id' => 5], ['parent_id' => ['x']]] as $change) {
            $manifest = json_decode($original, true);
            self::assertIsArray($manifest);
            $manifest['meta'] = $change + $manifest['meta'];
            file_put_contents($dir . '/MANIFEST.json', (string) json_encode($manifest));
            (new Process(['tar', '-czf', $this->root . '/changed.tar.gz', '-C', $dir, ...$entries]))->mustRun();
            try {
                $this->archiver->import($this->root . '/changed.tar.gz');
                self::fail('Expected CorruptArchiveException');
            } catch (CorruptArchiveException $e) {
                self::assertStringContainsString('chain ids', $e->getMessage());
            }
            self::assertSame($before, $this->files());
        }
    }

    public function testLeftoversOfAKilledProcessAreNotListedAndGoAfterAnHour(): void
    {
        $artifact = $this->archiver->create();
        $leftover = $this->storage . '/.nowo-site-backup-sidecar.' . $artifact->getId() . '.0123456789ab.tmp';
        $recent   = $this->storage . '/.nowo-site-backup-sidecar.other.0123456789ab.tmp';
        file_put_contents($leftover, '{"id":');
        file_put_contents($recent, '{"id":');
        touch($leftover, $this->clock->now()->getTimestamp() - 3601);
        touch($recent, $this->clock->now()->getTimestamp() - 60);
        self::assertSame([$artifact->getId()], $this->ids());
        self::assertSame([], $this->archiver->unreadableSidecars());

        // Asked for age 0, a file that another process may be writing still stays.
        self::assertSame(0, $this->archiver->removeStaleWorkDirectories(0));
        self::assertFileDoesNotExist($leftover);
        self::assertFileExists($recent);

        // The next backup does it too.
        touch($recent, $this->clock->now()->getTimestamp() - 86400);
        $this->archiver->create();
        self::assertFileDoesNotExist($recent);
    }

    private function write(BackupArtifact $artifact): void
    {
        (new ReflectionMethod(BackupArchiver::class, 'writeSidecar'))->invoke($this->archiver, $artifact);
    }

    /**
     * @return list<string>
     */
    private function ids(): array
    {
        return array_map(static fn (BackupArtifact $a): string => $a->getId(), $this->archiver->listArtifacts());
    }

    /**
     * @return list<string>
     */
    private function files(): array
    {
        return array_values(array_diff(scandir($this->storage) ?: [], ['.', '..']));
    }
}
