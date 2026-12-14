<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Drill;

use InvalidArgumentException;
use Nowo\SiteBackupBundle\Backup\BackupArchiver;
use Nowo\SiteBackupBundle\Backup\PrivateTempDirectory;
use Nowo\SiteBackupBundle\Database\DumpImporter;
use Nowo\SiteBackupBundle\Database\TableStatsCollector;
use Nowo\SiteBackupBundle\Exception\DumpFailedException;
use Nowo\SiteBackupBundle\Model\ArchivePassword;
use Nowo\SiteBackupBundle\Model\BackupArtifact;
use SensitiveParameter;
use Symfony\Component\Filesystem\Filesystem;

use function abs;
use function array_keys;
use function array_unique;
use function array_values;
use function count;
use function fnmatch;
use function hrtime;
use function is_array;
use function is_file;
use function is_int;
use function is_string;
use function preg_match;
use function round;
use function sort;
use function sprintf;
use function strtolower;

/**
 * Restore drill (1.29+, Beacon Q-B8): loads a backup's dump into a throwaway schema, compares row counts and
 * `CHECKSUM TABLE` values with the `table_stats` recorded at backup time, and always drops the schema it created.
 *
 * The schema must not exist (it is created, never reused) and must differ from the live database. EO-M3: dumps that
 * select or create databases are refused, the client runs with `--one-database`, and `backup.drill.database_url`
 * lets the drill connect as an account granted only on the throwaway schema.
 *
 * EO-R1: that restricted account is REQUIRED to drill an imported (foreign) archive: with the live account, a dump
 * that writes to `live_db`.`table` would still reach production (the pre-scan is best effort).
 *
 * 1.42+: archives with snapshot statistics ({@see SnapshotTableStats}) are compared with the dump's own snapshot, so
 * tables written during the backup no longer fail a clean drill; `backup.drill.tolerate_tables` (and
 * `--tolerate-table`) turn the differences of matching tables into warnings ({@see DrillReport::$tolerated}). A
 * {@see DrillProgressInterface} passed as `$tick` is told the phases.
 *
 * Worker mode: no state between calls (the patterns are configuration; progress belongs to one call).
 */
final class RestoreDrill
{
    /** Seconds between two table counts of the drill schema while the import runs (progress only). */
    public const IMPORT_POLL_SECONDS = 5;

    /** A `tolerate_tables` pattern: a table name with `fnmatch()` wildcards (`*`, `?`, `[...]`). */
    public const TOLERATE_PATTERN = '/^[A-Za-z0-9_$*?\[\]!-]{1,128}$/';

    /** 1.39+: names every way to record the statistics (CLI flag, bundle default, BackupOptions of a scheduled plan). */
    public const NO_TABLE_STATS = 'This backup has no table statistics, so it cannot be drilled: create it with `nowo:site-backup:create --record-table-stats`, with backup.drill.record_table_stats: true (the default of the create command and the panel), or, for a scheduled backup plan, with its "record table statistics" setting (BackupOptions recordTableStats: true).';

    /**
     * @param list<string> $tolerateTables 1.42+: `backup.drill.tolerate_tables` patterns
     * @param int $importPollSeconds @internal seconds between two progress counts of the drill schema
     *
     * @throws InvalidArgumentException when a pattern is invalid
     */
    public function __construct(
        private readonly BackupArchiver $archiver,
        private readonly DumpImporter $importer,
        private readonly TableStatsCollector $collector,
        private readonly ?string $workDir = null,
        private readonly Filesystem $filesystem = new Filesystem(),
        private readonly ?DumpImporter $liveImporter = null,
        private readonly bool $restrictedAccount = false,
        private readonly array $tolerateTables = [],
        private readonly int $importPollSeconds = self::IMPORT_POLL_SECONDS,
    ) {
        self::assertTolerated($tolerateTables);
    }

