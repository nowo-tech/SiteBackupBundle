<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Integration\RealClient;

use InvalidArgumentException;
use Nowo\SiteBackupBundle\Database\DumpImporter;
use Nowo\SiteBackupBundle\Exception\DumpFailedException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

use function bin2hex;
use function copy;
use function file_get_contents;
use function file_put_contents;
use function getenv;
use function is_string;
use function parse_url;
use function random_bytes;
use function rawurldecode;
use function trim;

/**
 * 1.43 (Beacon/DEVOPS, audit ZJJ): MySQL 8.4 with binary logging and GTIDs on (CI job "Real MySQL clients", server
 * `sbb-mysql-gtid`). A real `mysqldump --set-gtid-purged=ON` dump (trigger, stored function, `SQL_LOG_BIN` lines and a
 * multi-line `SET @@GLOBAL.GTID_PURGED` of foreign GTIDs) is drilled:
 *
 * - with `backup.drill.skip_binlog` and an account with SESSION_VARIABLES_ADMIN, the whole drill (create, import,
 *   drop) leaves `gtid_executed` unchanged: nothing reached the binary log;
 * - without it, the drill is written to the binary log (the 1.42.0 behaviour);
 * - with it and an account without SESSION_VARIABLES_ADMIN, the drill fails with ERROR 1227 before it writes anything
 *   and the error names the grant (ZJJ-7);
 * - in every case the dump's GTID_PURGED never reaches the server;
 * - a dump that sets GTID_NEXT (errant GTID) is refused before anything is imported (ZJJ-2);
 * - on MariaDB (server `sbb-mariadb`), skip_binlog is refused before anything runs (ZJJ-1).
 */
final class RealDrillBinlogTest extends TestCase
{
    private const DUMP = __DIR__ . '/../../Fixtures/drill-dumps/mysqldump-8.4.13-gtid-on.sql';

    /** A GTID of the dump's `SET @@GLOBAL.GTID_PURGED` (not from the test server). */
    private const FOREIGN_GTID = '11111111-2222-3333-4444-555555555555';

    public function testDrillsStayOutOfTheBinaryLogOnDemand(): void
    {
        $shared = getenv('SBB_REAL_SHARED_DIR');
        $url    = getenv('SBB_REAL_GTID_URL');
        $plain  = getenv('SBB_REAL_GTID_PLAIN_URL');
        $client = getenv('SBB_REAL_CLIENT_ORACLE');
        if (!is_string($shared) || $shared === '' || !is_string($url) || $url === '' || !is_string($plain) || $plain === '' || !is_string($client) || $client === '') {
            self::markTestSkipped('Real client test: set SBB_REAL_SHARED_DIR, SBB_REAL_GTID_URL, SBB_REAL_GTID_PLAIN_URL and SBB_REAL_CLIENT_ORACLE.');
        }
        (new Filesystem())->mkdir($shared);

        self::assertSame('1', $this->query($client, $url, 'SELECT @@GLOBAL.log_bin'));
        self::assertSame('ON', $this->query($client, $url, 'SELECT @@GLOBAL.gtid_mode'));

        $before = $this->gtidExecuted($client, $url);
        $this->drill(new DumpImporter($url, $client, drillSkipBinlog: true), $client, $url);
        self::assertSame($before, $this->gtidExecuted($client, $url), 'skip_binlog: the drill added nothing to the binary log');

        $this->drill(new DumpImporter($url, $client), $client, $url);
        self::assertNotSame($before, $this->gtidExecuted($client, $url), 'without skip_binlog the drill is binlogged');
        self::assertStringNotContainsString(self::FOREIGN_GTID, $this->gtidExecuted($client, $url), 'GTID_PURGED is always dropped');

        $before   = $this->gtidExecuted($client, $url);
        $schema   = 'beacon_rdrill_gtid_' . bin2hex(random_bytes(4));
        $importer = new DumpImporter($plain, $client, drillSkipBinlog: true);
        try {
            $importer->createSchema($schema);
            self::fail('Expected ERROR 1227 without SESSION_VARIABLES_ADMIN');
        } catch (DumpFailedException $e) {
            self::assertStringContainsString('ERROR 1227', $e->getMessage());
            self::assertStringContainsString('needs SESSION_VARIABLES_ADMIN', $e->getMessage());
        }
        self::assertSame('0', $this->query($client, $url, "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = '" . $schema . "'"));
        self::assertSame($before, $this->gtidExecuted($client, $url));

        // ZJJ-2 proof of concept: an errant GTID, then a table. Refused before the client runs.
        $schema   = 'beacon_rdrill_gtid_' . bin2hex(random_bytes(4));
        $dump     = $shared . '/drill-' . $schema . '.sql';
        $importer = new DumpImporter($url, $client, drillSkipBinlog: true);
        file_put_contents($dump, file_get_contents(self::DUMP) . "SET GTID_NEXT='" . self::FOREIGN_GTID . ":99';\nCREATE TABLE `poc` (`id` int);\n");
        $importer->createSchema($schema);
        try {
            $importer->importInto($dump, $schema);
            self::fail('Expected a refusal');
        } catch (DumpFailedException $e) {
            self::assertStringContainsString('The dump holds GTID_NEXT', $e->getMessage());
        } finally {
            self::assertSame('0', $this->query($client, $url, "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = '" . $schema . "'"));
            $importer->dropSchema($schema);
            (new Filesystem())->remove($dump);
        }
        self::assertSame($before, $this->gtidExecuted($client, $url));
        self::assertStringNotContainsString(self::FOREIGN_GTID, $this->gtidExecuted($client, $url));

        // ZJJ-11 / ZJJ-12 re-audit PoCs (ANSI double-quoted name, gbk backslash): refused before the client runs.
        $pocs = [
            'a SQL_MODE change'             => "/*!40101 SET sql_mode='ANSI' */;\nSELECT 1 AS \"a\\\"; SET GTID_NEXT='" . self::FOREIGN_GTID . ":98'; CREATE TABLE t_ansi (id int primary key); -- \"\n",
            'a client character set change' => "SET NAMES gbk;\nSELECT '\xbf\\'; SET GTID_NEXT='" . self::FOREIGN_GTID . ":97'; CREATE TABLE t_gbk (id int primary key); -- ';\n",
        ];
        foreach ($pocs as $refusal => $poc) {
            $schema = 'beacon_rdrill_gtid_' . bin2hex(random_bytes(4));
            $dump   = $shared . '/drill-' . $schema . '.sql';
            file_put_contents($dump, $poc);
            $importer->createSchema($schema);
            try {
                $importer->importInto($dump, $schema);
                self::fail('Expected a refusal');
            } catch (DumpFailedException $e) {
                self::assertStringContainsString('The dump holds ' . $refusal, $e->getMessage());
            } finally {
                self::assertSame('0', $this->query($client, $url, "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = '" . $schema . "'"));
                $importer->dropSchema($schema);
                (new Filesystem())->remove($dump);
            }
        }
        self::assertSame($before, $this->gtidExecuted($client, $url));
    }

