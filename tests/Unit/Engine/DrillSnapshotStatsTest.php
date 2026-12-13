<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Unit\Engine;

use DateTimeImmutable;
use InvalidArgumentException;
use Nowo\SiteBackupBundle\Backup\BackupArchiver;
use Nowo\SiteBackupBundle\Command\DrillProgressPrinter;
use Nowo\SiteBackupBundle\Command\RestoreDrillCommand;
use Nowo\SiteBackupBundle\Database\DumpImporter;
use Nowo\SiteBackupBundle\Database\DumpRowCounter;
use Nowo\SiteBackupBundle\Database\TableStatsCollector;
use Nowo\SiteBackupBundle\DependencyInjection\Configuration;
use Nowo\SiteBackupBundle\Drill\DrillProgressInterface;
use Nowo\SiteBackupBundle\Drill\DrillReport;
use Nowo\SiteBackupBundle\Drill\Remote\ConfiguredRemoteDrillSourceResolver;
use Nowo\SiteBackupBundle\Drill\Remote\DenyAllDrillApprovalGate;
use Nowo\SiteBackupBundle\Drill\Remote\NoArchivePasswordEscrow;
use Nowo\SiteBackupBundle\Drill\Remote\RemoteDrillRequest;
use Nowo\SiteBackupBundle\Drill\Remote\RemoteRestoreDrill;
use Nowo\SiteBackupBundle\Drill\RestoreDrill;
use Nowo\SiteBackupBundle\Drill\SnapshotTableStats;
use Nowo\SiteBackupBundle\Exception\DumpFailedException;
use Nowo\SiteBackupBundle\Model\BackupArtifact;
use Nowo\SiteBackupBundle\Model\BackupOptions;
use Nowo\SiteBackupBundle\Remote\InMemoryRemoteTarget;
use Nowo\SiteBackupBundle\Remote\RemoteBackupPublisher;
use Nowo\SiteBackupBundle\Restore\RestoreOrchestrator;
use Nowo\SiteBackupBundle\Service\SiteBackupManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

use function array_column;
use function array_keys;
use function array_slice;
use function count;
use function escapeshellarg;
use function explode;
use function file_get_contents;
use function file_put_contents;
use function implode;
use function json_decode;
use function str_repeat;
use function str_replace;
use function strlen;
use function touch;
use function unlink;

/**
 * 1.42.0 (Beacon/DEVOPS, first production remote drill): table statistics of the dump's snapshot, tolerated tables
 * and drill progress on stderr.
 */
final class DrillSnapshotStatsTest extends TestCase
{
    private const URL = 'mysql://app:pw@db/beacon';

    private string $root;

    private string $bin;

