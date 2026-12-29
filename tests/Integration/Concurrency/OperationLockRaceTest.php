<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Integration\Concurrency;

use Nowo\SiteBackupBundle\Backup\BackupArchiver;
use Nowo\SiteBackupBundle\Exception\BackupAlreadyRunningException;
use Nowo\SiteBackupBundle\Lock\BackupOperationLock;
use Nowo\SiteBackupBundle\Model\BackupHistoryEntry;
use Nowo\SiteBackupBundle\Storage\FilesystemBackupHistoryStorage;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Lock\Store\PdoStore;
use Symfony\Component\Process\Process;
use Throwable;

use function array_column;
use function array_count_values;
use function array_filter;
use function array_map;
use function array_values;
use function count;
use function explode;
use function file_get_contents;
use function file_put_contents;
use function getenv;
use function glob;
use function hash;
use function is_file;
use function is_string;
use function json_decode;
use function json_encode;
use function max;
use function microtime;
use function min;
use function str_contains;
use function str_starts_with;
use function sys_get_temp_dir;
use function touch;
use function trim;
use function uniqid;
use function unlink;
use function usleep;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

/**
 * REQ-RUNTIME-003: real races between separate PHP processes on a shared lock store. Only one backup / restore /
 * setup run holds the operation lock; the other gets {@see BackupAlreadyRunningException} and does nothing.
 *
 * Stores: the flock fallback (one host), Symfony Lock FlockStore (shared directory) and, when
 * SBB_RACE_MYSQL / SBB_RACE_MARIADB / SBB_RACE_PGSQL are set ("dsn|user|password"), Symfony Lock PdoStore on that
 * server (CI job "Databases (lock-store races)": MySQL 8.4, MariaDB 11.4, PostgreSQL 16). Every child process has a
 * hard timeout, so a hang fails fast.
 */
final class OperationLockRaceTest extends TestCase
{
    private const CHILD = __DIR__ . '/Fixtures/race-child.php';

    private const CHILD_TIMEOUT = 60.0;

    public const PDO_TABLE = 'sbb_race_lock_keys';

    /** 1.44+: the DB matrix (SQLite file, MySQL 8.4 / 9.7, MariaDB 11.4, PostgreSQL 16): "dsn|user|password". */
    private const PDO_STORES = ['sqlite' => 'SBB_RACE_SQLITE', 'mysql' => 'SBB_RACE_MYSQL', 'mysql 9.7' => 'SBB_RACE_MYSQL97', 'mariadb' => 'SBB_RACE_MARIADB', 'pgsql' => 'SBB_RACE_PGSQL'];

    private string $key;

    private string $root;

    private Filesystem $fs;

    protected function setUp(): void
    {
        $this->fs   = new Filesystem();
        $this->root = sys_get_temp_dir() . '/nowo-sbb-race-' . uniqid('', true);
        // One key per test: a row left by a killed holder never leaks into the next test.
        $this->key = 'sbb_race.' . bin2hex(random_bytes(6));
        $this->fs->mkdir([$this->root . '/project/config', $this->root . '/storage', $this->root . '/locks', $this->root . '/setup']);
        file_put_contents($this->root . '/project/config/app.yaml', "foo: bar\n");
    }

