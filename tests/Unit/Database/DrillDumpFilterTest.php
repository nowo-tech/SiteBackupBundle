<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Unit\Database;

use InvalidArgumentException;
use Nowo\SiteBackupBundle\Database\DrillDumpFilter;
use Nowo\SiteBackupBundle\Database\DumpImporter;
use Nowo\SiteBackupBundle\DependencyInjection\SiteBackupExtension;
use Nowo\SiteBackupBundle\Drill\DrillAccount;
use Nowo\SiteBackupBundle\Exception\DumpFailedException;
use Nowo\SiteBackupBundle\Tests\Unit\Engine\EngineFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

use function array_diff_key;
use function array_flip;
use function array_keys;
use function array_map;
use function explode;
use function fclose;
use function fgets;
use function file_get_contents;
use function file_put_contents;
use function fopen;
use function implode;
use function md5;
use function str_contains;
use function str_ends_with;
use function str_repeat;
use function str_replace;

/**
 * 1.43 (Beacon/DEVOPS, audit ZJJ): drill imports drop `SET … SQL_LOG_BIN` lines, `SET @@GLOBAL.GTID_PURGED`,
 * `SET GLOBAL gtid_slave_pos` and `CHANGE MASTER|REPLICATION SOURCE TO` outside DELIMITER blocks (routine bodies are
 * kept byte for byte). The sed script and its PHP twin (the scans) must agree byte for byte on real mysqldump 9.7 / 8.4
 * and mariadb-dump 11.8 output (busybox sed in the dev image, GNU sed in CI).
 */
