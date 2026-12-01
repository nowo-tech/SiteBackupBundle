<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Integration\RealClient;

use Nowo\SiteBackupBundle\Backup\BackupArchiver;
use Nowo\SiteBackupBundle\Database\DumpImporter;
use Nowo\SiteBackupBundle\Database\TableStatsCollector;
use Nowo\SiteBackupBundle\Drill\Remote\ConfiguredRemoteDrillSourceResolver;
use Nowo\SiteBackupBundle\Drill\Remote\DenyAllDrillApprovalGate;
use Nowo\SiteBackupBundle\Drill\Remote\NoArchivePasswordEscrow;
use Nowo\SiteBackupBundle\Drill\Remote\RemoteDrillRequest;
use Nowo\SiteBackupBundle\Drill\Remote\RemoteRestoreDrill;
use Nowo\SiteBackupBundle\Drill\RestoreDrill;
use Nowo\SiteBackupBundle\Model\BackupOptions;
use Nowo\SiteBackupBundle\Remote\InMemoryRemoteTarget;
use Nowo\SiteBackupBundle\Remote\RemoteBackupPublisher;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

use function bin2hex;
use function escapeshellarg;
use function file_put_contents;
use function getenv;
use function is_string;
use function parse_url;
use function random_bytes;
use function rawurldecode;
use function str_replace;
use function trim;

/**
 * 1.41 remote restore drill against a REAL MySQL 8.4 server with the Oracle mysql 8.4 and MariaDB 11.x clients (CI
 * job "Real MySQL clients"; the app account may create `beacon\_rdrill%` schemas). A backup of a source schema is
 * published to a remote target, drilled into a throwaway schema, compared and dropped. Skipped without the
 * environment of {@see RealMysqlClientImportTest}.
 */
final class RealRemoteDrillTest extends TestCase
{
    public function testRemoteDrillWithBothClients(): void
    {
        foreach (['SBB_REAL_CLIENT_ORACLE', 'SBB_REAL_CLIENT_MARIADB'] as $env) {
            [$client, $url, $shared] = $this->environment($env);
            $id                      = bin2hex(random_bytes(4));
            $source                  = 'beacon_rdrill_src_' . $id;
            $schema                  = 'beacon_rdrill_' . $id;
            $root                    = $shared . '/rdrill-' . $id;
            (new Filesystem())->mkdir([$root . '/project/config', $root . '/work']);
            file_put_contents($root . '/project/config/app.yaml', 'a: b');

            $sql = "CREATE TABLE t (id INT PRIMARY KEY, v VARCHAR(10));\nINSERT INTO t VALUES (1,'a'),(2,'b'),(3,'c');\n";
            file_put_contents($root . '/dump.sql', $sql);
            $this->query($client, $url, 'CREATE DATABASE ' . $source);

            try {
                $sourceUrl = str_replace('/beacon', '/' . $source, $url);
                $this->query($client, $sourceUrl, str_replace("\n", ' ', $sql));
                $archiver = new BackupArchiver($root . '/project', $root . '/storage', ['config'], [], 'cat ' . escapeshellarg($root . '/dump.sql'), 120, workDir: $root . '/work', statsCollector: new TableStatsCollector($sourceUrl, $client));
                $artifact = $archiver->create(new BackupOptions(includeFiles: false, recordTableStats: true));
                $target   = new InMemoryRemoteTarget();
                (new RemoteBackupPublisher())->publish($artifact, $target, 'runs/', 'runs/' . $artifact->getId() . '.tar.gz');

                $drill  = new RestoreDrill($archiver, new DumpImporter($url, $client), new TableStatsCollector($url, $client), $root . '/work', restrictedAccount: true);
                $remote = new RemoteRestoreDrill($drill, $archiver, new ConfiguredRemoteDrillSourceResolver($target, 'runs/'), new DenyAllDrillApprovalGate(), new NoArchivePasswordEscrow(), $root . '/locks', workDir: $root . '/work');
                $result = $remote->drill(new RemoteDrillRequest('ci', backupId: $artifact->getId(), schema: $schema));

                self::assertTrue($result->report->passed, $env);
                self::assertSame(1, $result->report->tablesChecked, $env);
                self::assertSame('', $this->query($client, $url, "SHOW DATABASES LIKE '" . $schema . "'"), $env . ': the throwaway schema is dropped');
            } finally {
                $this->query($client, $url, 'DROP DATABASE IF EXISTS ' . $source);
                (new Filesystem())->remove($root);
            }
        }
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private function environment(string $clientEnv): array
    {
        $client = getenv($clientEnv);
        $url    = getenv('SBB_REAL_DATABASE_URL');
        $shared = getenv('SBB_REAL_SHARED_DIR');
        if (!is_string($client) || $client === '' || !is_string($url) || $url === '' || !is_string($shared) || $shared === '') {
            self::markTestSkipped('Real client test: set SBB_REAL_DATABASE_URL, SBB_REAL_SHARED_DIR and ' . $clientEnv . '.');
        }
        (new Filesystem())->mkdir($shared);

        return [$client, $url, $shared];
    }

    private function query(string $client, string $url, string $sql): string
    {
        $parts   = (array) parse_url($url);
        $process = new Process(
            [$client, '--host=' . ($parts['host'] ?? '127.0.0.1'), '--port=' . ($parts['port'] ?? 3306), '--user=' . rawurldecode((string) ($parts['user'] ?? '')), '--batch', '--skip-column-names', '--execute=' . $sql, '--', trim((string) ($parts['path'] ?? ''), '/')],
            null,
            ['MYSQL_PWD' => rawurldecode((string) ($parts['pass'] ?? ''))],
        );
        $process->mustRun();

        return trim($process->getOutput());
    }
}