    protected function setUp(): void
    {
        $this->root = EngineFixtures::tempDir('sbb-1420-');
        $this->bin  = $this->root . '/bin';
        (new Filesystem())->mkdir([$this->bin, $this->root . '/project/config', $this->root . '/stats', $this->root . '/work', $this->root . '/locks']);
        file_put_contents($this->root . '/project/config/app.yaml', 'a: b');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    // ---------------------------------------------------------------- DumpRowCounter

    public function testCountsRowsOfMysqldumpOutput(): void
    {
        $dump = <<<'SQL'
            -- MySQL dump 10.13
            /*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
            DROP TABLE IF EXISTS `user`;
            CREATE TABLE `user` (
              `id` int NOT NULL,
              `name` varchar(20) DEFAULT NULL
            ) ENGINE=InnoDB;
            LOCK TABLES `user` WRITE;
            INSERT INTO `user` VALUES (1,'a'),(2,'it\'s; (x)'),(3,'it''s'),(4,_binary '\0\n'),(5,NULL);
            INSERT INTO `user` VALUES (6,'x\\');
            UNLOCK TABLES;
            CREATE TABLE `empty_table` (`id` int);
            CREATE TABLE IF NOT EXISTS plain (`id` int);
            INSERT IGNORE INTO `we``ird` (`id`, `p(x)`) VALUES (1,POINT(1,2)),(2,(3));
            REPLACE INTO plain VALUES (1);
              INSERT INTO `user` VALUES (7,'');
            DELIMITER ;;
            /*!50003 CREATE*/ /*!50003 TRIGGER `t` AFTER INSERT ON `user` FOR EACH ROW BEGIN
            INSERT INTO `audit` VALUES (NEW.id);
            END */;;
            DELIMITER ;
            INSERT INTO `user` VALUES (8,'last')
            ;
            SQL;
        // The last INSERT ends on the next line (ZJD-M3: a line break between tuples is fine).
        self::assertSame(['user' => 8, 'empty_table' => 0, 'plain' => 1, 'we`ird' => 2], $this->rowsOf($dump));

        $dump = str_replace("(8,'last')\n;", "(8,'last');", $dump);
        self::assertSame(['user' => 8, 'empty_table' => 0, 'plain' => 1, 'we`ird' => 2], $this->rowsOf($dump));
        // ZJD-M3: mariadb-dump 11.x writes one tuple per line, CRLF too.
        self::assertSame(['t' => 3], $this->rowsOf("CREATE TABLE `t` (`id` int);\nINSERT INTO `t` VALUES\n(1,'a'),\n(2,'b'),\r\n(3,'c');\n"));
        self::assertSame(['t' => 2], $this->rowsOf("CREATE TABLE `t` (`id` int);\nINSERT INTO `t` VALUES (1)\n,\n(2)\n;\n"));
        // A statement cut after a tuple still fails on the next statement line.
        self::assertNull($this->rowsOf("CREATE TABLE `t` (`id` int);\nINSERT INTO `t` VALUES\n(1),\nCREATE TABLE `u` (`id` int);\n"));
        // The last line without a newline is read too.
        self::assertSame(['t' => 2], $this->rowsOf("CREATE TABLE `t` (`id` int);\nINSERT INTO `t` VALUES (1),(2);"));
        self::assertSame(['t' => 0], $this->rowsOf('CREATE TABLE `t` (`id` int);'));
        self::assertSame([], $this->rowsOf(''));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideUnreadableDumps(): iterable
    {
        yield 'unterminated statement' => ["INSERT INTO `t` VALUES (1),(2)\n"];
        yield 'text between tuples' => ["INSERT INTO `t` VALUES (1) x (2);\n"];
        yield 'newline inside a tuple' => ["INSERT INTO `t` VALUES (1,\n2);\n"];
        yield 'semicolon inside a tuple' => ["INSERT INTO `t` VALUES (1;2);\n"];
        yield 'unknown INSERT form' => ["INSERT INTO `t` SET a = 1;\n"];
        yield 'unknown INSERT form on the last line' => ['INSERT INTO `t` SET a = 1;'];
        yield 'last line without its semicolon' => ['INSERT INTO `t` VALUES (1)'];
        yield 'open string at the end' => ["INSERT INTO `t` VALUES ('abc"];
        yield 'long open string at the end' => ["INSERT INTO `t` VALUES ('" . str_repeat('a', 70_000)];
        yield 'NO_BACKSLASH_ESCAPES' => ["/*!40101 SET SQL_MODE='NO_BACKSLASH_ESCAPES' */;\nINSERT INTO `t` VALUES ('a\\');\n"];
    }

    #[DataProvider('provideUnreadableDumps')]
    public function testUnreadableDumpsGiveNull(string $dump): void
    {
        self::assertNull($this->rowsOf($dump));
    }

    public function testMissingFileGivesNull(): void
    {
        self::assertNull(DumpRowCounter::count($this->root . '/missing.sql'));
    }

    public function testStatementsLongerThanOneReadAreCounted(): void
    {
        // A 2.5 MiB INSERT: strings and tuples cross the 1 MiB reads, escapes and doubled quotes on the boundaries.
        $value = str_repeat('a', 1_048_576 - 40);
        $rows  = [];
        for ($i = 0; $i < 3; ++$i) {
            $rows[] = "({$i},'" . $value . "\\'x''y')";
        }
        $dump = "CREATE TABLE `big` (`id` int);\nINSERT INTO `big` VALUES " . implode(',', $rows) . ";\nINSERT INTO `big` VALUES (9,'z');\n";
        // A comment line longer than the header buffer is skipped.
        $dump .= '-- ' . str_repeat('c', 70_000) . "\nINSERT INTO `big` VALUES (10,'w');\n";
        // A comment longer than a whole read.
        $dump .= '-- ' . str_repeat('d', 2_200_000) . "\nINSERT INTO `big` VALUES (11,'v');\n";
        self::assertSame(['big' => 6], $this->rowsOf($dump));

        // Every byte offset of a quote across a read boundary: a doubled quote and an escape exactly at the boundary.
        foreach ([1_048_575, 1_048_574, 1_048_573] as $cut) {
            $head = "INSERT INTO `b` VALUES ('";
            $pad  = str_repeat('p', $cut - strlen($head));
            self::assertSame(['b' => 2], $this->rowsOf($head . $pad . "''q\\'r'),(2);\n"), (string) $cut);
        }
    }

    // ---------------------------------------------------------------- drill import filter (ZJD-M2)

    public function testDrillImportsStripDefinersAndSqlLogBin(): void
    {
        $dump = <<<'SQL'
            /*!40101 SET NAMES utf8mb4 */;
            SET @@SESSION.SQL_LOG_BIN= 0;
            set sql_log_bin = 0;
            CREATE TABLE `t` (`id` int, `note` varchar(80));
            INSERT INTO `t` VALUES (1,'DEFINER=`root`@`localhost`');
            REPLACE INTO `t` VALUES (2,'DEFINER=root@localhost');
            /*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER `tr` BEFORE INSERT ON `t` FOR EACH ROW SET NEW.id = NEW.id */;
            /*!50013 DEFINER = 'root' @ '%' SQL SECURITY DEFINER */
            CREATE DEFINER=root@10.0.0.1 PROCEDURE `p`() SELECT 1;
            /*!50106 CREATE*/ /*!50117 DEFINER=`ro``ot`@`::1`*/ /*!50106 EVENT `e` ON SCHEDULE EVERY 1 DAY DO SELECT 1 */;
            ALTER DEFINER=`root`@`%` VIEW `v` AS SELECT 1;
            INSERT INTO `t` VALUES
            (3,'DEFINER=u@h'),
            (4,'CREATE DEFINER=u@h'),
              (5,' DEFINER = `x`@`y` ');
            SQL;
        // 1.42.1: every spelling of SET SQL_LOG_BIN is dropped, whatever the case.
        $expected = <<<'SQL'
            /*!40101 SET NAMES utf8mb4 */;
            CREATE TABLE `t` (`id` int, `note` varchar(80));
            INSERT INTO `t` VALUES (1,'DEFINER=`root`@`localhost`');
            REPLACE INTO `t` VALUES (2,'DEFINER=root@localhost');
            /*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER `tr` BEFORE INSERT ON `t` FOR EACH ROW SET NEW.id = NEW.id */;
            /*!50013  SQL SECURITY DEFINER */
            CREATE  PROCEDURE `p`() SELECT 1;
            /*!50106 CREATE*/ /*!50117 */ /*!50106 EVENT `e` ON SCHEDULE EVERY 1 DAY DO SELECT 1 */;
            ALTER  VIEW `v` AS SELECT 1;
            INSERT INTO `t` VALUES
            (3,'DEFINER=u@h'),
            (4,'CREATE DEFINER=u@h'),
              (5,' DEFINER = `x`@`y` ');

            SQL;
        file_put_contents($this->root . '/hostile.sql', $dump . "\n");

        // The sed script and its PHP twin (used by the EO-M3 / EO-R1 scan) agree line by line.
        $sed = new Process(['sed', '-E', DumpImporter::DRILL_FILTER, $this->root . '/hostile.sql'], null, ['LC_ALL' => 'C']);
        $sed->mustRun();
        self::assertSame($expected, $sed->getOutput());
        $twin = '';
        foreach (explode("\n", $dump) as $line) {
            $twin .= DumpImporter::drillFiltered($line . "\n");
        }
        self::assertSame($expected, $twin);

        // The client reads the filtered stream (drill imports only).
        $client   = EngineFixtures::client($this->root . '/bin', 'mysql-stdin', 'cat > "' . $this->root . '/stdin"');
        $importer = new DumpImporter('mysql://app:pw@db/app', $client);
        $importer->importInto($this->root . '/hostile.sql', 'drill_1');
        self::assertSame($expected, (string) file_get_contents($this->root . '/stdin'));
        $importer->importInto($this->root . '/hostile.sql', null);
        self::assertSame($dump . "\n", (string) file_get_contents($this->root . '/stdin'), 'a restore is never rewritten');

        // ZJD-I5: a missing or failing sed is reported as such (no pipefail in /bin/sh), even when the client succeeds.
        foreach (['/nonexistent/sed', EngineFixtures::client($this->root . '/bin', 'sed-fails', 'cat >/dev/null; exit 4')] as $sedBinary) {
            try {
                (new DumpImporter('mysql://app:pw@db/app', $client, sedBinary: $sedBinary))->importInto($this->root . '/hostile.sql', 'drill_1');
                self::fail('Expected DumpFailedException');
            } catch (DumpFailedException $e) {
                self::assertStringContainsString('the drill filter (sed -E, must be on the PATH) failed', $e->getMessage());
            }
        }

        // Removing a clause cannot reveal a statement the scan did not see.
        foreach (["/*!50017 DEFINER=`a`@`b` DROP TABLE app.users */;\n", "ALTER DEFINER=a@b DATABASE x;\n", "CREATE DEFINER=a@b DATABASE x;\n"] as $sql) {
            file_put_contents($this->root . '/bypass.sql', $sql);
            try {
                DumpImporter::assertSingleDatabaseDump($this->root . '/bypass.sql', 'drill_1');
                self::fail('Expected refusal of ' . $sql);
            } catch (DumpFailedException) {
                self::addToAssertionCount(1);
            }
        }
    }

    // ---------------------------------------------------------------- SnapshotTableStats

    public function testBuildMarksTablesWrittenDuringTheBackup(): void
    {
        $before = ['a' => ['rows' => 1, 'checksum' => '10'], 'b' => ['rows' => 2, 'checksum' => '20'], 'c' => ['rows' => 3, 'checksum' => '30'], 'q' => ['rows' => 0, 'checksum' => '0']];
        $after  = ['a' => ['rows' => 1, 'checksum' => '10'], 'b' => ['rows' => 5, 'checksum' => '21'], 'c' => ['rows' => 3, 'checksum' => '31'], 'q' => ['rows' => 0, 'checksum' => '0'], 'new' => ['rows' => 1, 'checksum' => '1']];
        $rows   = ['q' => 1, 'c' => 3, 'b' => 4, 'a' => 1];

        // ZJD-M1: `q` was not written (same live statistics before and after) but the dump holds another count: it is
        // not unstable, it keeps its live count and is listed in dump_differs (the drill then fails on it).
        self::assertSame(['version' => 1, 'rows' => ['a' => 1, 'b' => 4, 'c' => 3, 'q' => 0], 'unstable' => ['b', 'c', 'new'], 'dump_differs' => ['q']], SnapshotTableStats::build($before, $after, $rows));
        self::assertNull(SnapshotTableStats::build($before, $after, null));
        // A table present before and after the dump but not in it: the dump was not read.
        self::assertNull(SnapshotTableStats::build($before, $after, ['a' => 1]));
        // A table dropped during the backup is unstable, not a reading failure.
        self::assertSame(['version' => 1, 'rows' => ['a' => 1], 'unstable' => ['gone'], 'dump_differs' => []], SnapshotTableStats::build(['a' => $before['a'], 'gone' => $before['b']], ['a' => $after['a']], ['a' => 1]));
    }

    public function testExpectedUsesTheSnapshotOrFallsBack(): void
    {
        $live = ['a' => ['rows' => 1, 'checksum' => '10'], 'b' => ['rows' => 5, 'checksum' => '21'], 'c' => ['rows' => 7, 'checksum' => '70']];
        $meta = ['table_stats' => $live, SnapshotTableStats::META_KEY => ['version' => 1, 'rows' => ['a' => 1, 'b' => 4, 'c' => 6, '123' => 2], 'unstable' => ['b']]];

        $expected = SnapshotTableStats::expected($meta);
        self::assertTrue($expected['in_snapshot']);
        self::assertSame(['b'], $expected['unstable']);
        self::assertSame(['rows' => 1, 'checksum' => '10'], $expected['stats']['a']);
        self::assertSame(['rows' => 4, 'checksum' => null], $expected['stats']['b'], 'written during the backup: no checksum');
        self::assertSame(['rows' => 7, 'checksum' => '70'], $expected['stats']['c'], 'not written during the backup: the live statistics (ZJD-M1)');
        self::assertSame(['rows' => 2, 'checksum' => null], $expected['stats']['123'] ?? null, 'a numeric table name without live statistics');

        foreach ([
            null,
            'x',
            ['version' => 2, 'rows' => [], 'unstable' => []],
            ['version' => 1, 'rows' => 'x', 'unstable' => []],
            ['version' => 1, 'rows' => [], 'unstable' => 'x'],
            ['version' => 1, 'rows' => ['a' => -1], 'unstable' => []],
            ['version' => 1, 'rows' => ['a' => '1'], 'unstable' => []],
            ['version' => 1, 'rows' => ['a' => 1], 'unstable' => [1]],
        ] as $raw) {
            $legacy = SnapshotTableStats::expected(['table_stats' => $live, SnapshotTableStats::META_KEY => $raw]);
            self::assertFalse($legacy['in_snapshot']);
            self::assertSame($live, $legacy['stats']);
            self::assertSame([], $legacy['unstable']);
        }

        $this->expectException(InvalidArgumentException::class);
        SnapshotTableStats::expected([SnapshotTableStats::META_KEY => $meta[SnapshotTableStats::META_KEY]]);
    }

    // ---------------------------------------------------------------- backup side

    public function testBackupRecordsSnapshotStatisticsWithConcurrentWrites(): void
    {
        // Live statistics before the dump, then (once the dump ran) after it: `hot` was written during the backup.
        $this->live('beacon', ['cold' => [2, '111'], 'hot' => [3, '222']]);
        $this->live('beacon.after', ['cold' => [2, '111'], 'hot' => [5, '999']]);
        $artifact = $this->backup("CREATE TABLE `cold` (`id` int);\nINSERT INTO `cold` VALUES (1),(2);\nCREATE TABLE `hot` (`id` int);\nINSERT INTO `hot` VALUES (1),(2),(3),(4);\n");

        $meta = $artifact->getMeta();
        self::assertSame(['cold' => ['rows' => 2, 'checksum' => '111'], 'hot' => ['rows' => 5, 'checksum' => '999']], $meta['table_stats']);
        self::assertSame(['version' => 1, 'rows' => ['cold' => 2, 'hot' => 4], 'unstable' => ['hot'], 'dump_differs' => []], $meta[SnapshotTableStats::META_KEY]);
        self::assertSame([], $meta['warnings']);

        // The restored schema holds the dump: 4 hot rows, another checksum. The drill passes.
        $this->live('drill_a', ['cold' => [2, '111'], 'hot' => [4, '444']]);
        $report = $this->drill()->run($artifact, 'drill_a');
        self::assertTrue($report->passed);
        self::assertTrue($report->statsInSnapshot);
        self::assertSame(['hot'], $report->writtenDuringBackup);
        self::assertSame(2, $report->tablesChecked);

        // An incomplete import still fails, and a changed cold table too.
        $this->live('drill_b', ['cold' => [2, '112'], 'hot' => [3, '444']]);
        $report = $this->drill()->run($artifact, 'drill_b');
        self::assertFalse($report->passed);
        self::assertSame(['cold', 'hot'], array_column($report->mismatches, 'table'));

        // Imported copies keep the snapshot statistics.
        $imported = $this->archiver()->import($artifact->getAbsolutePath());
        self::assertSame($meta[SnapshotTableStats::META_KEY], $imported->getMeta()[SnapshotTableStats::META_KEY]);
    }

    public function testAQuietTableWhoseDumpDiffersFailsTheDrill(): void
    {
        // ZJD-M1: nobody wrote `cold` (same live statistics before and after), yet the dump holds one row of two (a
        // filter in the dump options): the backup warns and the drill compares it with the live statistics.
        $this->live('beacon', ['cold' => [2, '111'], 'hot' => [3, '222']]);
        $this->live('beacon.after', ['cold' => [2, '111'], 'hot' => [5, '999']]);
        $artifact = $this->backup("CREATE TABLE `cold` (`id` int);\nINSERT INTO `cold` VALUES (1);\nCREATE TABLE `hot` (`id` int);\nINSERT INTO `hot` VALUES (1),(2),(3),(4);\n");

        $meta = $artifact->getMeta();
        self::assertSame(['version' => 1, 'rows' => ['cold' => 2, 'hot' => 4], 'unstable' => ['hot'], 'dump_differs' => ['cold']], $meta[SnapshotTableStats::META_KEY]);
        self::assertStringContainsString('nobody wrote during the backup: cold', implode(' ', $meta['warnings']));

        // The restore holds what the dump held: 1 cold row. The drill fails on it, as in 1.41.
        $this->live('drill_q', ['cold' => [1, '101'], 'hot' => [4, '444']]);
        $report = $this->drill()->run($artifact, 'drill_q');
        self::assertFalse($report->passed);
        self::assertSame(['cold'], array_column($report->mismatches, 'table'));
        self::assertSame(['hot'], $report->writtenDuringBackup);
    }

    public function testBackupFallsBackWhenTheDumpIsNotReadable(): void
    {
        $this->live('beacon', ['user' => [3, '111']]);
        $artifact = $this->backup("-- not a dump\n");
        self::assertArrayNotHasKey(SnapshotTableStats::META_KEY, $artifact->getMeta());
        self::assertStringContainsString('could not be read as mysqldump output', implode(' ', $artifact->getMeta()['warnings']));
        self::assertSame(['user' => ['rows' => 3, 'checksum' => '111']], $artifact->getMeta()['table_stats']);
    }

    public function testStatisticsBeforeTheDumpThatHitTheLockWaitOnlyDropTheSnapshot(): void
    {
        $this->live('beacon', ['user' => [1, '1']]);
        touch($this->root . '/lock-before');
        $artifact = $this->backup("CREATE TABLE `user` (`id` int);\nINSERT INTO `user` VALUES (1);\n");
        self::assertArrayNotHasKey(SnapshotTableStats::META_KEY, $artifact->getMeta());
        self::assertSame(['user' => ['rows' => 1, 'checksum' => '1']], $artifact->getMeta()['table_stats']);
        self::assertStringContainsString('statistics before the dump', implode(' ', $artifact->getMeta()['warnings']));

        // Any other failure after the dump fails the backup too.
        unlink($this->root . '/lock-before');
        touch($this->root . '/fail-after');
        try {
            $this->backup("CREATE TABLE `user` (`id` int);\n");
            self::fail('Expected DumpFailedException');
        } catch (DumpFailedException $e) {
            self::assertStringContainsString('Table statistics failed', $e->getMessage());
        }
        unlink($this->root . '/fail-after');

        // Any other failure before the dump fails the backup, as after it.
        file_put_contents($this->root . '/lock-before', 'other');
        $this->expectException(DumpFailedException::class);
        $this->backup("CREATE TABLE `user` (`id` int);\n");
    }

    // ---------------------------------------------------------------- drill side

    public function testToleratedTablesAndOldArchives(): void
    {
        // A 1.41 archive: statistics read after the dump only.
        $old = new BackupArtifact('old', 'old.sql.gz', $this->root . '/old.sql.gz', new DateTimeImmutable(), 1, 'x', meta: ['table_stats' => ['http_log_entry' => ['rows' => 9, 'checksum' => '9'], 'user' => ['rows' => 1, 'checksum' => '1']]]);
        file_put_contents($this->root . '/old.sql', "CREATE TABLE `user` (`id` int);\n");
        $this->live('drill_t', ['http_log_entry' => [7, '7'], 'user' => [1, '1']]);
        $drill = $this->drill(['http_log*']);

        $report = $drill->drillDump($this->root . '/old.sql', RestoreDrill::expectedStats($old->getMeta()), 'drill_t');
        self::assertTrue($report->passed);
        self::assertSame([], $report->mismatches);
        self::assertSame(['http_log_entry'], array_column($report->tolerated, 'table'));
        self::assertFalse($report->statsInSnapshot);
        self::assertSame(['passed', 'tables_checked', 'mismatches', 'duration_seconds', 'tolerated', 'written_during_backup', 'stats_in_snapshot'], array_keys($report->toArray()));

        // Without the pattern the same drill fails; with a per-run pattern it passes.
        self::assertFalse($this->drill()->drillDump($this->root . '/old.sql', RestoreDrill::expectedStats($old->getMeta()), 'drill_t')->passed);
        self::assertTrue($this->drill()->drillDump($this->root . '/old.sql', RestoreDrill::expectedStats($old->getMeta()), 'drill_t', tolerateTables: ['http_log_entry'])->passed);

        foreach ([['bad pattern'], [''], [3], [str_repeat('a', 129)]] as $patterns) {
            try {
                RestoreDrill::assertTolerated($patterns);
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('fnmatch', $e->getMessage());
            }
        }
        // ZJD-L1: wildcards only would tolerate every table.
        foreach (['*', '**', '?*'] as $pattern) {
            try {
                RestoreDrill::assertTolerated([$pattern]);
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('matches every table', $e->getMessage());
            }
        }
        // ZJD-L1: a table missing from the restore is never tolerated.
        $this->live('drill_m', ['user' => [1, '1']]);
        $missing = $this->drill(['http_log*'])->drillDump($this->root . '/old.sql', RestoreDrill::expectedStats($old->getMeta()), 'drill_m');
        self::assertFalse($missing->passed);
        self::assertSame(['http_log_entry'], array_column($missing->mismatches, 'table'));
        self::assertSame([], $missing->tolerated);
        $this->expectException(InvalidArgumentException::class);
        $this->drill(['a b']);
    }

    public function testRunRefusesInvalidPatternsAndReportsProgress(): void
    {
        $this->live('beacon', ['user' => [1, '1']]);
        $artifact = $this->backup("CREATE TABLE `user` (`id` int);\nINSERT INTO `user` VALUES (1);\n");
        $this->live('drill_p', ['user' => [1, '1']]);

        try {
            $this->drill()->run($artifact, 'drill_p', tolerateTables: ['x y']);
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
        }

        $progress = new RecordingProgress();
        self::assertTrue($this->drill(poll: 0)->run($artifact, 'drill_p', tick: $progress)->passed);
        self::assertSame(['decrypt', 'import 0/1', 'import 1/1', 'import 1/1', 'compare 0/1', 'compare 1/1'], $this->withoutRepeats($progress->phases, 'import 1/1'));
        self::assertGreaterThan(0, $progress->beats);

        // A failing table count only skips the progress line.
        touch($this->root . '/count-fails');
        $progress = new RecordingProgress();
        self::assertTrue($this->drill(poll: 0)->run($artifact, 'drill_p', tick: $progress)->passed);
        self::assertSame(['decrypt', 'import 0/1', 'import 1/1', 'compare 0/1', 'compare 1/1'], $progress->phases);
    }

    public function testRemoteDrillReportsEveryPhase(): void
    {
        $this->live('beacon', ['user' => [1, '1']]);
        $artifact = $this->backup("CREATE TABLE `user` (`id` int);\nINSERT INTO `user` VALUES (1);\n");
        $target   = new InMemoryRemoteTarget();
        (new RemoteBackupPublisher())->publish($artifact, $target, 'runs/', 'runs/' . $artifact->getId() . '.tar.gz');
        $this->live('drill_r', ['user' => [1, '1']]);

        $remote   = new RemoteRestoreDrill($this->drill(restricted: true), $this->archiver(), new ConfiguredRemoteDrillSourceResolver($target, 'runs/'), new DenyAllDrillApprovalGate(), new NoArchivePasswordEscrow(), $this->root . '/locks', workDir: $this->root . '/work');
        $progress = new RecordingProgress();
        $result   = $remote->drill(new RemoteDrillRequest('ops', backupId: $artifact->getId(), schema: 'drill_r', tolerateTables: ['tmp_*']), tick: $progress);

        self::assertTrue($result->report->passed);
        self::assertTrue($result->report->statsInSnapshot);
        $phases = $progress->phases;
        self::assertMatchesRegularExpression('/^download 0\/\d+$/', $phases[0]);
        self::assertSame(['verify', 'decrypt', 'import 0/1', 'import 1/1', 'compare 0/1', 'compare 1/1'], array_slice($phases, -6));
        self::assertGreaterThan(0, $progress->beats);
        self::assertSame(['passed', 'tables_checked', 'mismatches', 'duration_seconds', 'tolerated', 'written_during_backup', 'stats_in_snapshot', 'drill_id', 'remote_key', 'signature_verified', 'escrow_used'], array_keys($result->toArray()));

        $this->expectException(InvalidArgumentException::class);
        new RemoteDrillRequest('ops', backupId: 'b1', tolerateTables: ['a;b']);
    }

    // ---------------------------------------------------------------- console

    public function testCommandProgressOnStderrAndWarnings(): void
    {
        $this->live('beacon', ['user' => [1, '1'], 'perf_transaction' => [2, '2']]);
        $this->live('beacon.after', ['user' => [1, '1'], 'perf_transaction' => [3, '3']]);
        $artifact = $this->backup("CREATE TABLE `user` (`id` int);\nINSERT INTO `user` VALUES (1);\nCREATE TABLE `perf_transaction` (`id` int);\nINSERT INTO `perf_transaction` VALUES (1),(2);\n");
        $archiver = $this->archiver();
        $manager  = new SiteBackupManager($archiver, new RestoreOrchestrator($this->root . '/project', $archiver, new MemoryRestoreProgressStorage(), []), new MemoryHistoryStorage());
        $tester   = new CommandTester(new RestoreDrillCommand($manager, $this->drill()));

        // --json: stdout is the JSON report alone, progress goes to stderr.
        $this->live('drill_c', ['user' => [1, '1'], 'perf_transaction' => [2, '5']]);
        self::assertSame(Command::SUCCESS, $tester->execute(['id' => $artifact->getId(), '--schema' => 'drill_c', '--json' => true], ['capture_stderr_separately' => true]));
        $json = json_decode($tester->getDisplay(), true);
        self::assertIsArray($json);
        self::assertTrue($json['stats_in_snapshot']);
        self::assertSame(['perf_transaction'], $json['written_during_backup']);
        self::assertStringContainsString('[drill] decrypt and extract', $tester->getErrorOutput());
        self::assertStringContainsString('[drill] compare 2/2 tables', $tester->getErrorOutput());

        // Human output: the note, then tolerated differences as warnings (exit 0) or failures (exit 1).
        $this->live('drill_c', ['user' => [2, '1'], 'perf_transaction' => [2, '5']]);
        self::assertSame(Command::SUCCESS, $tester->execute(['id' => $artifact->getId(), '--schema' => 'drill_c', '--tolerate-table' => ['us*']]));
        $display = $tester->getDisplay();
        self::assertStringContainsString('Written during the backup', $display);
        self::assertStringContainsString('1 tolerated table(s) differ', $display);
        self::assertStringContainsString(' - user: rows 1 / 2', $display);
        self::assertStringContainsString('Drill passed: 1 tables match', $display);
        self::assertStringNotContainsString('[drill]', $display, 'no progress without --json or -v');

        self::assertSame(Command::FAILURE, $tester->execute(['id' => $artifact->getId(), '--schema' => 'drill_c'], ['capture_stderr_separately' => true, 'verbosity' => OutputInterface::VERBOSITY_VERBOSE]));
        self::assertStringContainsString('Drill failed: 1 of 2 tables differ', $tester->getDisplay());
        self::assertStringContainsString('[drill] import', $tester->getErrorOutput());

        self::assertSame(2, $tester->execute(['id' => $artifact->getId(), '--tolerate-table' => ['a b']]));
        // ZJD-L2: with --json, an error is JSON on stdout and text on stderr.
        foreach ([['id' => 'nope'], ['id' => $artifact->getId(), '--tolerate-table' => ['*']]] as $input) {
            self::assertSame(2, $tester->execute([...$input, '--json' => true], ['capture_stderr_separately' => true]));
            $error = json_decode($tester->getDisplay(), true);
            self::assertIsArray($error);
            self::assertIsString($error['error']);
            self::assertStringContainsString($error['error'] === 'Unknown backup id or invalid --row-tolerance.' ? 'Unknown backup id' : 'matches every table', $tester->getErrorOutput());
        }
        self::assertSame(2, $tester->execute(['id' => $artifact->getId(), '--remote' => true, '--tolerate-table' => ['a b']]));
    }

    public function testProgressPrinterThrottlesAndFormats(): void
    {
        $out     = new BufferedOutput();
        $printer = new DrillProgressPrinter($out);
        $printer();
        $printer->progress(DrillProgressInterface::DOWNLOAD, 0, 2_097_152);
        $printer->progress(DrillProgressInterface::DOWNLOAD, 1_048_576, 2_097_152);
        $printer->progress(DrillProgressInterface::DOWNLOAD, 2_097_152, 2_097_152);
        $printer->progress(DrillProgressInterface::VERIFY);
        $printer->progress('custom');
        self::assertSame("[drill] download 0.0 / 2.0 MB\n[drill] download 2.0 / 2.0 MB\n[drill] verify (size, SHA-256, signature)\n[drill] custom\n", $out->fetch());
        self::assertSame('[drill] import 3/9 tables', DrillProgressPrinter::line('import', 3, 9));
    }

    public function testTolerateTablesConfiguration(): void
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [[]]);
        self::assertSame([], $config['backup']['drill']['tolerate_tables']);
        $config = (new Processor())->processConfiguration(new Configuration(), [['backup' => ['drill' => ['tolerate_tables' => ['http_log*', 'perf_[ab]?']]]]]);
        self::assertSame(['http_log*', 'perf_[ab]?'], $config['backup']['drill']['tolerate_tables']);

        try {
            (new Processor())->processConfiguration(new Configuration(), [['backup' => ['drill' => ['tolerate_tables' => ['*']]]]]);
            self::fail('Expected InvalidConfigurationException');
        } catch (InvalidConfigurationException $e) {
            self::assertStringContainsString('not wildcards only', $e->getMessage());
        }
        $this->expectException(InvalidConfigurationException::class);
        (new Processor())->processConfiguration(new Configuration(), [['backup' => ['drill' => ['tolerate_tables' => ['a b']]]]]);
    }