    public function testMariaDbRefusesSkipBinlog(): void
    {
        $url    = getenv('SBB_REAL_MARIADB_URL');
        $client = getenv('SBB_REAL_CLIENT_MARIADB');
        if (!is_string($url) || $url === '' || !is_string($client) || $client === '') {
            self::markTestSkipped('Real client test: set SBB_REAL_MARIADB_URL and SBB_REAL_CLIENT_MARIADB.');
        }
        $schema = 'beacon_rdrill_maria_' . bin2hex(random_bytes(4));
        try {
            (new DumpImporter($url, $client, drillSkipBinlog: true))->createSchema($schema);
            self::fail('Expected a refusal');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('refused on MariaDB servers', $e->getMessage());
        }
        self::assertSame('0', $this->query($client, $url, "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = '" . $schema . "'"));
    }

    private function drill(DumpImporter $importer, string $client, string $url): void
    {
        $schema = 'beacon_rdrill_gtid_' . bin2hex(random_bytes(4));
        $dump   = getenv('SBB_REAL_SHARED_DIR') . '/drill-' . $schema . '.sql';
        copy(self::DUMP, $dump);
        $importer->createSchema($schema);
        try {
            $importer->importInto($dump, $schema);
            self::assertSame("1\ta\n2\tb", $this->query($client, $url, 'SELECT id, note FROM ' . $schema . '.t ORDER BY id'));
            self::assertSame('tr', $this->query($client, $url, "SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = '" . $schema . "'"));
            self::assertSame('1', $this->query($client, $url, 'SELECT ' . $schema . '.f()'));
        } finally {
            $importer->dropSchema($schema);
            (new Filesystem())->remove($dump);
        }
    }

    private function gtidExecuted(string $client, string $url): string
    {
        return $this->query($client, $url, 'SELECT @@GLOBAL.gtid_executed');
    }

    private function query(string $client, string $url, string $sql): string
    {
        $parts   = (array) parse_url($url);
        $process = new Process(
            [$client, '--host=' . ($parts['host'] ?? '127.0.0.1'), '--port=' . ($parts['port'] ?? 3306), '--user=' . rawurldecode((string) ($parts['user'] ?? '')), '--batch', '--skip-column-names', '--raw', '--execute=' . $sql, '--', trim((string) ($parts['path'] ?? ''), '/')],
            null,
            ['MYSQL_PWD' => rawurldecode((string) ($parts['pass'] ?? ''))],
        );
        $process->mustRun();

        return trim($process->getOutput());
    }
}
