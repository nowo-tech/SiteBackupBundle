<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Integration\RealClient;

use Nowo\SiteBackupBundle\Backup\BackupArchiver;
use Nowo\SiteBackupBundle\Database\BuiltinMysqlDumper;
use Nowo\SiteBackupBundle\Database\DumpImporter;
use Nowo\SiteBackupBundle\Database\TableStatsCollector;
use Nowo\SiteBackupBundle\Drill\RestoreDrill;
use Nowo\SiteBackupBundle\Drill\SnapshotTableStats;
use Nowo\SiteBackupBundle\Model\BackupOptions;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

use function bin2hex;
use function file_put_contents;
use function getenv;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function json_encode;
use function parse_url;
use function random_bytes;
use function rawurldecode;
use function str_replace;
use function trim;
use function usleep;

/**
 * 1.42 (Beacon/DEVOPS, REQ-RUNTIME-003): a backup taken while another session keeps writing must drill clean. Real
 * servers and dump clients (CI job "Real MySQL clients"): MySQL 8.4 with the Oracle mysqldump 8.4, MariaDB 11.8 with
 * mariadb-dump 11.8. A writer inserts into `hot` and updates `counter` during the whole backup; `cold` is never
 * written. The snapshot statistics must mark the written tables, the drill must pass, and the statistics read after
 * the dump (the 1.41 comparison) must differ from the dump, which proves the writes overlapped the backup.
 */
final class RealSnapshotStatsTest extends TestCase
{
    public function testConcurrentWritesDuringTheBackupDoNotFailTheDrill(): void
    {
        $shared = getenv('SBB_REAL_SHARED_DIR');
        if (!is_string($shared) || $shared === '') {
            self::markTestSkipped('Real client test: set SBB_REAL_SHARED_DIR and the SBB_REAL_* servers and clients.');
        }
        $cases = [
            'MySQL 8.4 + Oracle mysqldump' => ['SBB_REAL_DATABASE_URL', 'SBB_REAL_CLIENT_ORACLE', 'SBB_REAL_DUMP_ORACLE'],
            'MariaDB 11.8 + mariadb-dump'  => ['SBB_REAL_MARIADB_URL', 'SBB_REAL_CLIENT_MARIADB', 'SBB_REAL_DUMP_MARIADB'],
        ];
        foreach ($cases as $label => [$urlEnv, $clientEnv, $dumpEnv]) {
            $url    = getenv($urlEnv);
            $client = getenv($clientEnv);
            $dumper = getenv($dumpEnv);
            if (!is_string($url) || $url === '' || !is_string($client) || $client === '' || !is_string($dumper) || $dumper === '') {
                self::markTestSkipped('Real client test: set ' . $urlEnv . ', ' . $clientEnv . ' and ' . $dumpEnv . '.');
            }
            $this->drillWhileWriting($label, $url, $client, $dumper, $shared);
        }
    }

