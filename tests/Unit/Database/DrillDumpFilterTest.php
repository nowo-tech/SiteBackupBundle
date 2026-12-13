<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Unit\Database;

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
use function file_get_contents;
use function file_put_contents;
use function implode;
use function in_array;
use function str_repeat;
use function str_replace;

/**
 * 1.42.1 (Beacon/DEVOPS): drill imports keep the dump's `SQL_LOG_BIN` lines on demand (`backup.drill.skip_binlog`) and
 * always drop `SET @@GLOBAL.GTID_PURGED` / `SET GLOBAL gtid_slave_pos`. The sed script and its PHP twin (the EO-M3 /
 * EO-R1 scan) must agree byte for byte, in both modes, on real mysqldump 9.7 / 8.4 and mariadb-dump 11.8 output.
 */
final class DrillDumpFilterTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/../../Fixtures/drill-dumps/';

    private const INIT = '--init-command=SET SESSION sql_log_bin = 0';

    private string $root;

    protected function setUp(): void
    {
        $this->root = EngineFixtures::tempDir('sbb-1421-');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    /**
     * @return iterable<string, array{string, list<int>, list<int>, array<int, string>}>
     */
    public static function realDumps(): iterable
    {
        // [file, GTID lines (always dropped), SQL_LOG_BIN lines (dropped unless kept), line => DEFINER clause removed]
        $mysql = [80 => 'DEFINER=`root`@`%`', 60 => 'DEFINER=`root`@`%`'];
        yield 'mysqldump 9.7.4, --set-gtid-purged=AUTO, three GTID sets' => ['mysqldump-9.7.4-gtid-auto.sql', [24, 25, 26], [18, 88], $mysql];
        yield 'mysqldump 8.4.13, --set-gtid-purged=ON' => ['mysqldump-8.4.13-gtid-on.sql', [24, 25, 26], [18, 88], $mysql];
        yield 'mysqldump 8.4.13, --set-gtid-purged=COMMENTED (a comment: kept)' => ['mysqldump-8.4.13-gtid-commented.sql', [], [18, 88], $mysql];
        yield 'mariadb-dump 11.8.10, --gtid --master-data=1' => ['mariadb-dump-11.8.10-gtid-master-data-1.sql', [83], [], [67 => 'DEFINER=`root`@`localhost`']];
    }

    /**
     * @param list<int> $gtid
     * @param list<int> $sqlLogBin
     * @param array<int, string> $definers
     */
    #[DataProvider('realDumps')]
    public function testRealDumpsInBothModes(string $file, array $gtid, array $sqlLogBin, array $definers): void
    {
        $dump  = (string) file_get_contents(self::FIXTURES . $file);
        $lines = explode("\n", $dump);
        foreach ($definers as $number => $clause) {
            self::assertStringContainsString($clause, $lines[$number - 1]);
            $lines[$number - 1] = str_replace($clause, '', $lines[$number - 1]);
        }
        // explode() numbers from 0, dump lines from 1.
        $drop = static fn (array $numbers): array => array_flip(array_map(static fn (int $n): int => $n - 1, $numbers));

        foreach ([false, true] as $keep) {
            $expected = implode("\n", array_diff_key($lines, $drop($keep ? $gtid : [...$gtid, ...$sqlLogBin])));
            self::assertSame($expected, $this->sed($dump, $keep), $file . ($keep ? ' (kept)' : ''));
            self::assertSame($expected, DrillDumpFilter::filter($dump, $keep), $file . ($keep ? ' (kept)' : ''));
            self::assertDoesNotMatchRegularExpression('/^\s*SET\s+(@@GLOBAL\.|GLOBAL\s)/mi', $expected, 'no global GTID statement reaches the client');

            // The drill import streams exactly these bytes; the EO-M3 / EO-R1 scan accepts them.
            $client = EngineFixtures::client($this->root, 'mysql-' . ($keep ? 'keep' : 'drop'), 'printf "%s\n" "$@" > "' . $this->root . '/argv"; cat > "' . $this->root . '/stdin"');
            $path   = $this->root . '/' . $file;
            file_put_contents($path, $dump);
            (new DumpImporter('mysql://drill:pw@db/home', $client, drillSkipBinlog: $keep))->importInto($path, 'drill_1');
            self::assertSame($expected, (string) file_get_contents($this->root . '/stdin'));
            self::assertSame($keep, in_array(self::INIT, explode("\n", (string) file_get_contents($this->root . '/argv')), true));
        }
    }

    public function testEdgeCasesAgreeWithSedInBothModes(): void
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
            'CREATE DEFINER=`root`@`%` PROCEDURE `p`() SELECT 1;',
            "/* SET @@GLOBAL.GTID_PURGED='+a:1';*/",
            'INSERT INTO `t` VALUES (2);',
            "SET @@GLOBAL.GTID_PURGED='unterminated",
        ]);
        $both = [
            '/*!40101 SET NAMES utf8mb4 */;',
            'SET @MYSQLDUMP_TEMP_LOG_BIN = @@SESSION.SQL_LOG_BIN;',
        ];
        $logBin = ['set sql_log_bin = 0;', '  Set @@local.Sql_Log_Bin:=0;', 'SET SESSION sql_log_bin=1;', "SET @@SESSION.SQL_LOG_BIN= 0;\r"];
        // A one-line GTID statement inside a multi-line one does not end it (sed deletes it before the range is
        // evaluated): the range ends on "1-2-3';".
        $tail = [
            'SET @sql_log_bin_backup = 1;',
            'INSERT INTO `t` VALUES (1);',
            'CREATE  PROCEDURE `p`() SELECT 1;',
            "/* SET @@GLOBAL.GTID_PURGED='+a:1';*/",
            'INSERT INTO `t` VALUES (2);',
            '',
        ];

        foreach ([false => [...$both, ...$tail], true => [...$both, ...$logBin, ...$tail]] as $keep => $expected) {
            $out = implode("\n", $expected);
            self::assertSame($out, $this->sed($dump . "\n", (bool) $keep));
            self::assertSame($out, DrillDumpFilter::filter($dump . "\n", (bool) $keep));
        }

        // A last line without a newline.
        self::assertSame('INSERT INTO `t` VALUES (3);', DrillDumpFilter::filter("SET sql_log_bin = 0;\nINSERT INTO `t` VALUES (3);"));

        // One line on its own (1.42.0 API).
        self::assertSame('', DumpImporter::drillFiltered("SET @@SESSION.SQL_LOG_BIN= 0;\n"));
        self::assertSame("SET @@SESSION.SQL_LOG_BIN= 0;\n", DumpImporter::drillFiltered("SET @@SESSION.SQL_LOG_BIN= 0;\n", true));
        self::assertSame('', DumpImporter::drillFiltered("SET @@GLOBAL.GTID_PURGED='a:1';\n", true));
        self::assertSame(DrillDumpFilter::SED_SCRIPT_KEEP_SQL_LOG_BIN, DrillDumpFilter::sedScript(true));
    }

    public function testTheScanSeesTheLinesTheClientReceives(): void
    {
        // A line swallowed by a GTID statement never reaches the client: the scan does not refuse it either.
        $swallowed = "SET @@GLOBAL.GTID_PURGED='a:1,\nUSE `live`;\nINSERT INTO `t` VALUES (1);\n";
        file_put_contents($this->root . '/swallowed.sql', $swallowed);
        DumpImporter::assertSingleDatabaseDump($this->root . '/swallowed.sql', 'drill_1');
        self::assertSame("INSERT INTO `t` VALUES (1);\n", $this->sed($swallowed, false));

        // The statement ends on a long line (read by fgets() in pieces; the last piece holds only blanks): the next
        // line is scanned again.
        $long = "SET @@GLOBAL.GTID_PURGED='a:1,\n" . str_repeat('b', 65533) . "';   \nUSE `live`;\n";
        file_put_contents($this->root . '/long.sql', $long);
        self::assertSame("USE `live`;\n", $this->sed($long, true));
        self::assertSame("USE `live`;\n", DrillDumpFilter::filter($long, true));
        foreach ([false, true] as $keep) {
            try {
                DumpImporter::assertSingleDatabaseDump($this->root . '/long.sql', 'drill_1', $keep);
                self::fail('Expected a refusal');
            } catch (DumpFailedException $e) {
                self::assertStringContainsString('selects or creates a database (line 3)', $e->getMessage());
            }
        }

        // Kept SQL_LOG_BIN lines are scanned like every other line (a restore scan never filters).
        file_put_contents($this->root . '/plain.sql', "SET @@SESSION.SQL_LOG_BIN= 0;\nINSERT INTO `live`.`t` VALUES (1);\n");
        $this->expectException(DumpFailedException::class);
        $this->expectExceptionMessage('writes to a table of another database (line 2)');
        DumpImporter::assertSingleDatabaseDump($this->root . '/plain.sql', 'drill_1', true);
    }

    public function testDrillSessionsSkipTheBinaryLogOnDemand(): void
    {
        $client = EngineFixtures::client($this->root, 'mysql', 'printf "%s\n" "$@" >> "' . $this->root . '/argv"; cat > /dev/null');
        file_put_contents($this->root . '/dump.sql', "INSERT INTO `t` VALUES (1);\n");

        foreach ([false, true] as $skip) {
            (new Filesystem())->remove($this->root . '/argv');
            $importer = new DumpImporter('mysql://drill:pw@db/home', $client, drillSkipBinlog: $skip);
            $importer->createSchema('drill_1');
            $importer->importInto($this->root . '/dump.sql', 'drill_1');
            $importer->dropSchema('drill_1');
            $argv = explode("\n", (string) file_get_contents($this->root . '/argv'));
            self::assertCount($skip ? 3 : 0, array_keys($argv, self::INIT, true), 'create, import and drop');

            // A restore (no drill schema) is never kept out of the binary log.
            (new Filesystem())->remove($this->root . '/argv');
            $importer->import($this->root . '/dump.sql');
            self::assertNotContains(self::INIT, explode("\n", (string) file_get_contents($this->root . '/argv')));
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

    private function sed(string $input, bool $keep): string
    {
        file_put_contents($this->root . '/sed-in', $input);
        $sed = new Process(['sed', '-E', DrillDumpFilter::sedScript($keep), $this->root . '/sed-in'], null, ['LC_ALL' => 'C']);
        $sed->mustRun();

        return $sed->getOutput();
    }
}