    public function testReportDefaultsKeepTheConstructorCompatible(): void
    {
        $report = new DrillReport(true, 1, [], 0.5);
        self::assertSame([], $report->tolerated);
        self::assertSame([], $report->writtenDuringBackup);
        self::assertFalse($report->statsInSnapshot);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @return array<string, int>|null
     */
    private function rowsOf(string $dump): ?array
    {
        $file = $this->root . '/count.sql';
        file_put_contents($file, $dump);

        return DumpRowCounter::count($file);
    }

    /**
     * @param list<string> $phases
     *
     * @return list<string>
     */
    private function withoutRepeats(array $phases, string $repeated): array
    {
        $out = [];
        foreach ($phases as $phase) {
            if ($phase === $repeated && ($out[count($out) - 1] ?? null) === $repeated && ($out[count($out) - 2] ?? null) === $repeated) {
                continue;
            }
            $out[] = $phase;
        }

        return $out;
    }

    private function backup(string $dump): BackupArtifact
    {
        file_put_contents($this->root . '/dump.sql', $dump);
        @unlink($this->root . '/stats/dumped');
        $command  = '(cat ' . escapeshellarg($this->root . '/dump.sql') . ' && touch ' . escapeshellarg($this->root . '/stats/dumped') . ')';
        $archiver = new BackupArchiver($this->root . '/project', $this->root . '/storage', ['config'], [], $command, 60, workDir: $this->root . '/work', statsCollector: new TableStatsCollector(self::URL, $this->client()));

        return $archiver->create(new BackupOptions(includeFiles: false, recordTableStats: true));
    }

    private function archiver(): BackupArchiver
    {
        return new BackupArchiver($this->root . '/project', $this->root . '/storage', ['config'], [], null, 60, workDir: $this->root . '/work');
    }

    /**
     * @param list<string> $tolerate
     */
    private function drill(array $tolerate = [], int $poll = RestoreDrill::IMPORT_POLL_SECONDS, bool $restricted = false): RestoreDrill
    {
        return new RestoreDrill($this->archiver(), new DumpImporter(self::URL, $this->client()), new TableStatsCollector(self::URL, $this->client()), $this->root . '/work', restrictedAccount: $restricted, tolerateTables: $tolerate, importPollSeconds: $poll);
    }

    /**
     * Statistics the fake client serves for a schema; `<schema>.after` once the dump ran.
     *
     * @param array<string, array{0: int, 1: string}> $tables
     */
    private function live(string $schema, array $tables): void
    {
        $names = $counts = $checksums = '';
        foreach ($tables as $table => [$rows, $checksum]) {
            $names .= $table . "\n";
            $counts .= $table . "\t" . $rows . "\n";
            $checksums .= 'db.' . $table . "\t" . $checksum . "\n";
        }
        file_put_contents($this->root . '/stats/' . $schema . '.names', $names);
        file_put_contents($this->root . '/stats/' . $schema . '.counts', $counts);
        file_put_contents($this->root . '/stats/' . $schema . '.checksums', $checksums);
        file_put_contents($this->root . '/stats/' . $schema . '.n', (string) count($tables));
    }

    private function client(): string
    {
        $root = $this->root;

        return EngineFixtures::client($this->bin, 'fake-mysql', <<<SH
            db=""; sql=""
            for a in "\$@"; do case "\$a" in --execute=*) sql="\${a#--execute=}";; esac; db="\$a"; done
            s="\$db"
            if [ -f "{$root}/stats/dumped" ] && [ -f "{$root}/stats/\$db.after.names" ]; then s="\$db.after"; fi
            if [ -n "\$sql" ] && [ -f "{$root}/stats/dumped" ] && [ "\$db" = "beacon" ] && [ -f "{$root}/fail-after" ]; then echo "ERROR 1045 (28000): denied" >&2; exit 1; fi
            if [ -n "\$sql" ] && [ ! -f "{$root}/stats/dumped" ] && [ "\$db" = "beacon" ] && [ -f "{$root}/lock-before" ]; then
              if [ -s "{$root}/lock-before" ]; then echo "ERROR 1045 (28000): denied" >&2; exit 1; fi
              echo "ERROR 1205 (HY000) at line 1: Lock wait timeout exceeded" >&2; exit 1
            fi
            case "\$sql" in
              "CREATE DATABASE"*|"DROP DATABASE"*) echo "\$sql" >> "{$root}/statements";;
              "SELECT COUNT(*) FROM information_schema"*) if [ -f "{$root}/count-fails" ]; then echo "ERROR 2013 (HY000): lost" >&2; exit 1; fi; cat "{$root}/stats/\$s.n";;
              *information_schema*) cat "{$root}/stats/\$s.names" 2>/dev/null;;
              *"UNION ALL"*|"SELECT '"*) cat "{$root}/stats/\$s.counts" 2>/dev/null;;
              "CHECKSUM TABLE"*) cat "{$root}/stats/\$s.checksums" 2>/dev/null; echo "Table\tChecksum\textra";;
              "") cat > "{$root}/imported-\$db.sql"; sleep 0.3;;
            esac
            exit 0
            SH);
    }
}

/**
 * Records the drill phases ("phase done/total") and heartbeats.
 */
final class RecordingProgress implements DrillProgressInterface
{
    /** @var list<string> */
    public array $phases = [];

    public int $beats = 0;

    public function __invoke(): void
    {
        ++$this->beats;
    }

    public function progress(string $phase, int $done = 0, int $total = 0): void
    {
        $this->phases[] = $total > 0 || $phase === self::IMPORT || $phase === self::COMPARE ? $phase . ' ' . $done . '/' . $total : $phase;
    }
}
