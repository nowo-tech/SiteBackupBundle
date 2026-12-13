<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Unit\Engine;

use DateTimeImmutable;
use InvalidArgumentException;
use Nowo\SiteBackupBundle\Backup\BackupArchiver;
use Nowo\SiteBackupBundle\Command\CreateBackupCommand;
use Nowo\SiteBackupBundle\Database\BuiltinMysqlDumper;
use Nowo\SiteBackupBundle\Database\DedicatedAccountUrl;
use Nowo\SiteBackupBundle\Database\DumpImporter;
use Nowo\SiteBackupBundle\Database\TableStatsCollector;
use Nowo\SiteBackupBundle\Drill\DrillAccount;
use Nowo\SiteBackupBundle\Drill\RestoreDrill;
use Nowo\SiteBackupBundle\Incremental\IncrementalBackupManagerInterface;
use Nowo\SiteBackupBundle\Model\BackupArtifact;
use Nowo\SiteBackupBundle\Model\BackupOptions;
use Nowo\SiteBackupBundle\Restore\RestoreOrchestrator;
use Nowo\SiteBackupBundle\Service\SiteBackupManager;
use Nowo\SiteBackupBundle\Service\SiteBackupManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

use function implode;

/**
 * 1.39.0: table statistics for CLI backups (--[no-]record-table-stats, backup.drill.record_table_stats), the drill
 * account resolved at runtime (empty / unset = the live account) and the masking-policy warning.
 */
final class DrillStatsAndUrlTest extends TestCase
{
    private const LIVE = 'mysql://app:pw@db/beacon';

    private const DRILL = 'mysql://drill:pw@db/beacon_drill';

    private string $root;