    /**
     * Refuses a `tolerate_tables` pattern that is not a table name with wildcards (1.42+).
     *
     * @param array<mixed> $patterns
     *
     * @throws InvalidArgumentException
     */
    public static function assertTolerated(array $patterns): void
    {
        foreach ($patterns as $pattern) {
            if (!is_string($pattern) || preg_match(self::TOLERATE_PATTERN, $pattern) !== 1) {
                throw new InvalidArgumentException('Tolerated tables are table names with fnmatch() wildcards: [A-Za-z0-9_$*?[]!-]{1,128}.');
            }
            if (preg_match('/^[*?]+$/', $pattern) === 1) {
                // ZJD-L1: a pattern of wildcards only would turn every difference into a warning.
                throw new InvalidArgumentException(sprintf('The tolerated table pattern "%s" matches every table: name the tables (e.g. http_log_*).', $pattern));
            }
        }
    }

    /**
     * @param int $rowTolerance accepted absolute row-count difference per table (checksums are then not compared)
     * @param (callable(): void)|DrillProgressInterface|null $tick 1.42+: a {@see DrillProgressInterface} is told the phases
     * @param list<string> $tolerateTables 1.42+: more patterns, added to `backup.drill.tolerate_tables`
     *
     * @throws InvalidArgumentException when the schema name is unsafe or the archive has no table statistics
     */
    public function run(BackupArtifact $artifact, string $schema, #[SensitiveParameter] ?ArchivePassword $password = null, int $rowTolerance = 0, ?callable $tick = null, array $tolerateTables = []): DrillReport
    {
        self::assertTolerated($tolerateTables);
        $this->assertSchema($schema);
        if (!$this->restrictedAccount && isset($artifact->getMeta()['imported_from'])) {
            throw new InvalidArgumentException('Drilling an imported archive needs backup.drill.database_url (an account granted only on the drill schema): with the live account a hostile dump could write to the live database.');
        }
        if ($this->importer->skipsBinlog() && isset($artifact->getMeta()['imported_from'])) {
            // 1.43 (ZJJ-2): the grant skip_binlog needs (SESSION_VARIABLES_ADMIN) widens what a hostile dump can do.
            throw new InvalidArgumentException('backup.drill.skip_binlog is refused for imported archives: its grant (SESSION_VARIABLES_ADMIN) widens what a foreign dump could do. Drill imported archives without it (see docs/SECURITY.md).');
        }
        $expected = SnapshotTableStats::expected($artifact->getMeta());

        $started = hrtime(true);
        $work    = PrivateTempDirectory::create('nowo-site-backup-drill-', $this->workDir);

        try {
            if ($tick instanceof DrillProgressInterface) {
                $tick->progress(DrillProgressInterface::DECRYPT);
            }
            $this->archiver->extractTo($artifact, $work, $tick, $password);

            return $this->drillDump($work . '/database/dump.sql', $expected['stats'], $schema, $rowTolerance, $tick, $started, $tolerateTables, $expected['unstable'], $expected['in_snapshot']);
        } finally {
            $this->filesystem->remove($work);
        }
    }

    /**
     * Refuses an unsafe drill schema name, or the live database (1.41+: also used by the remote drill before it
     * downloads anything).
     *
     * @throws InvalidArgumentException
     */
    public function assertSchema(string $schema): void
    {
        $live = ($this->liveImporter ?? $this->importer)->databaseName();
        if (preg_match('/^[A-Za-z0-9_]{1,64}$/', $schema) !== 1 || strtolower($schema) === strtolower($live)) {
            throw new InvalidArgumentException('The drill schema must match [A-Za-z0-9_]{1,64} and differ from the live database.');
        }
    }

    /**
     * Whether the drill runs on the dedicated `backup.drill.database_url` account (1.41+).
     */
    public function usesRestrictedAccount(): bool
    {
        return $this->restrictedAccount;
    }

    /**
     * Loads an extracted dump into the throwaway schema, collects its statistics and always drops the schema it
     * created (1.41+: public). The caller removes the dump.
     *
     * @param array<string, array{rows: int, checksum: ?string}> $expected {@see self::expectedStats()} or the `stats` of {@see SnapshotTableStats::expected()}
     * @param (callable(): void)|DrillProgressInterface|null $tick
     * @param float|int|null $startedNs hrtime(true) when the drill started
     * @param list<string> $tolerateTables 1.42+: more patterns, added to `backup.drill.tolerate_tables`
     * @param list<string> $writtenDuringBackup 1.42+: the `unstable` tables of {@see SnapshotTableStats::expected()}
     * @param bool $statsInSnapshot 1.42+: $expected comes from the dump's snapshot
     *
     * @throws InvalidArgumentException when there is no dump
     */
    public function drillDump(string $dump, array $expected, string $schema, int $rowTolerance = 0, ?callable $tick = null, int|float|null $startedNs = null, array $tolerateTables = [], array $writtenDuringBackup = [], bool $statsInSnapshot = false): DrillReport
    {
        if (!is_file($dump)) {
            throw new InvalidArgumentException('The backup holds no database dump.');
        }

        $created = false;
        try {
            $this->createSchema($schema);
            $created = true;

            return $this->importAndCompare($dump, $expected, $schema, $rowTolerance, $tick, $startedNs, $tolerateTables, $writtenDuringBackup, $statsInSnapshot);
        } finally {
            if ($created) {
                $this->dropSchema($schema);
            }
        }
    }

    /**
     * Imports a dump into a schema the caller created ({@see self::createSchema()}) and compares the statistics
     * (1.41+: the remote drill creates the schema before it spends an approval token, ZGF-L4). The caller drops it.
     *
     * @param array<string, array{rows: int, checksum: ?string}> $expected
     * @param (callable(): void)|DrillProgressInterface|null $tick
     * @param float|int|null $startedNs hrtime(true) when the drill started
     * @param list<string> $tolerateTables 1.42+: more patterns, added to `backup.drill.tolerate_tables`
     * @param list<string> $writtenDuringBackup 1.42+: reported as is (tables written while the backup ran)
     * @param bool $statsInSnapshot 1.42+: reported as is
     *
     * @throws InvalidArgumentException when there is no dump or a pattern is invalid
     */
    public function importAndCompare(string $dump, array $expected, string $schema, int $rowTolerance = 0, ?callable $tick = null, int|float|null $startedNs = null, array $tolerateTables = [], array $writtenDuringBackup = [], bool $statsInSnapshot = false): DrillReport
    {
        $started = $startedNs ?? hrtime(true);
        self::assertTolerated($tolerateTables);
        if (!is_file($dump)) {
            throw new InvalidArgumentException('The backup holds no database dump.');
        }
        $progress = $tick instanceof DrillProgressInterface ? $tick : null;
        $total    = count($expected);
        $progress?->progress(DrillProgressInterface::IMPORT, 0, $total);
        $this->importer->importInto($dump, $schema, $progress instanceof DrillProgressInterface ? $this->importPoller($progress, $schema, $total) : $tick);
        if ($progress instanceof DrillProgressInterface) {
            $progress->progress(DrillProgressInterface::IMPORT, $this->tableCount($schema) ?? $total, $total);
            $progress->progress(DrillProgressInterface::COMPARE, 0, $total);
        }

        $failures  = [];
        $tolerated = [];
        $patterns  = [...$this->tolerateTables, ...$tolerateTables];
        foreach (self::compare($expected, $this->collector->collect($schema), $rowTolerance) as $mismatch) {
            // ZJD-L1: a table missing from the restore is never tolerated.
            if ($mismatch['actual_rows'] !== null && $this->matchesAny($mismatch['table'], $patterns)) {
                $tolerated[] = $mismatch;
            } else {
                $failures[] = $mismatch;
            }
        }
        $progress?->progress(DrillProgressInterface::COMPARE, $total, $total);

        return new DrillReport($failures === [], $total, $failures, round((hrtime(true) - $started) / 1e9, 3), $tolerated, array_values($writtenDuringBackup), $statsInSnapshot);
    }

    /**
     * Heartbeat of the import that also reports how many tables the drill schema holds, at most every
     * {@see self::IMPORT_POLL_SECONDS} (one `information_schema` query; a failure only skips that report).
     *
     * @return callable(): void
     */
    private function importPoller(DrillProgressInterface $progress, string $schema, int $total): callable
    {
        $last = hrtime(true);

        return function () use ($progress, $schema, $total, &$last): void {
            $progress();
            if (hrtime(true) - $last < $this->importPollSeconds * 1_000_000_000) {
                return;
            }
            $last  = hrtime(true);
            $count = $this->tableCount($schema);
            if ($count !== null) {
                $progress->progress(DrillProgressInterface::IMPORT, $count, $total);
            }
        };
    }

    private function tableCount(string $schema): ?int
    {
        try {
            return $this->collector->tableCount($schema);
        } catch (DumpFailedException) {
            return null;
        }
    }

    /**
     * @param list<string> $patterns
     */
    private function matchesAny(string $table, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (fnmatch($pattern, $table)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 1.43: whether the drill sessions run with `sql_log_bin = 0` (`backup.drill.skip_binlog`).
     */
    public function skipsBinlog(): bool
    {
        return $this->importer->skipsBinlog();
    }

    /**
     * Creates the throwaway schema on the drill account; it must not exist (1.41+).
     */
    public function createSchema(string $schema): void
    {
        $this->importer->createSchema($schema);
    }

    /**
     * Drops the throwaway schema on the drill account (1.41+).
     */
    public function dropSchema(string $schema): void
    {
        $this->importer->dropSchema($schema);
    }

    /**
     * @param array<string, array{rows: int, checksum: ?string}> $expected
     * @param array<string, array{rows: int, checksum: ?string}> $actual
     *
     * @return list<array{table: string, expected_rows: ?int, actual_rows: ?int, expected_checksum: ?string, actual_checksum: ?string}>
     */
    public static function compare(array $expected, array $actual, int $rowTolerance = 0): array
    {
        $tables = array_unique([...array_keys($expected), ...array_keys($actual)]);
        sort($tables);

        $mismatches = [];
        foreach ($tables as $table) {
            $e  = $expected[$table] ?? null;
            $a  = $actual[$table] ?? null;
            $ok = $e !== null && $a !== null && abs($e['rows'] - $a['rows']) <= $rowTolerance
                && ($rowTolerance > 0 || $e['checksum'] === null || $e['checksum'] === $a['checksum']);
            if (!$ok) {
                $mismatches[] = [
                    'table'             => (string) $table,
                    'expected_rows'     => $e['rows'] ?? null,
                    'actual_rows'       => $a['rows'] ?? null,
                    'expected_checksum' => $e['checksum'] ?? null,
                    'actual_checksum'   => $a['checksum'] ?? null,
                ];
            }
        }

        return $mismatches;
    }

    /**
     * The table statistics recorded at backup time, from an archive's metadata (1.41+: public, for the remote drill).
     *
     * @param array<string, mixed> $meta
     *
     * @throws InvalidArgumentException when there are none ({@see self::NO_TABLE_STATS})
     *
     * @return array<string, array{rows: int, checksum: ?string}>
     */
    public static function expectedStats(array $meta): array
    {
        $raw = $meta['table_stats'] ?? null;
        if (!is_array($raw) || $raw === []) {
            throw new InvalidArgumentException(self::NO_TABLE_STATS);
        }

        $stats = [];
        foreach ($raw as $table => $row) {
            if (is_string($table) && is_array($row) && is_int($row['rows'] ?? null)) {
                $stats[$table] = ['rows' => $row['rows'], 'checksum' => is_string($row['checksum'] ?? null) ? $row['checksum'] : null];
            }
        }

        return $stats;
    }
}
