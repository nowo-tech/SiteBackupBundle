<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Unit\Event;

use DateTimeImmutable;
use Nowo\SiteBackupBundle\Backup\BackupArchiver;
use Nowo\SiteBackupBundle\Database\BuiltinMysqlDumper;
use Nowo\SiteBackupBundle\Database\DumpImporter;
use Nowo\SiteBackupBundle\Event\DatabaseImportedEvent;
use Nowo\SiteBackupBundle\Exception\ChainRestoreException;
use Nowo\SiteBackupBundle\Model\BackupArtifact;
use Nowo\SiteBackupBundle\Model\BackupHistoryEntry;
use Nowo\SiteBackupBundle\Model\BackupOptions;
use Nowo\SiteBackupBundle\Model\ImportOptions;
use Nowo\SiteBackupBundle\Restore\ChainRestorer;
use Nowo\SiteBackupBundle\Restore\RestoreOrchestrator;
use Nowo\SiteBackupBundle\Restore\RestorePathGuard;
use Nowo\SiteBackupBundle\Service\SiteBackupManager;
use Nowo\SiteBackupBundle\Storage\BackupHistoryStorageInterface;
use Nowo\SiteBackupBundle\Tests\Unit\CapturingEventDispatcher;
use Nowo\SiteBackupBundle\Tests\Unit\Engine\EngineFixtures;
use Nowo\SiteBackupBundle\Tests\Unit\Engine\MemoryHistoryStorage;
use Nowo\SiteBackupBundle\Tests\Unit\Engine\MemoryRestoreProgressStorage;
use Nowo\SiteBackupBundle\Tests\Unit\RecordingLogger;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Throwable;

use function array_map;
use function chmod;
use function file_put_contents;

/**
 * 1.44+: {@see DatabaseImportedEvent} of `restoreChain()`: only when a database step ran, and a listener that throws
 * changes neither the outcome, nor the history, nor the clean-up of the imported plaintext copies.
 */
final class ChainDatabaseImportedEventTest extends TestCase
{
    private const DATABASE_URL = 'mysql://u:p@h/d';

    private string $root;

    private MockClock $clock;