    private function drillWhileWriting(string $label, string $url, string $client, string $dumper, string $shared): void
    {
        $id        = bin2hex(random_bytes(4));
        $source    = 'beacon_rdrill_src_' . $id;
        $schema    = 'beacon_rdrill_' . $id;
        $sourceUrl = str_replace('/beacon', '/' . $source, $url);
        $root      = $shared . '/snap-' . $id;
        (new Filesystem())->mkdir([$root . '/project/config', $root . '/work']);
        file_put_contents($root . '/project/config/app.yaml', 'a: b');

        $this->query($client, $url, 'CREATE DATABASE ' . $source);
        $writer = null;
        try {
            $cold = [];
            $hot  = [];
            for ($i = 1; $i <= 200; ++$i) {
                $cold[] = "({$i},'c{$i}')";
                $hot[]  = "('h{$i}')";
            }
            $this->query($client, $sourceUrl, 'CREATE TABLE cold (id INT PRIMARY KEY, v VARCHAR(20)) ENGINE=InnoDB; '
                . 'CREATE TABLE hot (id INT AUTO_INCREMENT PRIMARY KEY, v VARCHAR(20)) ENGINE=InnoDB; '
                . 'CREATE TABLE counter (id INT PRIMARY KEY, n INT NOT NULL) ENGINE=InnoDB; '
                . 'INSERT INTO cold VALUES ' . implode(',', $cold) . '; INSERT INTO hot (v) VALUES ' . implode(',', $hot) . '; INSERT INTO counter VALUES (1, 0);');

            // The writer: autocommitted inserts and updates, a few milliseconds apart, for longer than the backup.
            $script = '';
            for ($i = 1; $i <= 6000; ++$i) {
                $script .= "INSERT INTO hot (v) VALUES ('w{$i}'); UPDATE counter SET n = n + 1 WHERE id = 1; DO SLEEP(0.003);\n";
            }
            $writer = $this->client($client, $sourceUrl, ['--batch']);
            $writer->setInput($script);
            $writer->setTimeout(600);
            $writer->start();
            for ($wait = 0; $wait < 300 && (int) $this->query($client, $sourceUrl, 'SELECT n FROM counter') < 20; ++$wait) {
                usleep(100_000);
            }
            self::assertTrue($writer->isRunning(), $label . ': the writer runs during the backup');

            $archiver = new BackupArchiver($root . '/project', $root . '/storage', ['config'], [], null, 300, builtinDumper: new BuiltinMysqlDumper($sourceUrl, $dumper, timeoutSeconds: 300), workDir: $root . '/work', statsCollector: new TableStatsCollector($sourceUrl, $client));
            $artifact = $archiver->create(new BackupOptions(includeFiles: false, recordTableStats: true));
            self::assertTrue($writer->isRunning(), $label . ': the writer still runs after the backup');

            $meta     = $artifact->getMeta();
            $snapshot = $meta[SnapshotTableStats::META_KEY] ?? null;
            self::assertIsArray($snapshot, $label . ': snapshot statistics recorded; warnings: ' . implode(' | ', is_array($meta['warnings'] ?? null) ? $meta['warnings'] : []));
            self::assertContains('hot', $snapshot['unstable'], $label);
            self::assertContains('counter', $snapshot['unstable'], $label);
            self::assertNotContains('cold', $snapshot['unstable'], $label);
            self::assertSame(200, $snapshot['rows']['cold'], $label);
            self::assertNotSame($meta['table_stats']['hot']['rows'], $snapshot['rows']['hot'], $label . ': rows were written between the dump snapshot and the statistics after it (the 1.41 drill would fail)');

            $drill  = new RestoreDrill($archiver, new DumpImporter($url, $client, timeoutSeconds: 300), new TableStatsCollector($url, $client), $root . '/work', restrictedAccount: true);
            $report = $drill->run($artifact, $schema);
            self::assertTrue($report->passed, $label . ': ' . json_encode($report->toArray()));
            self::assertTrue($report->statsInSnapshot, $label);
            self::assertSame(3, $report->tablesChecked, $label);
            self::assertTrue(in_array('hot', $report->writtenDuringBackup, true), $label);
            self::assertSame('', $this->query($client, $url, "SHOW DATABASES LIKE '" . $schema . "'"), $label . ': the throwaway schema is dropped');
        } finally {
            $writer?->stop(0);
            $this->query($client, $url, 'DROP DATABASE IF EXISTS ' . $source);
            $this->query($client, $url, 'DROP DATABASE IF EXISTS ' . $schema);
            (new Filesystem())->remove($root);
        }
    }

    /**
     * @param list<string> $options
     */
    private function client(string $client, string $url, array $options): Process
    {
        $parts = (array) parse_url($url);

        return new Process(
            [$client, '--host=' . ($parts['host'] ?? '127.0.0.1'), '--port=' . ($parts['port'] ?? 3306), '--user=' . rawurldecode((string) ($parts['user'] ?? '')), ...$options, '--', trim((string) ($parts['path'] ?? ''), '/')],
            null,
            ['MYSQL_PWD' => rawurldecode((string) ($parts['pass'] ?? ''))],
        );
    }

    private function query(string $client, string $url, string $sql): string
    {
        $process = $this->client($client, $url, ['--batch', '--skip-column-names', '--execute=' . $sql]);
        $process->mustRun();

        return trim($process->getOutput());
    }
}