    protected function setUp(): void
    {
        $this->root = EngineFixtures::tempDir('sbb-1390-');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    public function testDedicatedAccountUrlTreatsEmptyAsUnset(): void
    {
        self::assertSame(self::LIVE, DedicatedAccountUrl::resolve(null, self::LIVE));
        self::assertSame(self::LIVE, DedicatedAccountUrl::resolve('', self::LIVE));
        self::assertSame(self::LIVE, DedicatedAccountUrl::resolve("  \n", self::LIVE));
        self::assertSame(self::DRILL, DedicatedAccountUrl::resolve(' ' . self::DRILL . ' ', self::LIVE));
        self::assertSame('', DedicatedAccountUrl::resolve(null, null));
        self::assertSame('', DedicatedAccountUrl::resolve(false, ''));

        self::assertFalse(DedicatedAccountUrl::isDedicated(null, self::LIVE));
        self::assertFalse(DedicatedAccountUrl::isDedicated('', self::LIVE));
        self::assertFalse(DedicatedAccountUrl::isDedicated(' ', self::LIVE));
        self::assertFalse(DedicatedAccountUrl::isDedicated(self::LIVE, self::LIVE), 'the live URL is not a dedicated account');
        self::assertTrue(DedicatedAccountUrl::isDedicated(self::DRILL, self::LIVE));
        self::assertTrue(DedicatedAccountUrl::isDedicated(self::DRILL, null));
    }

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function provideDrillUrls(): iterable
    {
        yield 'unset env (default:: = null)' => [null, false];
        yield 'literal empty' => ['', false];
        yield 'blank' => ['   ', false];
        yield 'same as the live URL' => [self::LIVE, false];
        yield 'dedicated account' => [self::DRILL, true];
    }

    #[DataProvider('provideDrillUrls')]
    public function testDrillAccountFactories(mixed $drillUrl, bool $dedicated): void
    {
        $liveImporter  = new DumpImporter(self::LIVE);
        $liveCollector = new TableStatsCollector(self::LIVE);

        $importer  = DrillAccount::importer($drillUrl, self::LIVE, $liveImporter, '/usr/bin/mysql', true, 42);
        $collector = DrillAccount::collector($drillUrl, self::LIVE, $liveCollector, '/usr/bin/mysql', true, 42);
        self::assertSame($dedicated, DrillAccount::isRestricted($drillUrl, self::LIVE));

        if (!$dedicated) {
            // Today's behaviour: the live services themselves (their operation lock included).
            self::assertSame($liveImporter, $importer);
            self::assertSame($liveCollector, $collector);

            return;
        }

        self::assertNotSame($liveImporter, $importer);
        self::assertSame('beacon_drill', $importer->databaseName());
        self::assertSame(self::DRILL, (new ReflectionProperty(TableStatsCollector::class, 'databaseUrl'))->getValue($collector));
        self::assertSame('/usr/bin/mysql', (new ReflectionProperty(DumpImporter::class, 'clientBinary'))->getValue($importer));
        self::assertTrue((new ReflectionProperty(TableStatsCollector::class, 'skipSslVerifyServerCert'))->getValue($collector));
        self::assertSame(42, (new ReflectionProperty(DumpImporter::class, 'timeoutSeconds'))->getValue($importer));
    }

    public function testUnsetDrillUrlKeepsImportedArchivesRefused(): void
    {
        $archiver = new BackupArchiver($this->root . '/project', $this->root . '/storage', [], [], null, 60);
        $live     = new DumpImporter(self::LIVE);
        $drill    = new RestoreDrill(
            $archiver,
            DrillAccount::importer(null, self::LIVE, $live, 'mysql', false, 60),
            DrillAccount::collector(null, self::LIVE, new TableStatsCollector(self::LIVE), 'mysql', false, 60),
            liveImporter: $live,
            restrictedAccount: DrillAccount::isRestricted(null, self::LIVE),
        );
        $imported = new BackupArtifact('b1', 'b1.tar.gz', $this->root . '/b1.tar.gz', new DateTimeImmutable(), 1, 'x', meta: ['imported_from' => 'elsewhere', 'table_stats' => ['t' => ['rows' => 1]]]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Drilling an imported archive needs backup.drill.database_url');
        $drill->run($imported, 'drill_x');
    }

    public function testSkipBinlogRefusesImportedArchives(): void
    {
        // 1.43 (ZJJ-2): SESSION_VARIABLES_ADMIN widens what a foreign dump could do; own archives are drilled.
        $archiver = new BackupArchiver($this->root . '/project', $this->root . '/storage', [], [], null, 60);
        $live     = new DumpImporter(self::LIVE);
        $drill    = new RestoreDrill(
            $archiver,
            DrillAccount::importer(self::DRILL, self::LIVE, $live, 'mysql', false, 60, null, true),
            DrillAccount::collector(self::DRILL, self::LIVE, new TableStatsCollector(self::LIVE), 'mysql', false, 60),
            liveImporter: $live,
            restrictedAccount: DrillAccount::isRestricted(self::DRILL, self::LIVE),
        );
        $imported = new BackupArtifact('b1', 'b1.tar.gz', $this->root . '/b1.tar.gz', new DateTimeImmutable(), 1, 'x', meta: ['imported_from' => 'elsewhere', 'table_stats' => ['t' => ['rows' => 1]]]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('backup.drill.skip_binlog is refused for imported archives');
        $drill->run($imported, 'drill_x');
    }

    public function testDrillWithoutStatsNamesTheFlagAndThePlanSetting(): void
    {
        $archiver = new BackupArchiver($this->root . '/project', $this->root . '/storage', [], [], null, 60);
        $drill    = new RestoreDrill($archiver, new DumpImporter(self::LIVE), new TableStatsCollector(self::LIVE));
        $plain    = new BackupArtifact('b2', 'b2.tar.gz', $this->root . '/b2.tar.gz', new DateTimeImmutable(), 1, 'x');

        try {
            $drill->run($plain, 'drill_x');
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            self::assertSame(RestoreDrill::NO_TABLE_STATS, $e->getMessage());
            self::assertStringContainsString('--record-table-stats', $e->getMessage());
            self::assertStringContainsString('backup.drill.record_table_stats', $e->getMessage());
            self::assertStringContainsString('record table statistics', $e->getMessage());
        }
    }

    public function testManagerDefaultOptionsFollowTheConfiguredDefault(): void
    {
        $archiver = new BackupArchiver($this->root . '/project', $this->root . '/storage', [], [], null, 60);
        $restore  = new RestoreOrchestrator($this->root . '/project', $archiver, new MemoryRestoreProgressStorage(), []);

        self::assertFalse((new SiteBackupManager($archiver, $restore, new MemoryHistoryStorage()))->defaultOptions()->recordTableStats);
        self::assertTrue((new SiteBackupManager($archiver, $restore, new MemoryHistoryStorage(), defaultRecordTableStats: true))->defaultOptions('l', 'a')->recordTableStats);
    }

    /**
     * @return iterable<string, array{bool, array<string, mixed>, bool}>
     */
    public static function provideCreateFlags(): iterable
    {
        yield 'default off' => [false, [], false];
        yield 'default on' => [true, [], true];
        yield 'flag on a default off' => [false, ['--record-table-stats' => true], true];
        yield 'opt-out of a default on' => [true, ['--no-record-table-stats' => true], false];
        yield 'files-only backup ignores the default' => [true, ['--no-database' => true], false];
    }

    /**
     * @param array<string, mixed> $input
     */
    #[DataProvider('provideCreateFlags')]
    public function testCreateCommandRecordTableStats(bool $default, array $input, bool $expected): void
    {
        $captured = null;
        $tester   = new CommandTester(new CreateBackupCommand($this->manager($default, $captured)));

        self::assertSame(Command::SUCCESS, $tester->execute($input), $tester->getDisplay());
        self::assertInstanceOf(BackupOptions::class, $captured);
        self::assertSame($expected, $captured->recordTableStats);
    }

    public function testCreateCommandRefusesTableStatsOnAnIncremental(): void
    {
        $captured = null;
        $tester   = new CommandTester(new CreateBackupCommand($this->manager(false, $captured)));

        self::assertSame(Command::INVALID, $tester->execute(['--incremental-of' => 'parent', '--record-table-stats' => true]));
        self::assertNull($captured);
    }

    public function testMaskingWarningSaysTheDataIsComplete(): void
    {
        self::assertStringContainsString('performance_schema.column_masking_policy', BuiltinMysqlDumper::MASKING_WARNING);
        self::assertStringContainsString('still complete for the data', BuiltinMysqlDumper::MASKING_WARNING);
        self::assertStringContainsString('CREATE MASKING POLICY', BuiltinMysqlDumper::MASKING_WARNING);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideMaskingErrors(): iterable
    {
        yield 'policy list' => ['when trying to dump masking policies'];
        // mysqldump 9.7 prints its second masking error with this spelling.
        yield 'policy details (sic)' => ['when trying to dump masking polciies'];
    }

    #[DataProvider('provideMaskingErrors')]
    public function testMaskingErrorIsAWarningNotAFailure(string $tail): void
    {
        $dump = EngineFixtures::script($this->root, 'masking-dump', <<<SH
            if [ "\$1" = "--version" ]; then echo "mysqldump  Ver 9.7.2 for Linux on x86_64 (MySQL Community Server - GPL)"; exit 0; fi
            for a in "\$@"; do case "\$a" in --result-file=*) out="\${a#--result-file=}";; esac; done
            echo "mysqldump: Error: 'SELECT command denied to user 'bk'@'h' for table 'column_masking_policy'' {$tail}" >&2
            printf -- "CREATE TABLE t (id INT);\\n-- Dump completed\\n" > "\$out"
            SH);
        $report = (new BuiltinMysqlDumper(self::LIVE, $dump))->dump($this->root . '/dump.sql');

        self::assertStringContainsString('column masking policies', implode(' ', $report->warnings));
    }

    /**
     * @param-out BackupOptions|null $captured
     */
    private function manager(bool $defaultStats, ?BackupOptions &$captured): SiteBackupManagerInterface
    {
        $manager = $this->createMockForIntersectionOfInterfaces([SiteBackupManagerInterface::class, IncrementalBackupManagerInterface::class]);
        $manager->method('defaultOptions')->willReturnCallback(static fn (?string $label = null, ?string $createdBy = null): BackupOptions => new BackupOptions(label: $label, createdBy: $createdBy, recordTableStats: $defaultStats));
        $manager->method('createBackup')->willReturnCallback(function (BackupOptions|string|null $options) use (&$captured): BackupArtifact {
            $captured = $options instanceof BackupOptions ? $options : null;

            return new BackupArtifact('b3', 'b3.tar.gz', $this->root . '/b3.tar.gz', new DateTimeImmutable(), 1, 'x');
        });

        return $manager;
    }
}
