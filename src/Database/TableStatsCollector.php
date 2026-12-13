<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Database;

use InvalidArgumentException;
use Nowo\SiteBackupBundle\Drill\SnapshotTableStats;
use Nowo\SiteBackupBundle\Exception\DumpFailedException;
use Nowo\SiteBackupBundle\Process\ProcessDeadline;
use Nowo\SiteBackupBundle\Settings\SiteBackupConfigProviderInterface;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

use function array_map;
use function count;
use function explode;
use function implode;
use function max;
use function preg_match;
use function rtrim;
use function sprintf;
use function str_replace;
use function strrpos;
use function substr;

/**
 * Row counts and `CHECKSUM TABLE` values of every base table (1.29+), for restore drills.
 *
 * Recorded right after the dump (`BackupOptions::$recordTableStats`) and again on the drill's throwaway schema.
 * Both are full scans: on a busy database, rows written between the dump and the count would show up as differences.
 * 1.42+: the archiver also reads them before the dump and counts the rows in the dump itself, so the drill compares
 * with the dump's snapshot ({@see SnapshotTableStats}).
 *
 * `CHECKSUM TABLE` takes a read lock on each table while it reads it: writes to that table wait until it is done.
 * ZFF-L3 (1.39+): every query runs with `SET SESSION lock_wait_timeout` (backup.drill.stats_lock_wait_timeout, 5 s by
 * default), so a table held by a long transaction or a DDL makes the statistics fail fast instead of queueing every
 * later write behind a lock request that waits up to the server default (one year).
 */
final class TableStatsCollector
{
    /** Seconds a statistics query waits for a table lock (ZFF-L3). */
    public const DEFAULT_LOCK_WAIT_TIMEOUT = 5;

    /**
     * Code of the {@see DumpFailedException} thrown when a table stayed locked longer than the lock wait (MySQL error
     * 1205): the archiver then keeps the dump and drops the statistics with a warning (1.40, ZFF-v-I4).
     */
    public const LOCK_WAIT_TIMEOUT_CODE = 1205;

    private const NAME = '/^[A-Za-z0-9_$]{1,64}$/';

    public function __construct(
        private readonly ?string $databaseUrl,
        private readonly string $clientBinary = 'mysql',
        private readonly bool $skipSslVerifyServerCert = false,
        private readonly int $timeoutSeconds = 600,
        private readonly int $lockWaitTimeoutSeconds = self::DEFAULT_LOCK_WAIT_TIMEOUT,
        private readonly ?SiteBackupConfigProviderInterface $settings = null,
    ) {
    }

    /**
     * @param string|null $schema another schema on the same server (the drill's); null = the configured database
     *
     * @return array<string, array{rows: int, checksum: ?string}> table => stats, sorted by name
     */
    public function collect(?string $schema = null): array
    {
        $tables = [];
        foreach ($this->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME", $schema) as $line) {
            if (preg_match(self::NAME, $line) === 1) {
                $tables[] = $line;
            }
        }
        if ($tables === []) {
            return [];
        }

        $stats = [];
        $count = implode(' UNION ALL ', array_map(static fn (string $t): string => sprintf("SELECT '%s', COUNT(*) FROM `%s`", $t, str_replace('`', '', $t)), $tables));
        foreach ($this->query($count, $schema) as $line) {
            $cells = explode("\t", $line);
            if (count($cells) === 2) {
                $stats[$cells[0]] = ['rows' => (int) $cells[1], 'checksum' => null];
            }
        }

        $checksum = 'CHECKSUM TABLE ' . implode(', ', array_map(static fn (string $t): string => '`' . $t . '`', $tables));
        foreach ($this->query($checksum, $schema) as $line) {
            $cells = explode("\t", $line);
            if (count($cells) !== 2) {
                continue;
            }
            $dot   = strrpos($cells[0], '.');
            $table = $dot === false ? $cells[0] : substr($cells[0], $dot + 1);
            if (isset($stats[$table])) {
                $stats[$table]['checksum'] = $cells[1] === 'NULL' ? null : $cells[1];
            }
        }

        return $stats;
    }

    /**
     * Number of base tables in a schema (1.42+, the drill's import progress). One `information_schema` query, no
     * table lock.
     *
     * @param string|null $schema another schema on the same server (the drill's); null = the configured database
     *
     * @throws DumpFailedException
     */
    public function tableCount(?string $schema = null): int
    {
        return (int) ($this->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'", $schema)[0] ?? 0);
    }

    /**
     * @return list<string> output lines
     */
    private function query(string $sql, ?string $schema): array
    {
        try {
            $spec = MysqlDumpCommandFactory::clientFromDatabaseUrl((string) $this->databaseUrl, $this->skipSslVerifyServerCert, $this->clientBinary, ['--init-command=' . sprintf('SET SESSION lock_wait_timeout=%d', $this->lockWait()), '--batch', '--skip-column-names', '--execute=' . $sql], $schema);
        } catch (InvalidArgumentException $e) {
            throw new DumpFailedException('Table statistics: ' . $e->getMessage(), 0, $e);
        }

        $process = new Process($spec['command'], null, $spec['env']);
        try {
            ProcessDeadline::run($process, $this->timeout());
        } catch (ProcessTimedOutException) {
            throw new DumpFailedException('Table statistics timed out.');
        }
        if (!$process->isSuccessful()) {
            $error = $process->getErrorOutput();
            if (preg_match('/\bERROR 1205\b|Lock wait timeout exceeded/i', $error) === 1) {
                throw new DumpFailedException(sprintf('Table statistics: a table stayed locked for more than %d seconds (a long transaction or a schema change on it). Retry later or raise backup.drill.stats_lock_wait_timeout.', $this->lockWait()), self::LOCK_WAIT_TIMEOUT_CODE);
            }
            throw new DumpFailedException('Table statistics failed: ' . DumpImporter::safeError($error));
        }

        $output = rtrim($process->getOutput(), "\n");

        return $output === '' ? [] : explode("\n", $output);
    }

    /**
     * 1.40 (REQ-RUNTIME-004): the runtime `process_timeout` when the settings port is wired, else the constructor value.
     */
    private function timeout(): int
    {
        return $this->settings?->current()->processTimeout() ?? $this->timeoutSeconds;
    }

    /**
     * 1.40: the runtime `backup.drill.stats_lock_wait_timeout` when the settings port is wired (clamped by
     * SiteBackupConfig), else the constructor value (at least 1).
     */
    private function lockWait(): int
    {
        return $this->settings?->current()->statsLockWaitTimeout() ?? max(1, $this->lockWaitTimeoutSeconds);
    }
}
