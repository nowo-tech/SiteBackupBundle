<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Integration\RealClient;

use Nowo\SiteBackupBundle\Database\DumpImporter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

use function bin2hex;
use function file_put_contents;
use function getenv;
use function is_string;
use function parse_url;
use function random_bytes;
use function rawurldecode;
use function str_replace;
use function trim;

/**
 * 1.42 (audit ZJD-M2): a hostile dump with `DEFINER=root` views, triggers and routines, and `SQL_LOG_BIN = 0`, imported
 * by a drill account with `ALL` on its prefix only (no SET_ANY_DEFINER, no SESSION_VARIABLES_ADMIN). The drill filter
 * strips the clauses: the import succeeds and every object is owned by the drill account itself. Real servers and
 * clients (CI job "Real MySQL clients"): MySQL 8.4 with the Oracle client, MariaDB 11.8 with the MariaDB client.
 */
final class RealDrillDefinerTest extends TestCase
{
    private const HOSTILE = <<<'SQL'
        /*!40101 SET NAMES utf8mb4 */;
        SET @@SESSION.SQL_LOG_BIN= 0;
        CREATE TABLE `t` (`id` int NOT NULL, `note` varchar(80) DEFAULT NULL);
        INSERT INTO `t` VALUES (1,'DEFINER=`root`@`localhost` stays in the row data');
        /*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER `tr` BEFORE INSERT ON `t` FOR EACH ROW SET NEW.id = NEW.id + 0 */;
        /*!50001 CREATE ALGORITHM=UNDEFINED */
        /*!50013 DEFINER=`root`@`localhost` SQL SECURITY DEFINER */
        /*!50001 VIEW `v` AS select `t`.`id` AS `id` from `t` */;
        DELIMITER ;;
        CREATE DEFINER=`root`@`%` PROCEDURE `p`()
        BEGIN
          SELECT 1;
        END ;;
        CREATE DEFINER=root@localhost FUNCTION `f`() RETURNS int
            DETERMINISTIC
        RETURN 1 ;;
        DELIMITER ;
        INSERT INTO `t` VALUES (2,'two');
        SQL;

    public function testDefinerClausesAreStrippedFromDrillImports(): void
    {
        $shared = getenv('SBB_REAL_SHARED_DIR');
        if (!is_string($shared) || $shared === '') {
            self::markTestSkipped('Real client test: set SBB_REAL_SHARED_DIR and the SBB_REAL_* servers and clients.');
        }
        (new Filesystem())->mkdir($shared);
        foreach (['MySQL 8.4' => ['SBB_REAL_DATABASE_URL', 'SBB_REAL_CLIENT_ORACLE'], 'MariaDB 11.8' => ['SBB_REAL_MARIADB_URL', 'SBB_REAL_CLIENT_MARIADB']] as $label => [$urlEnv, $clientEnv]) {
            $url    = getenv($urlEnv);
            $client = getenv($clientEnv);
            if (!is_string($url) || $url === '' || !is_string($client) || $client === '') {
                self::markTestSkipped('Real client test: set ' . $urlEnv . ' and ' . $clientEnv . '.');
            }
            $schema = 'beacon_rdrill_def_' . bin2hex(random_bytes(4));
            $dump   = $shared . '/definer-' . $schema . '.sql';
            file_put_contents($dump, self::HOSTILE . "\n");
            $importer = new DumpImporter($url, $client);
            $importer->createSchema($schema);
            try {
                $importer->importInto($dump, $schema);

                $me = str_replace("'", '', $this->query($client, $url, 'SELECT CURRENT_USER()'));
                self::assertSame($me, $this->query($client, $url, "SELECT DEFINER FROM information_schema.VIEWS WHERE TABLE_SCHEMA = '" . $schema . "'"), $label . ': view');
                self::assertSame($me, $this->query($client, $url, "SELECT DEFINER FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = '" . $schema . "'"), $label . ': trigger');
                self::assertSame($me . "\n" . $me, $this->query($client, $url, "SELECT DEFINER FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = '" . $schema . "' ORDER BY ROUTINE_NAME"), $label . ': procedure and function');
                self::assertSame("1\tDEFINER=`root`@`localhost` stays in the row data\n2\ttwo", $this->query($client, $url, 'SELECT id, note FROM ' . $schema . '.t ORDER BY id'), $label . ': row data untouched, the trigger ran');
            } finally {
                $importer->dropSchema($schema);
                (new Filesystem())->remove($dump);
            }
        }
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