    private MemoryHistoryStorage $history;

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->root    = EngineFixtures::tempDir('sbb-chain-event-');
        $this->clock   = new MockClock(new DateTimeImmutable('-10 days'));
        $this->history = new MemoryHistoryStorage();
        $this->logger  = new RecordingLogger();
        (new Filesystem())->mkdir($this->root . '/project/config');
        file_put_contents($this->root . '/project/config/app.yaml', 'a: b');
    }

    protected function tearDown(): void
    {
        chmod($this->root . '/project/config', 0o700);
        (new Filesystem())->remove($this->root);
    }

    public function testAChainWithADumpIsAnnouncedOnce(): void
    {
        $events  = new CapturingEventDispatcher();
        $manager = $this->manager('storage', $events);
        $full    = $this->fullWithDump($manager);

        self::assertTrue($manager->restoreChain($full->getId(), null, 'ops')->complete);
        $imported = $events->of(DatabaseImportedEvent::class);
        self::assertCount(1, $imported);
        self::assertSame(DatabaseImportedEvent::SOURCE_RESTORE_CHAIN, $imported[0]->getSource());
        self::assertSame($full->getId(), $imported[0]->getReference());
        self::assertSame('ops', $imported[0]->getActor());
        self::assertFalse($imported[0]->isPartial());
    }

    public function testAFileOnlyChainDispatchesNothing(): void
    {
        $events  = new CapturingEventDispatcher();
        $manager = $this->manager('storage', $events);
        $full    = $manager->createBackup(new BackupOptions(includeDatabase: false, recordFileManifest: true));

        self::assertTrue($manager->restoreChain($full->getId(), null, 'ops')->complete);
        self::assertSame([], $events->of(DatabaseImportedEvent::class));

        // The same when the files step fails.
        chmod($this->root . '/project/config', 0o500);
        try {
            $manager->restoreChain($full->getId(), null, 'ops');
            self::fail('the files were written into a read-only directory');
        } catch (ChainRestoreException) {
        }
        self::assertSame([], $events->of(DatabaseImportedEvent::class));
    }

    public function testAThrowingListenerDoesNotKeepThePlaintextCopyOfARestoredImport(): void
    {
        $archive  = $this->fullWithDump($this->manager('source'));
        $manager  = $this->manager('storage', $this->failingListener());
        $imported = $manager->importArchive($archive->getAbsolutePath(), null, 'ops', new ImportOptions(allowPlaintext: true));
        self::assertTrue($imported->getMeta()['delete_after_restore'] ?? false);

        $thrown = null;
        try {
            self::assertTrue($manager->restoreChain($imported->getId(), null, 'ops')->complete);
        } catch (RuntimeException $e) {
            $thrown = $e->getMessage();
        }
        self::assertNull($manager->getBackup($imported->getId()), 'the plaintext copy stayed in storage_dir');
        self::assertNull($thrown);
        self::assertContains('restore_chain_complete', $this->actions());
        $this->assertListenerFailureLogged();
    }

    public function testAThrowingListenerDoesNotHideAFailedChainRestore(): void
    {
        $archive = $this->fullWithDump($this->manager('storage'));
        $broken  = EngineFixtures::client($this->root, 'broken-mysql', 'cat > /dev/null; echo "ERROR 1064 (42000) at line 1: syntax" >&2; exit 1');
        $events  = $this->failingListener();
        $manager = $this->manager('storage', $events, $broken);

        $thrown = null;
        try {
            $manager->restoreChain($archive->getId(), null, 'ops');
        } catch (Throwable $e) {
            $thrown = $e;
        }
        self::assertInstanceOf(ChainRestoreException::class, $thrown);
        self::assertStringContainsString('ERROR 1064', $thrown->getMessage());
        self::assertTrue($events->of(DatabaseImportedEvent::class)[0]->isPartial());
        self::assertContains('restore_chain_failed', $this->actions());
        self::assertContains('error SiteBackup: chain restore failed.', $this->logger->lines());
        $this->assertListenerFailureLogged();
    }

    /**
     * The storage is full: the restore reports the history error, but the database is restored and is announced, once.
     */
    public function testAnUnwritableHistoryDoesNotHideTheImport(): void
    {
        $full    = $this->fullWithDump($this->manager('storage'));
        $events  = new CapturingEventDispatcher();
        $history = new class implements BackupHistoryStorageInterface {
            public function append(BackupHistoryEntry $entry): void
            {
                if ($entry->getAction() === 'restore_chain_complete') {
                    throw new RuntimeException('Unable to append backup history.');
                }
            }

            public function list(int $limit = 50): array
            {
                return [];
            }
        };

        try {
            $this->manager('storage', $events, history: $history)->restoreChain($full->getId(), null, 'ops');
            self::fail('the history error was swallowed');
        } catch (RuntimeException $e) {
            self::assertSame('Unable to append backup history.', $e->getMessage());
        }
        $imported = $events->of(DatabaseImportedEvent::class);
        self::assertCount(1, $imported);
        self::assertFalse($imported[0]->isPartial());
    }

    private function assertListenerFailureLogged(): void
    {
        $contexts = [];
        foreach ($this->logger->records as $record) {
            if ($record['message'] === 'SiteBackup: a DatabaseImportedEvent listener failed; the result of the import is unchanged.') {
                $contexts[] = $record['context'];
            }
        }
        self::assertSame([['bundle' => 'site_backup', 'action' => 'restore_chain', 'exception' => RuntimeException::class]], $contexts, 'the class only, never the message');
    }

    private function failingListener(): CapturingEventDispatcher
    {
        return new CapturingEventDispatcher(new RuntimeException('cache down: redis://user:listener-secret@cache'));
    }

    /**
     * @return list<string>
     */
    private function actions(): array
    {
        return array_map(static fn (BackupHistoryEntry $entry): string => $entry->getAction(), $this->history->list(50));
    }

    private function fullWithDump(SiteBackupManager $manager): BackupArtifact
    {
        return $manager->createBackup(new BackupOptions(recordFileManifest: true));
    }

    private function manager(string $storage, ?CapturingEventDispatcher $events = null, ?string $client = null, ?BackupHistoryStorageInterface $history = null): SiteBackupManager
    {
        $client ??= EngineFixtures::client($this->root, 'fake-mysql', 'cat > /dev/null');
        $dumper   = new BuiltinMysqlDumper(self::DATABASE_URL, EngineFixtures::fakeMysqldump($this->root));
        $archiver = new BackupArchiver($this->root . '/project', $this->root . '/' . $storage, ['config'], [], null, 60, clock: $this->clock, builtinDumper: $dumper, workDir: $this->root . '/work');

        return new SiteBackupManager(
            archiver: $archiver,
            restoreOrchestrator: new RestoreOrchestrator($this->root . '/project', $archiver, new MemoryRestoreProgressStorage(), []),
            historyStorage: $history ?? $this->history,
            eventDispatcher: $events,
            clock: $this->clock,
            logger: $this->logger,
            chainRestorer: new ChainRestorer($archiver, RestorePathGuard::fromArchiver($this->root . '/project', [], $archiver), $this->root . '/project', new DumpImporter(self::DATABASE_URL, $client)),
        );
    }
}
