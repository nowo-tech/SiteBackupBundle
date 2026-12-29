<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Unit\Event;

use Nowo\SiteBackupBundle\Command\DatabaseImportCommand;
use Nowo\SiteBackupBundle\Command\SetupCommand;
use Nowo\SiteBackupBundle\Database\DumpImporter;
use Nowo\SiteBackupBundle\Event\DatabaseImportedEvent;
use Nowo\SiteBackupBundle\Event\SetupStepFailedEvent;
use Nowo\SiteBackupBundle\Event\SiteBackupEvents;
use Nowo\SiteBackupBundle\Incremental\RestoreMarker;
use Nowo\SiteBackupBundle\Lock\BackupOperationLock;
use Nowo\SiteBackupBundle\Model\SetupProgress;
use Nowo\SiteBackupBundle\Setup\ConsoleProcessRunner;
use Nowo\SiteBackupBundle\Setup\NullAdminUserProvisioner;
use Nowo\SiteBackupBundle\Setup\SetupContext;
use Nowo\SiteBackupBundle\Setup\SetupOrchestrator;
use Nowo\SiteBackupBundle\Setup\SetupStepFactory;
use Nowo\SiteBackupBundle\Setup\SetupStepInput;
use Nowo\SiteBackupBundle\Setup\Step\SqlFileStep;
use Nowo\SiteBackupBundle\Setup\Storage\FilesystemSetupProgressStorage;
use Nowo\SiteBackupBundle\Setup\Storage\SetupMarkerManager;
use Nowo\SiteBackupBundle\Tests\Unit\CapturingEventDispatcher;
use Nowo\SiteBackupBundle\Tests\Unit\Engine\EngineFixtures;
use Nowo\SiteBackupBundle\Tests\Unit\RecordingLogger;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\PersistingStoreInterface;
use Throwable;

use function chmod;
use function count;
use function file_put_contents;
use function microtime;
use function mkdir;

/**
 * 1.44+: {@see DatabaseImportedEvent} from `nowo:site-backup:db-import` and the setup wizard's SQL file step (the
 * chain restore is covered in ChainDatabaseImportedEventTest and ChainBackupFlowTest).
 */
