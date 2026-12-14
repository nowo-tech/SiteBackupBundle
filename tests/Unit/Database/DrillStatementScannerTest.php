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
use function implode;
use function ini_get;
use function ini_set;
use function str_repeat;
use function strlen;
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
        // ZJJ-11: modes outside the allow-list, combination modes that imply ANSI_QUOTES included (re-audit PoC p04).
        yield 'PoC p04: ANSI hides a statement in a double-quoted name' => [self::P04, 'a SQL_MODE change', 1];
        yield 'PoC p06: TRADITIONAL,ANSI' => ["SET sql_mode='TRADITIONAL,ANSI';\nSELECT 1;\n", 'a SQL_MODE change', 1];
        yield 'MariaDB ORACLE' => ["SET sql_mode = 'ORACLE';\n", 'a SQL_MODE change', 1];
        yield 'MSSQL' => ["SET SESSION sql_mode = 'MSSQL';\n", 'a SQL_MODE change', 1];
        yield 'DB2' => ["SET @@sql_mode = 'DB2';\n", 'a SQL_MODE change', 1];
        yield 'POSTGRESQL' => ["SET @@SESSION.sql_mode = 'STRICT_ALL_TABLES,POSTGRESQL';\n", 'a SQL_MODE change', 1];
        yield 'MAXDB, double-quoted' => ["SET sql_mode = \"MAXDB\";\n", 'a SQL_MODE change', 1];
        yield 'unknown mode' => ["SET sql_mode = 'NO_SUCH_MODE';\n", 'a SQL_MODE change', 1];
        yield 'sql_mode DEFAULT' => ["SET sql_mode = DEFAULT;\n", 'a SQL_MODE change', 1];
        yield 'sql_mode bitmask' => ["SET sql_mode = 4;\n", 'a SQL_MODE change', 1];
        yield 'sql_mode from another variable' => ["SET sql_mode = @x;\n", 'a SQL_MODE change', 1];
        yield 'saved sql_mode from a literal' => ["SET @OLD_SQL_MODE := 'ANSI';\n", 'a SQL_MODE change', 1];
        // ZJJ-12: client character sets other than the ASCII-safe ones (re-audit PoC p05, p07).
        yield 'PoC p05: gbk hides a statement after a backslash' => [self::P05, 'a client character set change', 1];
        yield 'sjis variant' => ["SET NAMES sjis;\nSELECT '\x83\\'; PURGE BINARY LOGS; -- ';\n", 'a client character set change', 1];
        yield 'PoC p07: character_set_client' => ["SET character_set_client=sjis;\nSELECT 1;\n", 'a client character set change', 1];
        yield 'SET NAMES quoted' => ["SET NAMES 'big5' COLLATE 'big5_chinese_ci';\n", 'a client character set change', 1];
        yield 'SET NAMES backticked' => ["SET NAMES `gb18030`;\n", 'a client character set change', 1];
        yield 'SET NAMES DEFAULT' => ["SET NAMES DEFAULT;\n", 'a client character set change', 1];
        yield 'SET NAMES in a versioned comment' => ["/*!40101 SET NAMES cp932 */;\n", 'a client character set change', 1];
        yield 'SET NAMES in a SET list' => ["SET @a = 1, NAMES gbk;\n", 'a client character set change', 1];
        yield 'SET CHARACTER SET' => ["SET CHARACTER SET gbk;\n", 'a client character set change', 1];
        yield 'SET CHARSET' => ["SET CHARSET 'gbk';\n", 'a client character set change', 1];
        yield 'SET @@character_set_client' => ["/*!50003 SET @@session.character_set_client = 'gbk' */;\n", 'a client character set change', 1];
        yield 'character_set_client from another variable' => ["SET character_set_client = @x;\n", 'a client character set change', 1];
        yield 'saved charset from a literal' => ["SET @saved_cs_client = 'gbk';\nSET character_set_client = @saved_cs_client;\n", 'a client character set change', 1];
        yield 'saved charset selected into' => ["SELECT 'gbk' INTO @OLD_CHARACTER_SET_CLIENT;\n", 'a client character set change', 1];
        yield 'SET NAMES and the value on the next line' => ["SET NAMES\n gbk;\n", 'a client character set change', 2];
        yield 'SET NAMES and a literal over several pieces' => ["SET NAMES '" . str_repeat('x', 70000) . "';\n", 'a client character set change', 1];
        yield 'SET STATEMENT sql_mode' => ["SET STATEMENT sql_mode = 'NO_BACKSLASH_ESCAPES' FOR SELECT 1;\n", 'a SQL_MODE change', 1];
        // ZJJ-16.1: quoted (or non-ASCII) user variable names (re-audit PoCs q10-q13, MySQL 9.7.4).
        yield 'PoC q10: backticked saved charset' => ["SET @`saved_cs_client` = 'gbk';\nSET character_set_client = @saved_cs_client;\n", 'a quoted or non-ASCII user variable name', 1];
        yield 'PoC q11: single-quoted saved sql_mode' => ["SET @'OLD_SQL_MODE' = 'ANSI';\nSET sql_mode = @OLD_SQL_MODE;\n", 'a quoted or non-ASCII user variable name', 1];
        yield 'PoC q12: SELECT INTO a backticked name' => ["SELECT 'ANSI' INTO @`OLD_SQL_MODE`;\nSET sql_mode = @OLD_SQL_MODE;\n", 'a quoted or non-ASCII user variable name', 1];
        yield 'PoC q13: double-quoted saved charset' => ["SET @\"saved_cs_client\" = 'sjis';\nSET NAMES utf8mb4;\nSET character_set_client = @saved_cs_client;\n", 'a quoted or non-ASCII user variable name', 1];
        yield 'quoted name assigned in SELECT' => ["SELECT @'x':='ANSI';\n", 'a quoted or non-ASCII user variable name', 1];
        yield 'quoted name, mixed case' => ["sElEcT 'gbk' InTo @`Saved_CS_Client`;\n", 'a quoted or non-ASCII user variable name', 1];
        yield 'quoted name after blanks' => ["SET @ \t `OLD_SQL_MODE` = 'ANSI';\n", 'a quoted or non-ASCII user variable name', 1];
        yield 'quoted name after a comment' => ["SET @/* x */'OLD_SQL_MODE' = 'ANSI';\n", 'a quoted or non-ASCII user variable name', 1];
        yield 'quoted name in a versioned comment' => ["SET @/*!50000 'OLD_SQL_MODE' */ = 'ANSI';\n", 'a quoted or non-ASCII user variable name', 1];
        yield 'quoted name over two lines' => ["SET @\n'OLD_SQL_MODE' = 'ANSI';\n", 'a quoted or non-ASCII user variable name', 2];
        yield 'quoted system variable' => ["SET @@'sql_mode' = 'ANSI';\n", 'a quoted or non-ASCII user variable name', 1];
        yield 'quoted user and host' => ["GRANT SELECT ON *.* TO 'u'@'%';\n", 'a quoted or non-ASCII user variable name', 1];
        yield 'non-ASCII name (accent-insensitive compare)' => ["SET @OLD_SQL_MOD\xc3\x89 = 'ANSI';\nSET @OLD_SQL_MODE = @@SQL_MODE;\n", 'a quoted or non-ASCII user variable name', 1];
        // ZJJ-16.2: saved names are written only from their own variable, and restored only once saved.
        yield 'saved name from a literal, mixed case' => ["SET @Old_Sql_Mode = 'ANSI';\n", 'a SQL_MODE change', 1];
        yield 'saved name from another variable' => ["SET @OLD_SQL_MODE = @x;\n", 'a SQL_MODE change', 1];
        yield 'saved name with :=' => ["SET @saved_cs_client := @@character_set_client;\n", 'a client character set change', 1];
        yield 'saved name from another system variable' => ["SET @saved_cs_client = @@character_set_results;\n", 'a client character set change', 1];
        yield 'saved name from a session-scoped variable' => ["SET @saved_sql_mode = @@SESSION.sql_mode;\n", 'a SQL_MODE change', 1];
        yield 'saved name assigned in SELECT' => ["SELECT 1, @saved_cs_client := 'gbk';\n", 'a client character set change', 1];
        yield 'saved name read into another' => ["SET @x = @saved_cs_client;\n", 'a client character set change', 1];
        yield 'saved name written in a routine body' => ["DELIMITER ;;\nCREATE PROCEDURE `p`() BEGIN SET @OLD_SQL_MODE = 'ANSI'; END ;;\nDELIMITER ;\n", 'a SQL_MODE change', 2];
        yield 'restore before the save' => ["SET sql_mode = @saved_sql_mode;\n", 'a SQL_MODE change', 1];
        yield 'restore from a name of another variable' => ["SET @saved_cs_results = @@character_set_results;\nSET character_set_client = @saved_cs_results;\n", 'a client character set change', 2];
        yield 'results restored before the save' => ["SET character_set_results = @OLD_CHARACTER_SET_RESULTS;\n", 'a client character set change', 1];
        // ZJJ-16.3: only the exact forms dumps write.
        yield 'SET NAMES with COLLATE' => ["SET NAMES utf8mb4 COLLATE utf8mb4_0900_ai_ci;\n", 'a client character set change', 1];
        yield 'SET NAMES quoted allowed charset' => ["SET NAMES 'binary';\n", 'a client character set change', 1];
        yield 'SET CHARACTER SET allowed charset' => ["SET CHARACTER SET ascii;\n", 'a client character set change', 1];
        yield 'SET CHARSET backticked allowed charset' => ["SET CHARSET `utf8mb3`;\n", 'a client character set change', 1];
        yield 'character_set_client quoted' => ["/*!50003 SET character_set_client  = 'latin1' */ ;\n", 'a client character set change', 1];
        yield 'sql_mode double-quoted' => ["SET sql_mode = \"TRADITIONAL\";\n", 'a SQL_MODE change', 1];
        yield 'sql_mode with SET STATEMENT' => ["SET STATEMENT sql_mode = 'STRICT_TRANS_TABLES' FOR SELECT 1;\n", 'a SQL_MODE change', 1];
        yield 'sql_mode with SESSION' => ["SET SESSION sql_mode = 'STRICT_ALL_TABLES';\n", 'a SQL_MODE change', 1];
        yield 'sql_mode backticked' => ["SET `sql_mode` = 'ANSI';\n", 'a SQL_MODE change', 1];
        yield 'sql_mode after another item' => ["SET @a = 1, sql_mode = 'STRICT_ALL_TABLES';\n", 'a SQL_MODE change', 1];
        yield 'half of a statement in a versioned comment' => ["SET character_set_client = /*!99999 utf8mb4, character_set_results = */ @saved_cs_results;\n", 'a client character set change', 1];
        yield 'two versioned comments' => ["/*!40101 SET NAMES utf8mb4 */ /*!40101 , NAMES gbk */;\n", 'a client character set change', 1];
        yield 'a statement over a DELIMITER //' => ["DELIMITER //\nSET NAMES utf8mb4 //\nDELIMITER ;\n", 'a client character set change', 3];
        yield 'sql_mode at the end of a long statement' => ['SELECT ' . str_repeat('1, ', 3000) . "1;\nINSERT INTO `t` VALUES (" . str_repeat("'a',", 2000) . "@x := 1), (@saved_sql_mode := 'ANSI');\n", 'a SQL_MODE change', 2];
        yield 'sql_mode at the start of a long statement' => ["SET sql_mode = 'STRICT_ALL_TABLES', @x = CONCAT(" . str_repeat("'a',", 20000) . "'b');\n", 'a SQL_MODE change', 1];
        // ZJJ-19: a statement cut at 4 KiB of guard stream never loses a guarded name (re-audit PoCs s20, s21).
        yield 'PoC s20: sql_mode named before the cut, = after it' => [self::longSet('sql_mode') . str_repeat('/*!*/', 800) . "\n= 'ANSI';\n", 'a SQL_MODE change', 3];
        yield 'PoC s21: character_set_client named before the cut' => [self::longSet('character_set_client') . str_repeat('/*!*/', 800) . "\n= gbk;\n", 'a client character set change', 3];
        yield 'SET statement longer than 4 KiB on one line' => ['SET @a = 0' . str_repeat(', @p = 1', 700) . ";\n", 'a SET statement longer than 4 KiB', 1];
        yield 'SET statement longer than 4 KiB over lines' => [self::longSet('@x') . "= 1;\n", 'a SET statement longer than 4 KiB', 2];
        yield 'versioned SET statement longer than 4 KiB' => ['/*!40101 SET @a = 0' . str_repeat(', @p = 1', 700) . " */;\n", 'a SET statement longer than 4 KiB', 1];
        yield 'unterminated statement at the end' => ['SET NAMES gbk', 'a client character set change', 1];
        // ZJJ-21: versioned comments the server may skip to their first */ (re-audit PoCs v40-v45, MySQL 9.7.4).
        yield 'PoC v40: quote in a skipped versioned comment' => ["/*!99999 ' */ SET @s=0x53; PREPARE st FROM @s; EXECUTE st; -- '\nSELECT 1;\n", 'a literal holding /* or */ inside a versioned comment', 1];
        yield 'PoC v41: -- in a versioned comment' => ["/*!99999 -- */ SET @s=0x53; PREPARE st FROM @s;\nSELECT 1;\n", 'a comment inside a versioned comment', 1];
        yield 'PoC v42: # in a versioned comment' => ["/*!99999 # */ SET @s=0x53; PREPARE st FROM @s;\nSELECT 1;\n", 'a comment inside a versioned comment', 1];
        yield 'PoC v43: double quote in a versioned comment' => ["/*!99999 \" */ SET @s=0x53; PREPARE st FROM @s; -- \"\nSELECT 1;\n", 'a literal holding /* or */ inside a versioned comment', 1];
        yield 'PoC v44: backtick in a versioned comment' => ["/*!99999 ` */ SET @s=0x53; PREPARE st FROM @s; -- `\nSELECT 1;\n", 'a literal holding /* or */ inside a versioned comment', 1];
        yield 'PoC v45: quote in a MariaDB versioned comment' => ["/*M!999999 ' */ SET @s=0x53; PREPARE st FROM @s; -- '\nSELECT 1;\n", 'a literal holding /* or */ inside a versioned comment', 1];
        yield 'quote in an executed versioned comment' => ["/*!50000 ' */ SET @s=0x53; PREPARE st FROM @s; -- '\nSELECT 1;\n", 'a literal holding /* or */ inside a versioned comment', 1];
        yield 'balanced literal holding */ in a versioned comment' => ["/*!50000 SELECT '*/' */;\n", 'a literal holding /* or */ inside a versioned comment', 1];
        yield 'literal over pieces holding */ in a versioned comment' => ["/*!50000 SELECT '" . str_repeat('x', 70000) . "*/' */;\n", 'a literal holding /* or */ inside a versioned comment', 1];
        yield 'plain comment in a versioned comment' => ["/*!50000 SELECT 1 /* x */ */;\n", 'a comment inside a versioned comment', 1];
        yield 'nested versioned comment' => ["/*!50000 SELECT /*!50000 1 */ */;\n", 'a comment inside a versioned comment', 1];
        yield 'unterminated comment in a versioned comment' => ['/*!50000 SELECT 1 -- ' . str_repeat('x', 70000) . "\n */;\n", 'a comment inside a versioned comment', 1];
        yield 'versioned comment over two statements' => ["/*!50000 SELECT 1; SELECT 2 */;\n", 'a versioned comment that is not closed', 1];
        yield 'versioned comment over ;; in a DELIMITER block' => ["DELIMITER ;;\n/*!50003 SELECT 1;; SELECT 2 */;;\nDELIMITER ;\n", 'a versioned comment that is not closed', 2];
        yield 'versioned comment over // in a DELIMITER block' => ["DELIMITER //\n/*!50003 SELECT 1// SELECT 2 */;//\nDELIMITER ;\n", 'a versioned comment that is not closed', 2];
        yield 'versioned comment open at a DELIMITER line' => ["/*!50003 SELECT 1\nDELIMITER ;;\n*/;\n", 'a versioned comment that is not closed', 2];
        yield 'versioned comment open at the end' => ["/*!50003 SELECT 1\n", 'a versioned comment that is not closed', 1];
        // ZJJ-22: a /* inside a literal of versioned content opens a nested comment for a server that skips it.
        yield 'PoC v50: /* in a literal of a skipped versioned comment' => ["/*!99999 SELECT '/*' */ SELECT ' */ SET @s=0x53; PREPARE st FROM @s; EXECUTE st; -- '\nSELECT 1;\n", 'a literal holding /* or */ inside a versioned comment', 1];
        yield 'PoC v51: double-quoted variant' => ["/*!99999 SELECT \"/*\" */ SELECT \" */ SET @s=0x53; PREPARE st FROM @s; EXECUTE st; -- \"\nSELECT 1;\n", 'a literal holding /* or */ inside a versioned comment', 1];
        yield 'PoC v52: backticked variant' => ["/*!99999 SELECT `/*` */ SELECT ` */ SET @s=0x53; PREPARE st FROM @s; EXECUTE st; -- `\nSELECT 1;\n", 'a literal holding /* or */ inside a versioned comment', 1];
        yield 'PoC v53: MariaDB variant' => ["/*M!999999 SELECT '/*' */ SELECT ' */ SET @s=0x31; PREPARE st FROM @s; EXECUTE st; -- '\nSELECT 1;\n", 'a literal holding /* or */ inside a versioned comment', 1];
        yield 'bare /* in a versioned comment' => ["/*!99999 SELECT 1 /* */ SELECT 2;\n", 'a comment inside a versioned comment', 1];
        yield 'd07: -- then a vertical tab' => ["SELECT 1; --\x0b CREATE TABLE d07_0b (id int);\nSELECT 2;\n", 'a -- comment the client reads as code', 1];
        yield 'd07: -- then a form feed' => ["SELECT 1; --\x0c CREATE TABLE d07_0c (id int);\nSELECT 2;\n", 'a -- comment the client reads as code', 1];
        // ZJJ-21 self-audit: other places where the mysql client and the server could read a literal's end apart.
        yield 'optimizer hint' => ["SELECT /*+ ' */ 1; SELECT 'x; PREPARE st FROM @s; -- ';\n", 'an optimizer hint comment', 1];
        yield 'unterminated optimizer hint' => ['SELECT /*+ ' . str_repeat('x', 70000) . " */ 1;\n", 'an optimizer hint comment', 1];
        yield 'backslash in a quoted name' => ["SELECT `a\\`; SELECT `; PREPARE st FROM @s; -- `;\n", 'a backslash in a quoted name', 1];
        yield 'backslash in a quoted name over pieces' => ['SELECT `' . str_repeat('x', 70000) . "\\`;\n", 'a backslash in a quoted name', 1];
        yield '-- then DEL (a comment for the server, code for the client)' => ["SELECT 1 --\x7f '\nSELECT 'x; PREPARE st FROM @s; -- ';\n", 'a -- comment the client reads as code', 1];
        yield '-- then a control character, unterminated' => ['SELECT 1 --' . "\x01" . str_repeat('x', 70000) . "\n", 'a -- comment the client reads as code', 1];
        yield 'NUL byte' => ["SELECT 'a\x00b';\n", 'a NUL byte', 1];
        yield 'delimiter inside a line' => ["SELECT 1; delimiter '\nSELECT 'x; PREPARE st FROM @s; -- ';\n", 'a DELIMITER inside a line', 1];
        yield 'DELIMITER $$' => ["DELIMITER \$\$\n", 'a DELIMITER other than', 1];
        yield 'dollar-quoted string' => ["CREATE FUNCTION f() RETURNS INT LANGUAGE JAVASCRIPT AS \$\$ ' \$\$;\n", 'a dollar-quoted string', 1];
        yield 'tagged dollar-quoted string' => ["SELECT \$js\$ x \$js\$;\n", 'a dollar-quoted string', 1];
        yield 'client delimiter command' => ["\\d '\nSELECT 1'\n", 'the client command \\d', 1];
        yield 'client command inside a line' => ["SELECT 1 \\. /etc/passwd\n", 'the client command \\.', 1];
        yield 'quote as delimiter' => ["DELIMITER '\n", 'a DELIMITER other than', 1];
        yield 'empty delimiter' => ["DELIMITER\n", 'a DELIMITER other than', 1];
    }

    /** A SET list longer than the guard buffer, ending with $name and a line end (ZJJ-19, PoCs s20 and s21). */
    private static function longSet(string $name): string
    {
        $items = ['SET @a = 0'];
        for ($i = 1; $i <= 600; ++$i) {
            $items[] = '@p' . $i . ' = 1';
        }

        return implode(', ', $items) . ', ' . $name . "\n";
    }

    /** Re-audit PoC p04 (MySQL 9.7.4): with ANSI, `"a\"` is a name and the statements after it run. */
    private const P04 = "/*!40101 SET sql_mode='ANSI' */;\nSELECT 1 AS \"a\\\"; SET @s=0x53455420475449445f4e4558543d27; PREPARE st FROM @s; EXECUTE st; CREATE TABLE t_ansi (id int primary key); -- \"\nCREATE TABLE t_after (id int primary key);\n";

    /** Re-audit PoC p05 (MySQL 9.7.4): in gbk, 0xBF 0x5C is one character, so the quote after it ends the literal. */
    private const P05 = "SET NAMES gbk;\nSELECT '\xbf\\'; SET @s=0x53455420475449445f4e4558543d27; PREPARE st FROM @s; EXECUTE st; CREATE TABLE t_gbk (id int primary key); -- ';\nSET NAMES utf8mb4;\nCREATE TABLE t_after2 (id int primary key);\n";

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
        // ZJJ-22 controls: read alike by the server, the client and the scan.
        yield 'd03: /* inside a plain comment' => ["/* /* */ SELECT ' */ CREATE TABLE d03 (id int); -- ';\nSELECT 1;\n"];
        yield 'd05: backslash before a line end' => ["SELECT 'a\\\nb';\n"];
        yield 'd05b: escaped quote' => ["SELECT 'a\\' b';\n"];
        yield 'd06: doubled quotes' => ["SELECT 'a''b', \"c\"\"d\", `e``f`;\n"];
        yield 'd07: -- then a tab or a CR' => ["SELECT 1; --\t x\nSELECT 2; --\r x\nSELECT 3;\n"];
        yield 's40: ;; inside a literal of a DELIMITER block' => ["DELIMITER ;;\nSELECT ';;' ;;\nCREATE TABLE d_semi (id int) ;;\nDELIMITER ;\n"];
        yield 'safe delimiters' => ["DELIMITER ;;\nSELECT 1;;\nDELIMITER //\nSELECT 1//\n  delimiter ;\n"];
        yield 'versioned comments as dumps write them (ZJJ-21)' => ["/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER `t` BEFORE INSERT ON `x` FOR EACH ROW SET NEW.a = 'a;b', NEW.b = \"c\" */;\nDELIMITER ;;\n/*!50003 CREATE*/ /*!50003 TRIGGER `t2` BEFORE INSERT ON `x` FOR EACH ROW BEGIN\nSET NEW.a = 1; SET NEW.`b``c` = 2;\nEND */;;\nDELIMITER ;\n/*!50001 VIEW `v` AS select 'x' AS `a`, \"y\" AS `b` */;\n/*M!100616 SET @OLD_NOTE_VERBOSITY=@@NOTE_VERBOSITY, NOTE_VERBOSITY=0 */;\nSELECT 1 /* plain ' \" ` */, '*/', `a*/b` -- \x7f is fine in a comment\n;\nSELECT 2 -- \tx\n, 3 --\r\n;\nSELECT 'a\\\\', 'b\\'', 'c''d', \"e\"\"f\", `g``h`, a\$b, \$1, @x\$;\n"];
        yield 'MariaDB sandbox line' => ["/*M!999999\\- enable the sandbox mode */ \nSELECT 1;\n"];
        yield 'dash and slash in code' => ["SELECT 1-1, 4/2, 3--1;\n"];
        yield 'no newline at the end' => ['SELECT 1'];
        yield 'dump charset forms' => ["/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;\n/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;\n/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;\n/*!50503 SET NAMES utf8mb4 */;\n/*!40101 SET @saved_cs_client     = @@character_set_client */;\n/*!40101 SET character_set_client = utf8mb4 */;\n/*!50003 SET character_set_client  = latin1 */ ;\n/*!40101 SET character_set_client = @saved_cs_client */;\n/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;\n/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;\n/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;\nSET NAMES binary;\n"];
        yield 'routine and trigger forms (ZJJ-16)' => ["/*!50003 SET @saved_cs_client      = @@character_set_client */ ;\n/*!50003 SET @saved_cs_results     = @@character_set_results */ ;\n/*!50003 SET @saved_col_connection = @@collation_connection */ ;\n/*!50003 SET character_set_client  = utf8mb4 */ ;\n/*!50003 SET character_set_results = gbk */ ;\n/*!50003 SET collation_connection  = utf8mb4_0900_ai_ci */ ;\n/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;\n/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES' */ ;\nDELIMITER ;;\nCREATE PROCEDURE `p`() BEGIN SELECT 1; END ;;\n/*!50003 SET sql_mode              = @saved_sql_mode */ ;;\nDELIMITER ;\n/*!50003 SET character_set_client  = @saved_cs_client */ ;\n/*!50003 SET character_set_results = @saved_cs_results */ ;\n/*!50003 SET collation_connection  = @saved_col_connection */ ;\n"];
        yield 'mariadb-dump sandbox line, then the header' => ["/*M!999999\\- enable the sandbox mode */ \n-- MariaDB dump\n\n/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;\n/*!40101 SET NAMES utf8mb4 */;\n"];
        yield 'other user variables' => ["SET @OLD_TIME_ZONE=@@TIME_ZONE, TIME_ZONE='+00:00';\nSET @a.b\$c = 1, @x := @y;\nSELECT @@sql_mode, @@character_set_client INTO @m, @c;\nCREATE TABLE `t` (`sql_mode` int, `names` int);\nINSERT INTO `t` (`sql_mode`, `names`) VALUES (1, 2);\n"];
        yield 'charsets of tables and functions' => ["CREATE TABLE `t` (`a` varchar(5) CHARACTER SET gbk, `b` set('x','y') CHARACTER SET sjis, `c` enum('a') CHARSET big5) DEFAULT CHARSET=gbk;\nSELECT CHARSET(`a`), CHARSET(`b`), CONVERT(`a` USING gbk) FROM `t`;\n"];
        yield 'empty and real sql_mode lists' => ["SET sql_mode = '';\n/*!50003 SET sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION' */ ;\nSET sql_mode = 'TRADITIONAL';\n"];
        yield 'long code (the guard stream is cut between tokens)' => ['INSERT INTO `t` VALUES ' . str_repeat("(1,'abc',NULL,`x`),", 400) . "(2,'d');\nSET NAMES utf8mb4;\n"];
        yield 'long statement then an exact form on the same line' => ['SELECT ' . str_repeat('1, ', 3000) . "1; SET NAMES utf8mb4;\n"];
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
        self::assertSame('a SQL_MODE change', DrillStatementScanner::scan($state, "de = 'ANSI';\n", true));
        $state = DrillStatementScanner::start();
        self::assertNull(DrillStatementScanner::scan($state, 'SET sql_mo', false));
        self::assertNull(DrillStatementScanner::scan($state, "de = 'STRICT_ALL_TABLES';\n", true));

        // A guarded setting whose value comes with the next piece is checked then.
        $state = DrillStatementScanner::start();
        self::assertNull(DrillStatementScanner::scan($state, 'SET NAMES ', false));
        self::assertSame('a client character set change', DrillStatementScanner::scan($state, "gbk;\n", true));
        $state = DrillStatementScanner::start();
        self::assertNull(DrillStatementScanner::scan($state, 'SET NAMES ', false));
        self::assertNull(DrillStatementScanner::scan($state, "utf8mb4;\n", true));
        // ZJJ-16: a statement longer than the guard buffer keeps its end; a guarded setting in it is refused.
        $state = DrillStatementScanner::start();
        self::assertNull(DrillStatementScanner::scan($state, 'SELECT ' . str_repeat('1, ', 3000), false));
        self::assertStringStartsWith("\x01 ", $state['g']);
        self::assertLessThan(300, strlen($state['g']));
        self::assertSame('a client character set change', DrillStatementScanner::scan($state, "1, NAMES utf8mb4;\n", true));
        $state = DrillStatementScanner::start();
        self::assertNull(DrillStatementScanner::scan($state, 'SELECT ' . str_repeat('1, ', 3000), false));
        self::assertNull(DrillStatementScanner::scan($state, "1; SET NAMES utf8mb4; SET @saved_cs_client = @@character_set_client;\n", true));
        self::assertSame(' saved_cs_client ', $state['s']);
        self::assertNull(DrillStatementScanner::finish($state));
        $state = DrillStatementScanner::start();
        self::assertSame('a SQL_MODE change', DrillStatementScanner::scan($state, 'SET sql_mode = 4, @x = ' . str_repeat('1 + ', 2000), false));
        // ZJJ-19: a name split by the cut is joined again (the kept end is flattened); a name after the cut with its `=`
        // on a later line is refused at the end; a statement flagged at the cut is refused at its end, or by finish().
        $state = DrillStatementScanner::start();
        self::assertNull(DrillStatementScanner::scan($state, 'SELECT ' . str_repeat('1, ', 2000) . '@@SESSION . sql_', false));
        self::assertStringEndsWith('@@SESSION . sql_', $state['g']);
        self::assertSame('a SQL_MODE change', DrillStatementScanner::scan($state, "mode = 'ANSI';\n", true));
        $state = DrillStatementScanner::start();
        self::assertNull(DrillStatementScanner::scan($state, 'SELECT ' . str_repeat('1, /*!*/ ', 1000), false));
        self::assertStringNotContainsString('/*!', $state['g']);
        self::assertNull(DrillStatementScanner::scan($state, "1, @@sql_mode\n", true));
        self::assertSame('a SQL_MODE change', DrillStatementScanner::scan($state, "= 'ANSI';\n", true));
        $state = DrillStatementScanner::start();
        self::assertNull(DrillStatementScanner::scan($state, 'SELECT @@sql_mode, ' . str_repeat('1, ', 2000), false));
        self::assertSame('a SQL_MODE change', $state['n']);
        self::assertNull(DrillStatementScanner::scan($state, str_repeat('1, ', 2000), false));
        self::assertSame('a SQL_MODE change', DrillStatementScanner::scan($state, "1;\n", true));
        self::assertSame('', $state['n']);
        $state = DrillStatementScanner::start();
        self::assertNull(DrillStatementScanner::scan($state, '/*!40101 SET @a = 0' . str_repeat(', @p = 1', 700) . ' */', true));
        self::assertSame('a SET statement longer than 4 KiB', DrillStatementScanner::finish($state));
        // The last statement, without a delimiter, is checked by finish().
        $state = DrillStatementScanner::start();
        self::assertNull(DrillStatementScanner::scan($state, 'SET NAMES gbk', true));
        self::assertSame('a client character set change', DrillStatementScanner::finish($state));
        // The guard stream keeps a quoted name of a literal over several pieces.
        $state = DrillStatementScanner::start();
        self::assertNull(DrillStatementScanner::scan($state, 'SET NAMES `' . str_repeat('g', 1000), false));
        self::assertSame('a client character set change', DrillStatementScanner::scan($state, "bk`;\n", true));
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
