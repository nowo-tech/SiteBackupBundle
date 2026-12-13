<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Unit\Database;

use Nowo\SiteBackupBundle\Database\DrillStatementScanner;
use Nowo\SiteBackupBundle\Database\DumpImporter;
use Nowo\SiteBackupBundle\Exception\DumpFailedException;
use Nowo\SiteBackupBundle\Tests\Unit\Engine\EngineFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

use function file_put_contents;
use function ini_get;
use function ini_set;
use function str_repeat;
use function substr;

/**
 * 1.43 (audit ZJJ-2, ZJJ-3, ZJJ-5): drill imports are refused, before anything is imported, when the statements the
 * client receives hold binary log, GTID, replication or dynamic SQL statements (the auditor's proofs of concept),
 * routine bodies and versioned comments included; row data never causes a refusal.
 */
final class DrillStatementScannerTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = EngineFixtures::tempDir('sbb-143-scan-');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function refused(): iterable
    {
        // [dump, statement named in the refusal, line]
        yield 'PoC: errant GTID then a table' => ["SET GTID_NEXT='3E11FA47-71CA-11E1-9E33-C80AA9429562:23';\nCREATE TABLE `t` (`id` int);\n", 'GTID_NEXT', 1];
        yield 'PoC: dynamic SQL' => ["SET @s = CONCAT('SET GTID', '_NEXT=''3E11FA47-71CA-11E1-9E33-C80AA9429562:23''');\nPREPARE st FROM @s;\nEXECUTE st;\n", 'PREPARE', 2];
        yield 'PoC: purge' => ["PURGE BINARY LOGS BEFORE NOW();\n", 'PURGE', 1];
        yield 'PoC: purge (MariaDB alias)' => ["purge master logs to 'mb.000002';\n", 'PURGE', 1];
        yield 'PoC: SET GLOBAL' => ["SET GLOBAL binlog_expire_logs_seconds = 1;\n", 'GLOBAL', 1];
        yield 'SET @@GLOBAL.' => ["SET @@global.binlog_expire_logs_seconds = 1;\n", 'GLOBAL', 1];
        yield 'SET PERSIST' => ["SET PERSIST max_connections = 1;\n", 'PERSIST', 1];
        yield 'SET PERSIST_ONLY' => ["SET PERSIST_ONLY max_connections = 1;\n", 'PERSIST_ONLY', 1];
        yield 'session binlog_format' => ["SET SESSION binlog_format = 'STATEMENT';\n", 'BINLOG_FORMAT', 1];
        yield 'sql_log_bin inside a statement' => ["SET NAMES utf8mb4, sql_log_bin = 0;\n", 'SQL_LOG_BIN', 1];
        yield 'RESET MASTER' => ["RESET MASTER;\n", 'RESET MASTER', 1];
        yield 'RESET BINARY LOGS' => ["RESET BINARY LOGS AND GTIDS;\n", 'RESET BINARY', 1];
        yield 'CHANGE MASTER inside a line' => ["SELECT 1; CHANGE MASTER TO MASTER_HOST='evil';\n", 'CHANGE MASTER', 1];
        yield 'CHANGE REPLICATION FILTER' => ["CHANGE REPLICATION FILTER REPLICATE_DO_DB = (x);\n", 'CHANGE REPLICATION', 1];
        yield 'START REPLICA' => ["START REPLICA;\n", 'START REPLICA', 1];
        yield 'STOP SLAVE' => ["stop  slave;\n", 'STOP SLAVE', 1];
        yield 'DEALLOCATE PREPARE' => ["DEALLOCATE PREPARE st;\n", 'DEALLOCATE', 1];
        yield 'BINLOG event' => ["BINLOG 'AAAA';\n", 'BINLOG', 1];
        yield 'versioned comment' => ["/*!50700 SET GTID_NEXT='a:1' */;\n", 'GTID_NEXT', 1];
        yield 'versioned comment without a version' => ["/*! PURGE BINARY LOGS BEFORE NOW() */;\n", 'PURGE', 1];
        yield 'MariaDB versioned comment' => ["/*M!100000 SET GLOBAL binlog_format = 'ROW' */;\n", 'GLOBAL', 1];
        yield 'versioned comment across lines' => ["/*!80000 SET\n GLOBAL x = 1 */;\n", 'GLOBAL', 2];
        yield 'comment between words' => ["SET/**/GLOBAL x = 1;\n", 'GLOBAL', 1];
        yield 'line comment between words' => ["RESET -- x\nMASTER;\n", 'RESET MASTER', 2];
        yield 'backticked variable' => ["SET SESSION `gtid_next` = 'a:1';\n", 'GTID_NEXT', 1];
        yield 'after a row on the same line' => ["INSERT INTO `t` VALUES ('x'); SET GTID_NEXT='a:1';\n", 'GTID_NEXT', 1];
        yield 'after a multi-line literal' => ["INSERT INTO `t` VALUES ('a\nb'); PURGE BINARY LOGS BEFORE NOW();\n", 'PURGE', 2];
        yield 'escaped quote does not end the literal' => ["INSERT INTO `t` VALUES ('it\\'s'), ('x'); EXECUTE st;\n", 'EXECUTE', 1];
        yield 'routine body (ZJJ-5)' => ["DELIMITER ;;\nCREATE PROCEDURE `p`() BEGIN\n  SET @@SESSION.SQL_LOG_BIN = 0;\nEND ;;\nDELIMITER ;\n", 'SQL_LOG_BIN', 3];
        yield 'routine body, dynamic SQL' => ["DELIMITER ;;\nCREATE PROCEDURE `p`() BEGIN PREPARE s FROM @q; EXECUTE s; END ;;\nDELIMITER ;\n", 'PREPARE', 2];
        yield 'routine body, CHANGE MASTER' => ["DELIMITER ;;\nCHANGE MASTER TO MASTER_HOST='evil';;\nDELIMITER ;\n", 'CHANGE MASTER', 2];
        yield 'sql_mode NO_BACKSLASH_ESCAPES' => ["SET sql_mode = 'NO_BACKSLASH_ESCAPES';\n", 'a SQL_MODE change', 1];
        yield 'sql_mode ANSI_QUOTES' => ["/*!40101 SET SQL_MODE='ANSI_QUOTES' */;\n", 'a SQL_MODE change', 1];
        yield 'sql_mode from an expression' => ["SET sql_mode = CONCAT('NO_BACKSLASH', '_ESCAPES');\n", 'a SQL_MODE change', 1];
        yield 'sql_mode from a literal then more' => ["SET sql_mode = 'STRICT_ALL_TABLES' 'x';\n", 'a SQL_MODE change', 1];
        yield 'saved sql_mode overwritten' => ["SET @saved_sql_mode = 'NO_BACKSLASH_ESCAPES';\n", 'a SQL_MODE change', 1];
        yield 'saved sql_mode selected into' => ["SELECT 'NO_BACKSLASH_ESCAPES' INTO @old_sql_mode;\n", 'a SQL_MODE change', 1];
        yield 'SET STATEMENT sql_mode' => ["SET STATEMENT sql_mode = 'NO_BACKSLASH_ESCAPES' FOR SELECT 1;\n", 'a SQL_MODE change', 1];
        yield 'client delimiter command' => ["\\d '\nSELECT 1'\n", 'the client command \\d', 1];
        yield 'client command inside a line' => ["SELECT 1 \\. /etc/passwd\n", 'the client command \\.', 1];
        yield 'quote as delimiter' => ["DELIMITER '\n", 'a DELIMITER other than', 1];
        yield 'empty delimiter' => ["DELIMITER\n", 'a DELIMITER other than', 1];
    }

    #[DataProvider('refused')]
    public function testRefusedBeforeAnythingIsImported(string $dump, string $statement, int $line): void
    {
        file_put_contents($this->root . '/dump.sql', $dump);
        $client = EngineFixtures::client($this->root, 'mysql', 'cat > "' . $this->root . '/stdin"');
        try {
            (new DumpImporter('mysql://drill:pw@db/home', $client))->importInto($this->root . '/dump.sql', 'drill_1');
            self::fail('Expected a refusal');
        } catch (DumpFailedException $e) {
            self::assertStringContainsString('The dump holds ' . $statement, $e->getMessage());
            self::assertStringContainsString('(line ' . $line . ')', $e->getMessage());
            self::assertStringContainsString('docs/SECURITY.md', $e->getMessage());
        }
        self::assertFileDoesNotExist($this->root . '/stdin');

        // A restore (no drill schema) is not scanned for statements: the restore account is the live one.
        DumpImporter::assertSingleDatabaseDump($this->root . '/dump.sql');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function accepted(): iterable
    {
        yield 'words in row data' => ["INSERT INTO `t` VALUES (1,'SET GLOBAL x; PURGE BINARY LOGS; EXECUTE; gtid_next'),(2,\"RESET MASTER\");\n"];
        yield 'escaped quotes in row data' => ["INSERT INTO `t` VALUES ('it\\'s \\\\'),('a''b PREPARE'),('\\\\');\n"];
        yield 'multi-line row data (mariadb-dump 11)' => ["INSERT INTO `t` VALUES\n(1,'line\nPURGE BINARY LOGS BEFORE NOW();\nend'),\n(2,'x');\n"];
        yield 'words in comments' => ["-- SET GLOBAL gtid_purged\n# RESET MASTER\n/* EXECUTE st */\n-- CHANGE MASTER TO MASTER_LOG_FILE='mb.000002';\nSELECT 1;\n"];
        yield 'words in identifiers' => ["CREATE TABLE `global` (`execute` int, `purge` int, `binlog` int, `persist` int);\n"];
        yield 'similar words' => ["CREATE TABLE `t` (`id` int) STATS_PERSISTENT=0;\nSET @MYSQLDUMP_TEMP_LOG_BIN_X = 1;\nSELECT executed, globally FROM t;\n"];
        yield 'dump sql_mode forms' => ["/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;\n/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;\n/*!50003 SET sql_mode              = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES' */ ;\n/*!50003 SET sql_mode              = @saved_sql_mode */ ;\n/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;\nCREATE TABLE `t` (`sql_mode` varchar(8));\n"];
        yield 'safe delimiters' => ["DELIMITER ;;\nSELECT 1;;\nDELIMITER //\nSELECT 1//\nDELIMITER \$\$\nSELECT 1\$\$\nDELIMITER ;\n"];
        yield 'MariaDB sandbox line' => ["/*M!999999\\- enable the sandbox mode */ \nSELECT 1;\n"];
        yield 'dash and slash in code' => ["SELECT 1-1, 4/2, 3--1;\n"];
        yield 'no newline at the end' => ['SELECT 1'];
    }

    #[DataProvider('accepted')]
    public function testAccepted(string $dump): void
    {
        file_put_contents($this->root . '/dump.sql', $dump);
        DumpImporter::assertSingleDatabaseDump($this->root . '/dump.sql', 'drill_1');
        $this->addToAssertionCount(1);
    }

    public function testLongLinesAreReadInPieces(): void
    {
        // A literal longer than a piece, holding the words, then a statement after it.
        $literal = "INSERT INTO `t` VALUES ('" . str_repeat('PURGE BINARY LOGS ', 8000) . "\\'');\n";
        file_put_contents($this->root . '/ok.sql', $literal);
        DumpImporter::assertSingleDatabaseDump($this->root . '/ok.sql', 'drill_1');

        file_put_contents($this->root . '/after.sql', substr($literal, 0, -1) . " SET GLOBAL x = 1;\n");
        $this->assertRefused('after.sql', 'GLOBAL (line 1)');

        // Words and constructs cut between two pieces (65535 bytes each).
        foreach (['SET GLOBAL x = 1;', "SET GTID_NEXT='a';", "'' x' PURGE BINARY LOGS", "\\' x'; RESET MASTER", "-- x\nPURGE", '/* x */ PURGE', '/*!80000 PURGE */'] as $i => $tail) {
            foreach ([65530, 65531, 65532, 65533, 65534, 65535] as $cut) {
                $pad  = $cut - 3;
                $dump = 'SELECT' . str_repeat(' ', $pad) . $tail . "\n";
                if ($tail[0] === "'" || $tail[0] === '\\') {
                    $dump = "SELECT '" . str_repeat('x', $pad - 2) . $tail . "\n";
                }
                file_put_contents($this->root . '/cut.sql', $dump);
                $this->assertRefused('cut.sql', '', 'tail ' . $i . ' cut ' . $cut);
            }
        }

        // An unterminated literal or comment spanning many pieces is carried, not lost.
        file_put_contents($this->root . '/span.sql', "SELECT '" . str_repeat('a', 200000) . "'; PURGE BINARY LOGS;\n/* " . str_repeat('b', 200000) . " */ RESET MASTER;\n");
        $this->assertRefused('span.sql', 'PURGE (line 1)');
        file_put_contents($this->root . '/span2.sql', 'SELECT 1; -- ' . str_repeat('c', 200000) . "\nRESET\n" . str_repeat('#', 70000) . "\nMASTER;\n");
        $this->assertRefused('span2.sql', 'RESET MASTER (line 4)');
        file_put_contents($this->root . '/span3.sql', 'SELECT `' . str_repeat('d', 200000) . "` FROM t; SET `gtid_next` = 'a';\n");
        $this->assertRefused('span3.sql', 'GTID_NEXT (line 1)');
        file_put_contents($this->root . '/span4.sql', 'SELECT "' . str_repeat('e', 200000) . "\"; PURGE BINARY LOGS;\n");
        $this->assertRefused('span4.sql', 'PURGE (line 1)');

        // A run of more than 1 MiB of quotes, backslashes or dashes is refused; so is a line starting with 64 KiB of blanks.
        file_put_contents($this->root . '/quotes.sql', 'SELECT ' . str_repeat('-', 2 << 20) . "\n");
        $this->assertRefused('quotes.sql', 'more than 1 MiB');
        file_put_contents($this->root . '/blank.sql', str_repeat(' ', 70000) . "PURGE BINARY LOGS;\n");
        try {
            DumpImporter::assertSingleDatabaseDump($this->root . '/blank.sql', 'drill_1');
            self::fail('Expected a refusal');
        } catch (DumpFailedException $e) {
            self::assertStringContainsString('more than 64 KiB of blanks (line 1)', $e->getMessage());
        }
    }

    public function testScannerApi(): void
    {
        self::assertNull(DrillStatementScanner::lineStart("DELIMITER ;;\n"));
        self::assertNull(DrillStatementScanner::lineStart("SELECT 1;\n"));
        self::assertSame('the client command \\d', DrillStatementScanner::lineStart(" \\d ;\n"));

        // A piece ending inside a construct carries it; finish() reads what is left.
        $state = DrillStatementScanner::start();
        self::assertNull(DrillStatementScanner::scan($state, 'SELECT 1; RESET MAST', false));
        self::assertSame('RESET MASTER', DrillStatementScanner::scan($state, "ER;\n", true));

        $state = DrillStatementScanner::start();
        self::assertNull(DrillStatementScanner::scan($state, "SELECT 'x\\", false));
        self::assertSame("'x\\", substr($state['carry'], -3));
        self::assertSame('PURGE', DrillStatementScanner::scan($state, "''; PURGE", false));

        $state = DrillStatementScanner::start();
        self::assertNull(DrillStatementScanner::scan($state, 'SELECT 1 -', false));
        self::assertSame('-', $state['carry']);
        self::assertNull(DrillStatementScanner::finish($state));

        // sql_mode cut between two runs of code is refused.
        $state = DrillStatementScanner::start();
        self::assertNull(DrillStatementScanner::scan($state, 'SET sql_mo', false));
        self::assertSame('a SQL_MODE change', DrillStatementScanner::scan($state, "de = 'STRICT_ALL_TABLES';\n", true));
    }

    public function testPcreLimitsRefuse(): void
    {
        $jit       = (string) ini_get('pcre.jit');
        $backtrack = (string) ini_get('pcre.backtrack_limit');
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '10');
        try {
            $state = DrillStatementScanner::start();
            self::assertSame('a line the scan cannot read', DrillStatementScanner::scan($state, str_repeat("SELECT 'a', 'b';", 100) . "\n", true));
        } finally {
            ini_set('pcre.jit', $jit);
            ini_set('pcre.backtrack_limit', $backtrack);
        }
    }

    private function assertRefused(string $file, string $message, string $context = ''): void
    {
        try {
            DumpImporter::assertSingleDatabaseDump($this->root . '/' . $file, 'drill_1');
            self::fail('Expected a refusal ' . $context);
        } catch (DumpFailedException $e) {
            self::assertStringContainsString('The dump holds', $e->getMessage(), $context);
            self::assertStringContainsString($message, $e->getMessage(), $context);
        }
    }
}