final class DatabaseImportedEventTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = EngineFixtures::tempDir('sbb-db-imported-');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    public function testTheEventCarriesItsDataOnly(): void
    {
        $event = new DatabaseImportedEvent(DatabaseImportedEvent::SOURCE_DB_IMPORT, 'dump.sql');

        self::assertSame('db_import', $event->getSource());
        self::assertSame('dump.sql', $event->getReference());
        self::assertFalse($event->isPartial());
        self::assertNull($event->getActor());
        self::assertContains(DatabaseImportedEvent::class, (new ReflectionClass(SiteBackupEvents::class))->getConstants());
        self::assertTrue((new DatabaseImportedEvent('restore_chain', 'x', true, 'ops'))->isPartial());
    }

    public function testDbImportDispatchesOnceTheImportRan(): void
    {
        $client = EngineFixtures::client($this->dir, 'fake-mysql', 'cat > /dev/null');
        file_put_contents($this->dir . '/in.sql', "SELECT 1;\n");
        $events = new CapturingEventDispatcher();
        $tester = new CommandTester(new DatabaseImportCommand(new DumpImporter('mysql://u:p@h/d', $client), $this->dir . '/storage/' . RestoreMarker::FILENAME, $events));

        self::assertSame(Command::SUCCESS, $tester->execute(['file' => $this->dir . '/in.sql', '--force' => true]));
        $imported = $events->of(DatabaseImportedEvent::class);
        self::assertCount(1, $imported);
        self::assertSame(DatabaseImportedEvent::SOURCE_DB_IMPORT, $imported[0]->getSource());
        self::assertSame('in.sql', $imported[0]->getReference(), 'the basename only, never the path');
        self::assertFalse($imported[0]->isPartial());
    }

    public function testAFailedDbImportIsPartialAndRefusedRunsDispatchNothing(): void
    {
        $failing = EngineFixtures::client($this->dir, 'broken-mysql', 'cat > /dev/null; echo "ERROR 1064" >&2; exit 1');
        file_put_contents($this->dir . '/in.sql', "SELECT 1;\n");
        $events = new CapturingEventDispatcher();
        $tester = new CommandTester(new DatabaseImportCommand(new DumpImporter('mysql://u:p@h/d', $failing), null, $events));

        self::assertSame(Command::FAILURE, $tester->execute(['file' => $this->dir . '/in.sql', '--force' => true]));
        $imported = $events->of(DatabaseImportedEvent::class);
        self::assertCount(1, $imported);
        self::assertTrue($imported[0]->isPartial());

        // Without --force, or with the operation lock taken, nothing runs and nothing is announced.
        $client = EngineFixtures::client($this->dir, 'fake-mysql', 'cat > /dev/null');
        $lock   = new BackupOperationLock($this->dir . '/locks', null, 'sbb-test', 60.0);
        $held   = $lock->acquire();
        $quiet  = new CapturingEventDispatcher();
        $tester = new CommandTester(new DatabaseImportCommand(new DumpImporter('mysql://u:p@h/d', $client, operationLock: new BackupOperationLock($this->dir . '/locks', null, 'sbb-test', 60.0)), null, $quiet));
        self::assertSame(Command::INVALID, $tester->execute(['file' => $this->dir . '/in.sql']));
        self::assertSame(Command::FAILURE, $tester->execute(['file' => $this->dir . '/in.sql', '--force' => true]));
        $held->release();
        self::assertSame([], $quiet->events);
    }

    public function testTheSqlFileStepDispatchesOncePerRunWithBothImporters(): void
    {
        $project = $this->dir . '/project';
        (new Filesystem())->mkdir($project . '/var/site-backup');
        $ctx = new SetupContext($project, 'post_restore');
        file_put_contents($project . '/var/site-backup/a.sql', "SELECT 1;\n");
        file_put_contents($project . '/var/site-backup/b.sql', "SELECT 2;\n");
        $paths = ['var/site-backup/a.sql', 'var/site-backup/b.sql'];

        $client = EngineFixtures::client($this->dir, 'fake-mysql', 'cat > /dev/null');
        $events = new CapturingEventDispatcher();
        $step   = new SqlFileStep('sql', 'SQL', $paths, false, null, SqlFileStep::IMPORTER_CLIENT, new DumpImporter('mysql://u:p@h/d', $client), null, null, $events);
        self::assertTrue($step->run($ctx, new SetupStepInput())->isSuccess());
        $imported = $events->of(DatabaseImportedEvent::class);
        self::assertCount(1, $imported, 'one event for the whole run, not one per file');
        self::assertSame(DatabaseImportedEvent::SOURCE_SETUP_SQL_FILE, $imported[0]->getSource());
        self::assertSame('sql', $imported[0]->getReference());
        self::assertFalse($imported[0]->isPartial());

        // PDO importer: the second file fails after the first one was written.
        $connection = new class {
            public int $calls = 0;

            public function executeStatement(string $sql): int
            {
                if (++$this->calls === 2) {
                    throw new RuntimeException('SQLSTATE[42000]: syntax error near SELECT 2');
                }

                return 0;
            }
        };
        $events = new CapturingEventDispatcher();
        $step   = new SqlFileStep('sql_pdo', 'SQL', $paths, false, $connection, SqlFileStep::IMPORTER_PDO, null, null, null, $events);
        self::assertFalse($step->run($ctx, new SetupStepInput())->isSuccess());
        $imported = $events->of(DatabaseImportedEvent::class);
        self::assertCount(1, $imported);
        self::assertTrue($imported[0]->isPartial());

        // The step is a worker-lived service: a second run starts clean (nothing kept from the first).
        $events = new CapturingEventDispatcher();
        $ok     = new SqlFileStep('sql_ok', 'SQL', $paths, false, new class {
            public function executeStatement(string $sql): int
            {
                return 0;
            }
        }, SqlFileStep::IMPORTER_PDO, null, null, null, $events);
        self::assertTrue($ok->run($ctx, new SetupStepInput())->isSuccess());
        self::assertTrue($ok->run($ctx, new SetupStepInput())->isSuccess());
        self::assertCount(2, $events->of(DatabaseImportedEvent::class));
        self::assertFalse($events->of(DatabaseImportedEvent::class)[1]->isPartial());
    }

    public function testTheSqlFileStepDispatchesNothingWhenNothingWasImported(): void
    {
        $project = $this->dir . '/project';
        (new Filesystem())->mkdir($project . '/var/site-backup');
        $ctx    = new SetupContext($project, 'post_restore');
        $events = new CapturingEventDispatcher();
        file_put_contents($project . '/var/site-backup/a.sql', "SELECT 1;\n");
        $connection = new class {
            public function executeStatement(string $sql): int
            {
                return 0;
            }
        };

        // No file matched.
        $none = new SqlFileStep('sql', 'SQL', ['var/site-backup/none-*.sql'], true, $connection, SqlFileStep::IMPORTER_PDO, null, null, null, $events);
        self::assertTrue($none->run($ctx, new SetupStepInput())->isSuccess());
        // The restore marker cannot be written: refused before anything is imported.
        mkdir($this->dir . '/ro', 0o500);
        $blocked = new SqlFileStep('sql', 'SQL', ['var/site-backup/a.sql'], false, $connection, SqlFileStep::IMPORTER_PDO, null, $this->dir . '/ro/storage/' . RestoreMarker::FILENAME, null, $events);
        self::assertFalse($blocked->run($ctx, new SetupStepInput())->isSuccess());
        // An empty file is skipped, nothing reaches the database.
        file_put_contents($project . '/var/site-backup/a.sql', "  \n");
        $empty = new SqlFileStep('sql', 'SQL', ['var/site-backup/a.sql'], false, $connection, SqlFileStep::IMPORTER_PDO, null, null, null, $events);
        self::assertTrue($empty->run($ctx, new SetupStepInput())->isSuccess());
        // The client importer is not wired.
        $unwired = new SqlFileStep('sql', 'SQL', ['var/site-backup/a.sql'], false, null, SqlFileStep::IMPORTER_CLIENT, null, null, null, $events);
        self::assertFalse($unwired->run($ctx, new SetupStepInput())->isSuccess());

        self::assertSame([], $events->events);
        @chmod($this->dir . '/ro', 0o700);
    }

    /**
     * Refused before the client starts: nothing can have been written, so nothing is announced.
     */
    public function testADbImportRefusedBeforeTheClientStartsDispatchesNothing(): void
    {
        file_put_contents($this->dir . '/in.sql', "SELECT 1;\n");
        $client = EngineFixtures::client($this->dir, 'fake-mysql', 'cat > /dev/null');
        $old    = EngineFixtures::client($this->dir, 'old-mysql', 'cat > /dev/null', 'mysql  Ver 8.0.20 for Linux on x86_64');
        $cases  = [
            'missing file'                   => [new DumpImporter('mysql://u:p@h/d', $client), $this->dir . '/missing.sql'],
            'client without the safe option' => [new DumpImporter('mysql://u:p@h/d', $old), $this->dir . '/in.sql'],
            'invalid database URL'           => [new DumpImporter('not-a-url', $client), $this->dir . '/in.sql'],
        ];
        $announced = [];
        foreach ($cases as $case => [$importer, $file]) {
            $events = new CapturingEventDispatcher();
            $tester = new CommandTester(new DatabaseImportCommand($importer, null, $events));
            self::assertSame(Command::FAILURE, $tester->execute(['file' => $file, '--force' => true]), $case);
            $announced[$case] = count($events->events);
        }

        self::assertSame(['missing file' => 0, 'client without the safe option' => 0, 'invalid database URL' => 0], $announced);
    }

    public function testAnSqlFileStepRefusedBeforeTheClientStartsDispatchesNothing(): void
    {
        $old = EngineFixtures::client($this->dir, 'old-mysql', 'cat > /dev/null', 'mysql  Ver 8.0.20 for Linux on x86_64');
        file_put_contents($this->dir . '/in.sql', "SELECT 1;\n");
        $events = new CapturingEventDispatcher();
        $step   = new SqlFileStep('sql', 'SQL', ['in.sql'], false, null, SqlFileStep::IMPORTER_CLIENT, new DumpImporter('mysql://u:p@h/d', $old), null, null, $events);

        self::assertFalse($step->run(new SetupContext($this->dir, 'post_restore'), new SetupStepInput())->isSuccess());
        self::assertSame([], $events->events);
    }

    /**
     * The operation lock is lost while the client writes: the client is stopped half-way, the exception goes on.
     */
    public function testADbImportThatLosesTheLockIsPartial(): void
    {
        $client = EngineFixtures::client($this->dir, 'slow-mysql', 'touch ' . $this->dir . '/wrote; exec sleep 20');
        file_put_contents($this->dir . '/in.sql', "SELECT 1;\n");
        $events = new CapturingEventDispatcher();
        $tester = new CommandTester(new DatabaseImportCommand(new DumpImporter('mysql://u:p@h/d', $client, operationLock: $this->lockLostMidImport()), null, $events));

        try {
            $tester->execute(['file' => $this->dir . '/in.sql', '--force' => true]);
            self::fail('the lost lock was swallowed');
        } catch (LockConflictedException) {
        }
        self::assertFileExists($this->dir . '/wrote');
        $imported = $events->of(DatabaseImportedEvent::class);
        self::assertCount(1, $imported);
        self::assertTrue($imported[0]->isPartial());
        self::assertSame('in.sql', $imported[0]->getReference());
    }

    public function testAnSqlFileStepThatLosesTheLockIsPartial(): void
    {
        $client = EngineFixtures::client($this->dir, 'slow-mysql', 'touch ' . $this->dir . '/wrote; exec sleep 20');
        file_put_contents($this->dir . '/in.sql', "SELECT 1;\n");
        $events = new CapturingEventDispatcher();
        $step   = new SqlFileStep('sql', 'SQL', ['in.sql'], false, null, SqlFileStep::IMPORTER_CLIENT, new DumpImporter('mysql://u:p@h/d', $client), null, $this->lockLostMidImport(), $events);

        $result = $step->run(new SetupContext($this->dir, 'post_restore'), new SetupStepInput());
        self::assertFalse($result->isSuccess());
        self::assertSame('SQL import failed for in.sql (Symfony\Component\Lock\Exception\LockConflictedException).', $result->getMessage());
        self::assertFileExists($this->dir . '/wrote');
        $imported = $events->of(DatabaseImportedEvent::class);
        self::assertCount(1, $imported);
        self::assertTrue($imported[0]->isPartial());
        self::assertSame('sql', $imported[0]->getReference());
    }

    /**
     * The lock error has no message of its own: the console and the stored progress still say what happened.
     */
    public function testAWizardThatLosesTheLockFailsWithAnErrorOnTheConsole(): void
    {
        $client              = EngineFixtures::client($this->dir, 'slow-mysql', 'exec sleep 20');
        [$wizard, $progress] = $this->clientWizard($client, $this->lockLostMidImport());
        $tester              = new CommandTester(new SetupCommand($wizard));

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('LockConflictedException', $tester->getDisplay());
        self::assertSame(SetupProgress::PHASE_FAILED, $progress->load()->getPhase());
    }

    /**
     * A client killed by a signal (e.g. the OOM killer): the step fails, the wizard does not submit the import again.
     */
    public function testAWizardWhoseClientIsKilledStoresTheFailure(): void
    {
        $events              = new CapturingEventDispatcher();
        [$wizard, $progress] = $this->clientWizard(EngineFixtures::client($this->dir, 'killed-mysql', 'kill -9 $$'), null, $events);
        try {
            $wizard->advance('p');
        } catch (Throwable) {
            // The stored progress below says what the wizard shows.
        }

        self::assertSame(SetupProgress::PHASE_FAILED, $progress->load()->getPhase());
        self::assertStringContainsString('SQL import failed for in.sql (Symfony\Component\Process\Exception\ProcessSignaledException).', (string) $progress->load()->getError());
        self::assertTrue($events->of(DatabaseImportedEvent::class)[0]->isPartial());
        self::assertCount(1, $events->of(SetupStepFailedEvent::class));
    }

    public function testAThrowingListenerDoesNotChangeTheDbImportResult(): void
    {
        file_put_contents($this->dir . '/in.sql', "SELECT 1;\n");
        $ok     = EngineFixtures::client($this->dir, 'fake-mysql', 'cat > /dev/null');
        $broken = EngineFixtures::client($this->dir, 'broken-mysql', 'cat > /dev/null; echo "ERROR 1064 (42000) at line 1: syntax" >&2; exit 1');

        $tester = new CommandTester(new DatabaseImportCommand(new DumpImporter('mysql://u:p@h/d', $ok), null, $this->failingListener()));
        self::assertSame(Command::SUCCESS, $tester->execute(['file' => $this->dir . '/in.sql', '--force' => true]));
        self::assertStringContainsString('SQL dump imported.', $tester->getDisplay());

        $tester = new CommandTester(new DatabaseImportCommand(new DumpImporter('mysql://u:p@h/d', $broken), null, $this->failingListener()));
        self::assertSame(Command::FAILURE, $tester->execute(['file' => $this->dir . '/in.sql', '--force' => true]));
        self::assertStringContainsString('ERROR 1064', $tester->getDisplay());
    }

    /**
     * The wizard saves the step's result: the stored progress never stays "running" because a listener threw.
     */
    public function testAThrowingListenerDoesNotLeaveTheWizardStepRunning(): void
    {
        file_put_contents($this->dir . '/in.sql', "SELECT 1;\n");
        $phases = [];
        foreach (['ok' => false, 'broken' => true] as $case => $fails) {
            $connection = new class($fails) {
                public function __construct(private readonly bool $fails)
                {
                }

                public function executeStatement(string $sql): int
                {
                    return $this->fails ? throw new RuntimeException('SQLSTATE[42000]: syntax error') : 0;
                }
            };
            $markers  = new SetupMarkerManager($this->dir . '/' . $case . '.required', $this->dir . '/' . $case . '.done');
            $progress = new FilesystemSetupProgressStorage($this->dir . '/' . $case . '-progress.json');
            $factory  = new SetupStepFactory(new ConsoleProcessRunner($this->dir, 'php', 30), $markers, new NullAdminUserProvisioner(), $connection, eventDispatcher: $this->failingListener());
            $wizard   = new SetupOrchestrator(
                projectDir: $this->dir,
                stepFactory: $factory,
                progressStorage: $progress,
                markers: $markers,
                profiles: ['p' => ['steps' => [['type' => 'sql_file', 'paths' => ['in.sql']]]]],
                defaultProfile: 'p',
            );
            try {
                $wizard->advance('p');
            } catch (RuntimeException) {
                // The stored progress below says what the panel shows.
            }
            $phases[$case] = $progress->load()->getPhase();
        }

        self::assertSame(['ok' => SetupProgress::PHASE_COMPLETED, 'broken' => SetupProgress::PHASE_FAILED], $phases);
    }

    /**
     * The exception class only: a listener's message may quote its own credentials.
     */
    public function testAListenerFailureIsLoggedWithTheExceptionClassOnly(): void
    {
        file_put_contents($this->dir . '/in.sql', "SELECT 1;\n");
        $importer = new DumpImporter('mysql://u:p@h/d', EngineFixtures::client($this->dir, 'fake-mysql', 'cat > /dev/null'));
        $logger   = new RecordingLogger();

        (new CommandTester(new DatabaseImportCommand($importer, null, $this->failingListener(), $logger)))->execute(['file' => $this->dir . '/in.sql', '--force' => true]);
        $step = new SqlFileStep('sql', 'SQL', ['in.sql'], false, null, SqlFileStep::IMPORTER_CLIENT, $importer, null, null, $this->failingListener(), $logger);
        self::assertTrue($step->run(new SetupContext($this->dir, 'post_restore'), new SetupStepInput())->isSuccess());

        $message = 'SiteBackup: a DatabaseImportedEvent listener failed; the result of the import is unchanged.';
        self::assertSame([
            ['level' => 'error', 'message' => $message, 'context' => ['bundle' => 'site_backup', 'action' => 'db_import', 'exception' => RuntimeException::class]],
            ['level' => 'error', 'message' => $message, 'context' => ['bundle' => 'site_backup', 'action' => 'setup_sql_file', 'exception' => RuntimeException::class]],
        ], $logger->records);
    }

    /**
     * @return array{0: SetupOrchestrator, 1: FilesystemSetupProgressStorage} a wizard whose only step imports in.sql
     *                                                                        with $client
     */
    private function clientWizard(string $client, ?BackupOperationLock $lock, ?CapturingEventDispatcher $events = null): array
    {
        file_put_contents($this->dir . '/in.sql', "SELECT 1;\n");
        $markers  = new SetupMarkerManager($this->dir . '/setup.required', $this->dir . '/setup.done');
        $progress = new FilesystemSetupProgressStorage($this->dir . '/setup-progress.json');
        $factory  = new SetupStepFactory(new ConsoleProcessRunner($this->dir, 'php', 30), $markers, new NullAdminUserProvisioner(), dumpImporter: new DumpImporter('mysql://u:p@h/d', $client), operationLock: $lock, eventDispatcher: $events);

        return [new SetupOrchestrator(
            projectDir: $this->dir,
            stepFactory: $factory,
            progressStorage: $progress,
            markers: $markers,
            profiles: ['p' => ['steps' => [['type' => 'sql_file', 'importer' => 'client', 'paths' => ['in.sql']]]]],
            defaultProfile: 'p',
            eventDispatcher: $events,
        ), $progress];
    }

    private function failingListener(): CapturingEventDispatcher
    {
        return new CapturingEventDispatcher(new RuntimeException('cache down: redis://user:listener-secret@cache'));
    }

    /**
     * A shared store that gives the key to another holder three seconds after it was taken (the first heartbeat comes
     * after five).
     */
    private function lockLostMidImport(): BackupOperationLock
    {
        $store = new class implements PersistingStoreInterface {
            private float $takenAt = 0.0;

            public function save(Key $key): void
            {
                $this->takenAt = microtime(true);
            }

            public function delete(Key $key): void
            {
            }

            public function exists(Key $key): bool
            {
                return true;
            }

            public function putOffExpiration(Key $key, float $ttl): void
            {
                if (microtime(true) - $this->takenAt > 3) {
                    throw new LockConflictedException();
                }
            }
        };

        return new BackupOperationLock($this->dir . '/locks', new LockFactory($store), 'sbb-lost', 60.0);
    }
}