    protected function tearDown(): void
    {
        $this->fs->remove($this->root);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function stores(): iterable
    {
        yield 'flock fallback' => ['flock'];
        yield 'symfony FlockStore' => ['flock_store'];
        foreach (self::PDO_STORES as $name => $env) {
            yield 'symfony PdoStore ' . $name => ['pdo:' . $env];
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function expiringStores(): iterable
    {
        foreach (self::PDO_STORES as $name => $env) {
            yield 'symfony PdoStore ' . $name => ['pdo:' . $env];
        }
    }

    #[DataProvider('stores')]
    public function testTwoBackupsAtOnceOnlyOneRuns(string $store): void
    {
        $results = $this->race($store, [['op' => 'create'], ['op' => 'create']]);

        self::assertSame(['locked' => 1, 'won' => 1], $this->outcomes($results), $this->describe($results));
        self::assertCount(1, $this->archives(), 'exactly one backup was written');
        $this->assertLockFree($store);
    }

    #[DataProvider('stores')]
    public function testARestoreNeverRunsWhileABackupIsTaken(string $store): void
    {
        $id      = $this->seedBackup();
        $results = $this->race($store, [['op' => 'create'], ['op' => 'restore', 'backup_id' => $id, 'delay' => 0.5]]);

        self::assertSame('won', $results[0]['outcome'], $this->describe($results));
        self::assertSame('locked', $results[1]['outcome'], $this->describe($results));
        self::assertSame([], $this->history('restore_start'), 'the refused restore wrote nothing');
        $this->assertLockFree($store);
    }

    #[DataProvider('stores')]
    public function testTwoRestoresAtOnceOnlyOneRuns(string $store): void
    {
        $id      = $this->seedBackup();
        $results = $this->race($store, [['op' => 'restore', 'backup_id' => $id], ['op' => 'restore', 'backup_id' => $id]]);

        self::assertSame(['locked' => 1, 'won' => 1], $this->outcomes($results), $this->describe($results));
        self::assertCount(1, $this->history('restore_start'));
        self::assertCount(1, $this->history('restore_complete'));
        $this->assertLockFree($store);
    }

    #[DataProvider('stores')]
    public function testABackupNeverStartsWhileARestoreRuns(string $store): void
    {
        $id      = $this->seedBackup();
        $results = $this->race($store, [['op' => 'restore', 'backup_id' => $id], ['op' => 'create', 'delay' => 0.5]]);

        self::assertSame('won', $results[0]['outcome'], $this->describe($results));
        self::assertSame('locked', $results[1]['outcome'], $this->describe($results));
        self::assertCount(1, $this->archives(), 'only the seeded backup exists: nothing was taken mid-restore');
    }

    #[DataProvider('stores')]
    public function testClearingTheRestoreStatusWaitsForTheRunningRestore(string $store): void
    {
        $id      = $this->seedBackup();
        $results = $this->race($store, [['op' => 'restore', 'backup_id' => $id], ['op' => 'clear_restore', 'delay' => 0.5]]);

        self::assertSame('won', $results[0]['outcome'], $this->describe($results));
        self::assertSame('locked', $results[1]['outcome'], $this->describe($results));
    }

    #[DataProvider('stores')]
    public function testTwoSetupRunsAtOnceRunTheStepOnce(string $store): void
    {
        $results = $this->race($store, [['op' => 'setup'], ['op' => 'setup']]);

        self::assertSame(['setup_locked' => 1, 'won' => 1], $this->outcomes($results), $this->describe($results));
        $log = (string) @file_get_contents($this->root . '/setup/steps.log');
        self::assertSame(1, substr_count($log, ' start'), $log);
        self::assertSame(1, substr_count($log, ' end'), $log);
    }

    /**
     * Audit UT2-1: one run fell back to the local file (the shared store was down), the other reached the store a
     * moment later. With the local file always taken first, they still exclude each other.
     */
    public function testAFallenBackSetupRunAndAStoreSetupRunExcludeEachOther(): void
    {
        $results = $this->race('flock_store', [
            ['op' => 'setup', 'store' => 'failing', 'fallback' => true],
            ['op' => 'setup', 'store' => 'flock_store', 'fallback' => true, 'delay' => 0.3],
        ]);

        self::assertSame(['setup_locked' => 1, 'won' => 1], $this->outcomes($results), $this->describe($results));
        $log = (string) @file_get_contents($this->root . '/setup/steps.log');
        self::assertSame(1, substr_count($log, ' start'), $log);
    }

    /**
     * A holder that dies (worker OOM, SIGKILL) never blocks the next operation: flock is freed by the kernel, a
     * FlockStore likewise.
     */
    #[DataProvider('stores')]
    public function testAKilledHolderFreesTheLock(string $store): void
    {
        $job = $this->job($store, ['op' => 'hold', 'ttl' => 2.0], 0);
        touch($this->root . '/barrier');
        $process = new Process([PHP_BINARY, self::CHILD, $job]);
        $process->setTimeout(self::CHILD_TIMEOUT);
        $process->start();
        $deadline = microtime(true) + 20;
        while (!is_file($this->root . '/result-0.json.held') && microtime(true) < $deadline && $process->isRunning()) {
            usleep(20_000);
        }
        self::assertFileExists($this->root . '/result-0.json.held', $process->getErrorOutput() . $process->getOutput());

        try {
            $this->lock($store, 2.0)->acquire();
            self::fail('The lock must be held while the holder lives.');
        } catch (BackupAlreadyRunningException) {
        }

        $process->signal(9);
        $process->wait();
        if (str_starts_with($store, 'pdo:')) {
            // A database store row outlives the process: it is free once its TTL passed on the DATABASE clock.
            $this->waitForDatabaseExpiry($store, 2.0);
        }

        $this->lock($store, 2.0)->acquire()->release();
        $this->addToAssertionCount(1);
    }

    /**
     * A TTL shorter than the backup is kept alive by the heartbeat refresh: a racer that arrives after the TTL is
     * still refused.
     */
    #[DataProvider('expiringStores')]
    public function testTheHeartbeatKeepsAShortTtlAliveDuringALongBackup(string $store): void
    {
        $results = $this->race($store, [['op' => 'create', 'ttl' => 3.0, 'dump_seconds' => 6], ['op' => 'create', 'ttl' => 3.0, 'delay' => 4.0]]);

        self::assertSame('won', $results[0]['outcome'], $this->describe($results));
        self::assertSame('locked', $results[1]['outcome'], $this->describe($results));
        self::assertCount(1, $this->archives());
    }

    /**
     * 1.44+ (LH-PURGE-HOOKS): two retention runs at once under an instance hold delete nothing; the loser never ran.
     */
    #[DataProvider('stores')]
    public function testTwoRetentionRunsUnderAHoldDeleteNothing(string $store): void
    {
        $seeded = [$this->seedBackup(), $this->seedBackup()];
        touch($this->root . '/hold');
        $results = $this->race($store, [['op' => 'create', 'retention' => true], ['op' => 'create', 'retention' => true, 'delay' => 0.5]]);

        self::assertSame(['locked' => 1, 'won' => 1], $this->outcomes($results), $this->describe($results));
        self::assertCount(3, $this->archives(), 'both seeded backups and the new one are kept');
        foreach ($seeded as $id) {
            self::assertNotSame([], array_filter($this->archives(), static fn (string $f): bool => str_contains($f, $id)), $id . ' was deleted under a hold');
        }
        self::assertSame([], $this->history('delete'));
        self::assertCount(1, $this->asks(), 'asked once, by the run that held the lock');
        $this->assertLockFree($store);
    }

    /**
     * 1.44+: the hold is placed while a backup runs (before its retention). The retention asks inside the same
     * operation lock, after the backup, so it sees the hold: nothing is deleted. A cached or early answer would delete.
     */
    #[DataProvider('stores')]
    public function testAHoldPlacedDuringARunIsSeenByItsRetention(string $store): void
    {
        $this->seedBackup();
        $this->seedBackup();
        $results = $this->race($store, [['op' => 'create', 'retention' => true], ['op' => 'set_hold', 'delay' => 0.5]]);

        self::assertSame(['won' => 2], $this->outcomes($results), $this->describe($results));
        self::assertLessThan($results[0]['end'], $results[1]['end'], 'the hold was placed before the backup finished');
        self::assertCount(3, $this->archives(), 'the retention saw the hold placed mid-run');
        $asks = $this->asks();
        self::assertCount(1, $asks);
        self::assertSame('held', $asks[0][1]);
        self::assertGreaterThan($results[1]['end'], $asks[0][0], 'asked after the hold, inside the run');

        // Lifted: the next run asks again and prunes as before.
        unlink($this->root . '/hold');
        $after = $this->race($store, [['op' => 'create', 'retention' => true]]);
        self::assertSame('won', $after[0]['outcome']);
        self::assertCount(1, $this->archives());
    }

    /**
     * 1.44+: a manual delete racing a retention run under a hold: the delete waits for nothing and deletes nothing
     * (refused, or locked out while the backup runs); every seeded backup stays.
     */
    #[DataProvider('stores')]
    public function testDeletesRacingARetentionRunUnderAHoldDeleteNothing(string $store): void
    {
        $seeded = [$this->seedBackup(), $this->seedBackup()];
        touch($this->root . '/hold');
        $results = $this->race($store, [
            ['op' => 'create', 'retention' => true],
            ['op' => 'delete', 'backup_id' => $seeded[0], 'delay' => 0.5],
            ['op' => 'delete', 'backup_id' => $seeded[1], 'delay' => 3.0],
        ]);

        self::assertSame('won', $results[0]['outcome'], $this->describe($results));
        self::assertSame('locked', $results[1]['outcome'], $this->describe($results));
        self::assertSame('refused', $results[2]['outcome'], $this->describe($results));
        self::assertCount(3, $this->archives());
        self::assertSame([], $this->history('delete'));
        $this->assertLockFree($store);
    }

    /**
     * @return list<array{float, string}> time and answer of every hook call
     */
    private function asks(): array
    {
        $asks = [];
        foreach (explode("\n", trim((string) @file_get_contents($this->root . '/asks.log'))) as $line) {
            if ($line !== '') {
                $parts  = explode(' ', $line);
                $asks[] = [(float) $parts[1], $parts[2]];
            }
        }

        return $asks;
    }

    /**
     * @param list<array<string, mixed>> $jobs
     *
     * @return list<array{outcome: string, start: float, end: float, id: ?string, error: ?string}>
     */
    private function race(string $store, array $jobs): array
    {
        $processes = [];
        foreach ($jobs as $i => $overrides) {
            $process = new Process([PHP_BINARY, self::CHILD, $this->job($store, $overrides, $i)]);
            $process->setTimeout(self::CHILD_TIMEOUT);
            $process->start();
            $processes[] = $process;
        }
        // Let both load the autoloader and build their services, then release them together.
        usleep(800_000);
        touch($this->root . '/barrier');

        $results = [];
        foreach ($processes as $i => $process) {
            $process->wait();
            $file = $this->root . '/result-' . $i . '.json';
            self::assertFileExists($file, 'racer ' . $i . ' died: ' . $process->getErrorOutput() . $process->getOutput());
            /** @var array{outcome: string, start: float, end: float, id: ?string, error: ?string} $result */
            $result    = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
            $results[] = $result;
        }

        foreach ($results as $result) {
            self::assertNotSame('error', $result['outcome'], (string) $result['error']);
        }

        return $results;
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function job(string $store, array $overrides, int $index): string
    {
        $job = [
            'store'        => str_starts_with($store, 'pdo:') ? 'pdo' : $store,
            'key'          => $this->key,
            'lock_dir'     => $this->root . '/locks',
            'ttl'          => 60.0,
            'project_dir'  => $this->root . '/project',
            'storage_dir'  => $this->root . '/storage',
            'history'      => $this->root . '/history.jsonl',
            'progress'     => $this->root . '/restore-progress.json',
            'barrier'      => $this->root . '/barrier',
            'result'       => $this->root . '/result-' . $index . '.json',
            'dump_seconds' => 2,
            'delay'        => 0.0,
            'setup_dir'    => $this->root . '/setup',
            'setup_log'    => $this->root . '/setup/steps.log',
            'hold_file'    => $this->root . '/hold',
            'asks_log'     => $this->root . '/asks.log',
        ] + $this->pdoJob($store) + [];
        $job  = $overrides + $job;
        $file = $this->root . '/job-' . $index . '.json';
        file_put_contents($file, json_encode($job, JSON_THROW_ON_ERROR));

        return $file;
    }

    /**
     * @return array{pdo_dsn?: string, pdo_user?: string, pdo_password?: string}
     */
    private function pdoJob(string $store): array
    {
        if (!str_starts_with($store, 'pdo:')) {
            return [];
        }
        $value = getenv(substr($store, 4));
        if (!is_string($value) || $value === '') {
            self::markTestSkipped(substr($store, 4) . ' is not set (CI job "Databases (lock-store races)").');
        }
        $parts = explode('|', $value, 3);
        $job   = ['pdo_dsn' => $parts[0], 'pdo_user' => $parts[1] ?? '', 'pdo_password' => $parts[2] ?? ''];
        try {
            (new PdoStore(self::pdo($job), ['db_table' => self::PDO_TABLE]))->createTable();
        } catch (Throwable) {
            // Already created by an earlier test.
        }

        return $job;
    }

    private function lock(string $store, float $ttl): BackupOperationLock
    {
        $factory = match (true) {
            $store === 'flock'       => null,
            $store === 'flock_store' => new LockFactory(new FlockStore($this->root . '/locks')),
            default                  => new LockFactory(new PdoStore(self::pdo($this->pdoJob($store)), ['db_table' => self::PDO_TABLE])),
        };

        return new BackupOperationLock($this->root . '/locks', $factory, $this->key, $ttl);
    }

    /**
     * @param array{pdo_dsn?: string, pdo_user?: string, pdo_password?: string} $job
     */
    public static function pdo(array $job): PDO
    {
        $pdo = new PDO((string) ($job['pdo_dsn'] ?? ''), $job['pdo_user'] ?? null, $job['pdo_password'] ?? null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        // A hang fails fast instead of holding the machine.
        $dsn = (string) ($job['pdo_dsn'] ?? '');
        $pdo->exec(match (true) {
            str_starts_with($dsn, 'pgsql:')  => "SET lock_timeout = '5s'",
            str_starts_with($dsn, 'sqlite:') => 'PRAGMA busy_timeout = 5000',
            default                          => 'SET SESSION innodb_lock_wait_timeout = 5',
        });

        return $pdo;
    }

    /**
     * Waits until the killed holder's row is expired by the database's own clock (the one PdoStore compares with),
     * never longer than the TTL allows. symfony/lock 7.4.26+ rounds the stored expiry UP to the next whole second
     * (integer column), so a row saved with a TTL of 2 s expires anywhere in (2 s, 3 s] after the acquire: a fixed PHP
     * sleep of 2.5 s lost that race about half the time.
     *
     * Asserts the row exists and its remaining lifetime is within TTL + 1 s (a wrong, longer TTL would fail here
     * instead of hiding behind a generous wait).
     */
    private function waitForDatabaseExpiry(string $store, float $ttl): void
    {
        $job = $this->pdoJob($store);
        $pdo = self::pdo($job);
        $now = match ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) {
            'pgsql'  => 'CAST(EXTRACT(epoch FROM statement_timestamp()) AS DOUBLE PRECISION)',
            'sqlite' => "(julianday('now') - 2440587.5) * 86400.0",
            default  => 'UNIX_TIMESTAMP() + MICROSECOND(NOW(6)) / 1e6',
        };
        $stmt = $pdo->prepare('SELECT key_expiration - (' . $now . ') FROM ' . self::PDO_TABLE . ' WHERE key_id = :id');
        $stmt->execute(['id' => hash('sha256', $this->key)]);
        $remaining = $stmt->fetchColumn();
        self::assertNotFalse($remaining, 'The killed holder left no lock row.');
        self::assertLessThanOrEqual($ttl + 1.0, (float) $remaining, 'The lock row outlives its TTL (rounded up to the next second).');

        $deadline = microtime(true) + $ttl + 5.0;
        while ((float) $remaining > 0.0) {
            self::assertLessThan($deadline, microtime(true), 'The killed holder\'s lock row never expired on the database clock.');
            usleep(min(200_000, max(10_000, (int) ((float) $remaining * 1_000_000))));
            $stmt->execute(['id' => hash('sha256', $this->key)]);
            $remaining = $stmt->fetchColumn();
        }
    }

    private function assertLockFree(string $store): void
    {
        $this->lock($store, 60.0)->acquire()->release();
        $this->addToAssertionCount(1);
    }

    private function seedBackup(): string
    {
        $archiver = new BackupArchiver(
            projectDir: $this->root . '/project',
            storageDir: $this->root . '/storage',
            includePaths: ['config'],
            excludePatterns: [],
            databaseDumpCommand: "echo '-- seed dump'",
            processTimeoutSeconds: 60,
        );

        return $archiver->create('seed')->getId();
    }

    /**
     * @return list<string>
     */
    private function archives(): array
    {
        return array_values(array_filter(glob($this->root . '/storage/*') ?: [], static fn (string $f): bool => !str_contains($f, '/.') && (str_ends_with($f, '.tar.gz') || str_ends_with($f, '.zip') || str_ends_with($f, '.sql.gz'))));
    }

    /**
     * @return list<string>
     */
    private function history(string $action): array
    {
        $rows = (new FilesystemBackupHistoryStorage($this->root . '/history.jsonl'))->list(100);

        return array_values(array_map(static fn (BackupHistoryEntry $r): string => $r->getAction(), array_filter($rows, static fn (BackupHistoryEntry $r): bool => $r->getAction() === $action)));
    }

    /**
     * @param list<array{outcome: string}> $results
     *
     * @return array<string, int>
     */
    private function outcomes(array $results): array
    {
        $counts = array_count_values(array_column($results, 'outcome'));
        ksort($counts);

        return $counts;
    }

    /**
     * @param list<array<string, mixed>> $results
     */
    private function describe(array $results): string
    {
        try {
            return json_encode($results, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return (string) count($results);
        }
    }
}
