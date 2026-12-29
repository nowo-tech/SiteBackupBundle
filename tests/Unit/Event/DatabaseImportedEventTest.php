<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Unit\Event;

use Nowo\SiteBackupBundle\Command\DatabaseImportCommand;
use Nowo\SiteBackupBundle\Database\DumpImporter;
use Nowo\SiteBackupBundle\Event\DatabaseImportedEvent;
use Nowo\SiteBackupBundle\Event\SiteBackupEvents;
use Nowo\SiteBackupBundle\Incremental\RestoreMarker;
use Nowo\SiteBackupBundle\Lock\BackupOperationLock;
use Nowo\SiteBackupBundle\Setup\SetupContext;
use Nowo\SiteBackupBundle\Setup\SetupStepInput;
use Nowo\SiteBackupBundle\Setup\Step\SqlFileStep;
use Nowo\SiteBackupBundle\Tests\Unit\CapturingEventDispatcher;
use Nowo\SiteBackupBundle\Tests\Unit\Engine\EngineFixtures;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

use function chmod;
use function file_put_contents;
use function mkdir;

/**
 * 1.44+: {@see DatabaseImportedEvent} from `nowo:site-backup:db-import` and the setup wizard's SQL file step (the
 * chain restore is covered in ChainBackupFlowTest).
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
}