final class DrillDumpFilterTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/../../Fixtures/drill-dumps/';

    private const INIT = '--init-command=SET SESSION sql_log_bin = 0';

    private string $root;

    protected function setUp(): void
    {
        $this->root = EngineFixtures::tempDir('sbb-143-');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    /**
     * @return iterable<string, array{string, list<int>, array<int, string>}>
     */
    public static function realDumps(): iterable
    {
        // [file, dropped lines, line => DEFINER clause removed]
        $mysql = [80 => 'DEFINER=`root`@`%`', 60 => 'DEFINER=`root`@`%`'];
        yield 'mysqldump 9.7.4, --set-gtid-purged=AUTO, three GTID sets' => ['mysqldump-9.7.4-gtid-auto.sql', [17, 18, 24, 25, 26, 88], $mysql];
        yield 'mysqldump 8.4.13, --set-gtid-purged=ON' => ['mysqldump-8.4.13-gtid-on.sql', [17, 18, 24, 25, 26, 88], $mysql];
        yield 'mysqldump 8.4.13, --set-gtid-purged=COMMENTED (a comment: kept)' => ['mysqldump-8.4.13-gtid-commented.sql', [17, 18, 88], $mysql];
        yield 'mariadb-dump 11.8.10, --gtid --master-data=1' => ['mariadb-dump-11.8.10-gtid-master-data-1.sql', [18, 83], [67 => 'DEFINER=`root`@`localhost`']];
    }

    /**
     * @param list<int> $dropped
     * @param array<int, string> $definers
     */
    #[DataProvider('realDumps')]
    public function testRealDumps(string $file, array $dropped, array $definers): void
    {
        $dump  = (string) file_get_contents(self::FIXTURES . $file);
        $lines = explode("\n", $dump);
        foreach ($definers as $number => $clause) {
            self::assertStringContainsString($clause, $lines[$number - 1]);
            $lines[$number - 1] = str_replace($clause, '', $lines[$number - 1]);
        }
        // explode() numbers from 0, dump lines from 1.
        $expected = implode("\n", array_diff_key($lines, array_flip(array_map(static fn (int $n): int => $n - 1, $dropped))));
        self::assertSame($expected, $this->sed($dump), $file);
        self::assertSame($expected, DrillDumpFilter::filter($dump), $file);
        self::assertDoesNotMatchRegularExpression('/^\s*(SET\s+(@@GLOBAL\.|GLOBAL\s)|CHANGE\s)/mi', $expected, 'no global GTID or replication statement reaches the client');

        foreach ([false, true] as $skip) {
            // The drill import streams exactly these bytes; the scans accept them.
            $client = EngineFixtures::client($this->root, 'mysql-' . ($skip ? 'skip' : 'log'), 'case "$*" in *version_comment*) echo "8.4.13 MySQL Community Server - GPL 0"; exit 0;; esac; printf "%s\n" "$@" > "' . $this->root . '/argv"; cat > "' . $this->root . '/stdin"');
            $path   = $this->root . '/' . $file;
            file_put_contents($path, $dump);
            (new DumpImporter('mysql://drill:pw@db/home', $client, drillSkipBinlog: $skip))->importInto($path, 'drill_1');
            self::assertSame($expected, (string) file_get_contents($this->root . '/stdin'));
            $init = '--init-command=SET NAMES utf8mb4, ' . ($skip ? 'SESSION sql_log_bin = 0, ' : '') . DumpImporter::DRILL_INIT_SQL_MODE;
            self::assertContains($init, explode("\n", (string) file_get_contents($this->root . '/argv')));
        }
    }

    public function testEdgeCasesAgreeWithSed(): void
    {
        $dump = implode("\n", [
            '/*!40101 SET NAMES utf8mb4 */;',
            'SET @MYSQLDUMP_TEMP_LOG_BIN = @@SESSION.SQL_LOG_BIN;',
            'set sql_log_bin = 0;',
            '  Set @@local.Sql_Log_Bin:=0;',
            'SET SESSION sql_log_bin=1;',
            "SET @@SESSION.SQL_LOG_BIN= 0;\r",
            'SET @sql_log_bin_backup = 1;',
            "set global gtid_purged='x:1';",
            "SET @@GLOBAL.GTID_PURGED=/*!80000 '+'*/ 'a:1,",
            'b:1-5,',
            "c:7';   ",
            'INSERT INTO `t` VALUES (1);',
            "SET @@global.gtid_slave_pos = '0-1-1,",
            "SET GLOBAL gtid_slave_pos='0-1-2';",
            "1-2-3';\r",
            'CHANGE MASTER TO MASTER_USE_GTID=slave_pos;',
            "change replication source to SOURCE_LOG_FILE='b.000001',",
            'SOURCE_LOG_POS=4;',
            'CHANGE MASTERS TO x;',
            '-- CHANGE MASTER TO MASTER_LOG_FILE=\'mb.000002\', MASTER_LOG_POS=1037;',
            'CREATE DEFINER=`root`@`%` PROCEDURE `p`() SELECT 1;',
            "/* SET @@GLOBAL.GTID_PURGED='+a:1';*/",
            'INSERT INTO `t` VALUES (2);',
            "SET @@GLOBAL.GTID_PURGED='unterminated",
        ]);
        // A one-line GTID statement inside a multi-line one does not end it (sed deletes it before the range is
        // evaluated): the range ends on "1-2-3';".
        $expected = implode("\n", [
            '/*!40101 SET NAMES utf8mb4 */;',
            'SET @sql_log_bin_backup = 1;',
            'INSERT INTO `t` VALUES (1);',
            'CHANGE MASTERS TO x;',
            '-- CHANGE MASTER TO MASTER_LOG_FILE=\'mb.000002\', MASTER_LOG_POS=1037;',
            'CREATE  PROCEDURE `p`() SELECT 1;',
            "/* SET @@GLOBAL.GTID_PURGED='+a:1';*/",
            'INSERT INTO `t` VALUES (2);',
            '',
        ]);
        self::assertSame($expected, $this->sed($dump . "\n"));
        self::assertSame($expected, DrillDumpFilter::filter($dump . "\n"));

        // A last line without a newline.
        self::assertSame('INSERT INTO `t` VALUES (3);', DrillDumpFilter::filter("SET sql_log_bin = 0;\nINSERT INTO `t` VALUES (3);"));

        // One line on its own (1.42.0 API).
        self::assertSame('', DumpImporter::drillFiltered("SET @@SESSION.SQL_LOG_BIN= 0;\n"));
        self::assertSame('', DumpImporter::drillFiltered("CHANGE REPLICATION SOURCE TO SOURCE_AUTO_POSITION=1;\n"));
        self::assertSame("INSERT INTO `t` VALUES (1);\n", DumpImporter::drillFiltered("INSERT INTO `t` VALUES (1);\n"));
    }

    public function testRoutineBodiesAreKept(): void
    {
        // ZJJ-5: inside DELIMITER blocks nothing is dropped (DEFINER clauses are still removed); the block ends on
        // `DELIMITER ;` only, checked from the line after `DELIMITER ;;`.
        $dump = implode("\n", [
            'SET sql_log_bin = 0;',
            'DELIMITER ;;',
            'CREATE DEFINER=`root`@`%` PROCEDURE `p`()',
            'BEGIN',
            '  SET @MYSQLDUMP_TEMP_LOG_BIN = 1;',
            '  SET sql_log_bin = 0;',
            "  SET @@GLOBAL.GTID_PURGED = 'a:1,",
            "b:2';",
            '  DELIMITER ;; ',
            'END ;;',
            'DELIMITER ;  ',
            'SET sql_log_bin = 0;',
            'DELIMITER $$',
            'CHANGE MASTER TO x;',
            'DELIMITER ; x',
            'SET sql_log_bin = 0;',
            '  delimiter ;',
            "SET @@GLOBAL.GTID_PURGED = 'a:1,",
            'DELIMITER ;;',
            "b:2';",
            'SET sql_log_bin = 0;',
            'DELIMITER ;',
            'SET sql_log_bin = 0;',
            'DELIMITER //',
        ]);
        $expected = implode("\n", [
            'DELIMITER ;;',
            'CREATE  PROCEDURE `p`()',
            'BEGIN',
            '  SET @MYSQLDUMP_TEMP_LOG_BIN = 1;',
            '  SET sql_log_bin = 0;',
            "  SET @@GLOBAL.GTID_PURGED = 'a:1,",
            "b:2';",
            '  DELIMITER ;; ',
            'END ;;',
            'DELIMITER ;  ',
            'DELIMITER $$',
            'CHANGE MASTER TO x;',
            'DELIMITER ; x',
            'SET sql_log_bin = 0;',
            '  delimiter ;',
            // The GTID statement started before the block is still dropped after it (sed: the range is not evaluated
            // inside the block).
            'DELIMITER ;;',
            "b:2';",
            'SET sql_log_bin = 0;',
            'DELIMITER ;',
            'DELIMITER //',
            '',
        ]);
        self::assertSame($expected, $this->sed($dump . "\n"));
        self::assertSame($expected, DrillDumpFilter::filter($dump . "\n"));

        // `DELIMITER ;` followed by a long blank tail (read in pieces) still ends the block; a non-blank tail does not.
        foreach ([str_repeat(' ', 70000) => "SET b = 1;\n", str_repeat(' ', 70000) . 'x' => "SET sql_log_bin = 0;\nSET b = 1;\n"] as $tail => $after) {
            $long = "DELIMITER ;;\nDELIMITER ;" . $tail . "\nSET sql_log_bin = 0;\nSET b = 1;\n";
            self::assertSame("DELIMITER ;;\nDELIMITER ;" . $tail . "\n" . $after, $this->sed($long));
            file_put_contents($this->root . '/long.sql', $long);
            $state = DrillDumpFilter::start();
            $out   = '';
            $line  = true;
            $h     = fopen($this->root . '/long.sql', 'r');
            self::assertNotFalse($h);
            while (($piece = fgets($h, 65536)) !== false) {
                $start = DrillDumpFilter::feed($state, $piece, $line);
                $out .= $start ?? ($state['dropped'] ? '' : $piece);
                $line = str_ends_with($piece, "\n");
            }
            fclose($h);
            self::assertSame("DELIMITER ;;\nDELIMITER ;" . $tail . "\n" . $after, $out);
        }
    }

    public function testTheScanSeesTheLinesTheClientReceives(): void
    {
        // A line swallowed by a GTID statement never reaches the client: the scan does not refuse it either.
        $swallowed = "SET @@GLOBAL.GTID_PURGED='a:1,\nUSE `live`;\nINSERT INTO `t` VALUES (1);\n";
        file_put_contents($this->root . '/swallowed.sql', $swallowed);
        DumpImporter::assertSingleDatabaseDump($this->root . '/swallowed.sql', 'drill_1');
        self::assertSame("INSERT INTO `t` VALUES (1);\n", $this->sed($swallowed));

        // The statement ends on a long line (read by fgets() in pieces; the last piece holds only blanks): the next
        // line is scanned again.
        $long = "SET @@GLOBAL.GTID_PURGED='a:1,\n" . str_repeat('b', 65533) . "';   \nUSE `live`;\n";
        file_put_contents($this->root . '/long.sql', $long);
        self::assertSame("USE `live`;\n", $this->sed($long));
        self::assertSame("USE `live`;\n", DrillDumpFilter::filter($long));
        try {
            DumpImporter::assertSingleDatabaseDump($this->root . '/long.sql', 'drill_1');
            self::fail('Expected a refusal');
        } catch (DumpFailedException $e) {
            self::assertStringContainsString('selects or creates a database (line 3)', $e->getMessage());
        }

        // A restore scan never filters: SQL_LOG_BIN lines are scanned like every other line.
        file_put_contents($this->root . '/plain.sql', "SET @@SESSION.SQL_LOG_BIN= 0;\nINSERT INTO `live`.`t` VALUES (1);\n");
        $this->expectException(DumpFailedException::class);
        $this->expectExceptionMessage('writes to a table of another database (line 2)');
        DumpImporter::assertSingleDatabaseDump($this->root . '/plain.sql', 'drill_1');
    }

    public function testDrillSessionsSkipTheBinaryLogOnDemand(): void
    {
        $client = EngineFixtures::client($this->root, 'mysql', 'case "$*" in *version_comment*) echo "9.7.4 MySQL Community Server - GPL 0"; exit 0;; esac; printf "%s\n" "$@" >> "' . $this->root . '/argv"; cat > /dev/null');
        file_put_contents($this->root . '/dump.sql', "INSERT INTO `t` VALUES (1);\n");

        foreach ([false, true] as $skip) {
            (new Filesystem())->remove($this->root . '/argv');
            $importer = new DumpImporter('mysql://drill:pw@db/home', $client, drillSkipBinlog: $skip);
            self::assertSame($skip, $importer->skipsBinlog());
            $importer->createSchema('drill_1');
            $importer->importInto($this->root . '/dump.sql', 'drill_1');
            $importer->dropSchema('drill_1');
            $argv = explode("\n", (string) file_get_contents($this->root . '/argv'));
            self::assertCount($skip ? 2 : 0, array_keys($argv, self::INIT, true), 'create and drop');
            self::assertContains('--init-command=SET NAMES utf8mb4, ' . ($skip ? 'SESSION sql_log_bin = 0, ' : '') . DumpImporter::DRILL_INIT_SQL_MODE, $argv, 'import');

            // A restore (no drill schema) is never kept out of the binary log.
            (new Filesystem())->remove($this->root . '/argv');
            $importer->import($this->root . '/dump.sql');
            self::assertStringNotContainsString('--init-command', (string) file_get_contents($this->root . '/argv'));
        }
    }

    public function testMariaDbServersAreRefused(): void
    {
        // ZJJ-1: SET SESSION sql_log_bin needs BINLOG ADMIN on MariaDB, which is far too wide for a drill account.
        $client = EngineFixtures::client($this->root, 'mariadb', 'case "$*" in *version_comment*) echo "11.8.10-MariaDB-log mariadb.org binary distribution 1"; exit 0;; esac; echo ran >> "' . $this->root . '/ran"; cat > /dev/null');
        file_put_contents($this->root . '/dump.sql', "INSERT INTO `t` VALUES (1);\n");
        $importer = new DumpImporter('mysql://drill:pw@db/home', $client, drillSkipBinlog: true);
        foreach ([static fn () => $importer->createSchema('drill_1'), fn () => $importer->importInto($this->root . '/dump.sql', 'drill_1')] as $call) {
            try {
                $call();
                self::fail('Expected a refusal');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('refused on MariaDB servers', $e->getMessage());
                self::assertStringContainsString('docs/SECURITY.md', $e->getMessage());
            }
        }
        self::assertFileDoesNotExist($this->root . '/ran');
        // Dropping the schema stays possible (cleanup), and without the option nothing is asked.
        $importer->dropSchema('drill_1');
        (new DumpImporter('mysql://drill:pw@db/home', $client))->createSchema('drill_1');

        // ZJJ-14: a MariaDB whose version string was changed is still told by its comment or its Aria engine.
        foreach (['8.4.13 MariaDB Server 0', '8.4.13 Source distribution 1'] as $i => $probe) {
            $spoofed = EngineFixtures::client($this->root, 'spoofed-' . $i, 'echo "' . $probe . '"');
            try {
                (new DumpImporter('mysql://drill:pw@db/home', $spoofed, drillSkipBinlog: true))->createSchema('drill_1');
                self::fail('Expected a refusal for ' . $probe);
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('refused on MariaDB servers', $e->getMessage());
            }
        }

        // The probe itself fails, times out or answers something else.
        foreach (['echo "ERROR 2002 (HY000): no server" >&2; exit 1' => 'ERROR 2002', 'sleep 5' => 'timed out', 'echo garbage' => 'could not be identified'] as $body => $message) {
            $broken = EngineFixtures::client($this->root, 'broken-' . md5($body), $body);
            try {
                (new DumpImporter('mysql://drill:pw@db/home', $broken, timeoutSeconds: 1, drillSkipBinlog: true))->createSchema('drill_1');
                self::fail('Expected DumpFailedException');
            } catch (DumpFailedException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
        try {
            (new DumpImporter('sqlite:///x', $client, drillSkipBinlog: true))->createSchema('drill_1');
            self::fail('Expected DumpFailedException');
        } catch (DumpFailedException $e) {
            self::assertStringStartsWith('SQL import: ', $e->getMessage());
        }
    }

    public function testAccessDeniedNamesTheGrant(): void
    {
        // ZJJ-7: ERROR 1227 of a drill session with skip_binlog points at SESSION_VARIABLES_ADMIN.
        $client = EngineFixtures::client($this->root, 'denied', 'case "$*" in *version_comment*) echo "9.7.4 MySQL Community Server - GPL 0"; exit 0;; esac; cat > /dev/null; echo "ERROR 1227 (42000) at line 1: Access denied; you need (at least one of) the SUPER, SYSTEM_VARIABLES_ADMIN or SESSION_VARIABLES_ADMIN privilege(s) for this operation" >&2; exit 1');
        file_put_contents($this->root . '/dump.sql', "INSERT INTO `t` VALUES (1);\n");
        foreach ([true, false] as $skip) {
            $importer = new DumpImporter('mysql://drill:pw@db/home', $client, drillSkipBinlog: $skip);
            foreach ([static fn () => $importer->createSchema('drill_1'), fn () => $importer->importInto($this->root . '/dump.sql', 'drill_1'), fn () => $importer->import($this->root . '/dump.sql')] as $i => $call) {
                try {
                    $call();
                    self::fail('Expected DumpFailedException');
                } catch (DumpFailedException $e) {
                    self::assertStringContainsString('ERROR 1227', $e->getMessage());
                    self::assertSame($skip && $i < 2, str_contains($e->getMessage(), 'needs SESSION_VARIABLES_ADMIN'), $e->getMessage());
                }
            }
        }
    }

    public function testOptionIsWiredToBothDrillImporters(): void
    {
        foreach ([[], ['skip_binlog' => true]] as $drill) {
            $container = new ContainerBuilder();
            $container->setParameter('kernel.project_dir', '/tmp/sbb-wiring');
            (new SiteBackupExtension())->load([['security' => ['allow_unauthenticated' => true], 'backup' => ['drill' => $drill]]], $container);
            $skip = $drill !== [];
            self::assertSame($skip, $container->getDefinition(DumpImporter::class)->getArgument('$drillSkipBinlog'));
            self::assertSame($skip, $container->getDefinition('nowo_site_backup.drill.importer')->getArgument(7));
        }

        $live      = new DumpImporter('mysql://app:pw@db/app');
        $dedicated = DrillAccount::importer('mysql://drill:pw@db/home', 'mysql://app:pw@db/app', $live, 'mysql', false, 60, null, true);
        self::assertNotSame($live, $dedicated);
        self::assertTrue((new ReflectionProperty(DumpImporter::class, 'drillSkipBinlog'))->getValue($dedicated));
        self::assertFalse((new ReflectionProperty(DumpImporter::class, 'drillSkipBinlog'))->getValue(DrillAccount::importer('mysql://drill:pw@db/home', 'mysql://app:pw@db/app', $live, 'mysql', false, 60)));
    }

    private function sed(string $input): string
    {
        file_put_contents($this->root . '/sed-in', $input);
        $sed = new Process(['sed', '-E', DumpImporter::DRILL_FILTER, $this->root . '/sed-in'], null, ['LC_ALL' => 'C']);
        $sed->mustRun();

        return $sed->getOutput();
    }
}
