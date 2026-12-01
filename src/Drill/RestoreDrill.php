<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Drill;

use InvalidArgumentException;
use Nowo\SiteBackupBundle\Backup\BackupArchiver;
use Nowo\SiteBackupBundle\Backup\PrivateTempDirectory;
use Nowo\SiteBackupBundle\Database\DumpImporter;
use Nowo\SiteBackupBundle\Database\TableStatsCollector;
use Nowo\SiteBackupBundle\Model\ArchivePassword;
use Nowo\SiteBackupBundle\Model\BackupArtifact;
use SensitiveParameter;
use Symfony\Component\Filesystem\Filesystem;

use function abs;
use function array_keys;
use function array_unique;
use function count;
use function hrtime;
use function is_array;
use function is_file;
use function is_int;
use function is_string;
use function preg_match;
use function round;
use function sort;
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
 */
final class RestoreDrill
{
    /** 1.39+: names every way to record the statistics (CLI flag, bundle default, BackupOptions of a scheduled plan). */
    public const NO_TABLE_STATS = 'This backup has no table statistics, so it cannot be drilled: create it with `nowo:site-backup:create --record-table-stats`, with backup.drill.record_table_stats: true (the default of the create command and the panel), or, for a scheduled backup plan, with its "record table statistics" setting (BackupOptions recordTableStats: true).';

    public function __construct(
        private readonly BackupArchiver $archiver,
        private readonly DumpImporter $importer,
        private readonly TableStatsCollector $collector,
        private readonly ?string $workDir = null,
        private readonly Filesystem $filesystem = new Filesystem(),
        private readonly ?DumpImporter $liveImporter = null,
        private readonly bool $restrictedAccount = false,
    ) {
    }

    /**
     * @param int $rowTolerance accepted absolute row-count difference per table (checksums are then not compared)
     * @param (callable(): void)|null $tick
     *
     * @throws InvalidArgumentException when the schema name is unsafe or the archive has no table statistics
     */
    public function run(BackupArtifact $artifact, string $schema, #[SensitiveParameter] ?ArchivePassword $password = null, int $rowTolerance = 0, ?callable $tick = null): DrillReport
    {
        $this->assertSchema($schema);
        if (!$this->restrictedAccount && isset($artifact->getMeta()['imported_from'])) {
            throw new InvalidArgumentException('Drilling an imported archive needs backup.drill.database_url (an account granted only on the drill schema): with the live account a hostile dump could write to the live database.');
        }
        $expected = self::expectedStats($artifact->getMeta());

        $started = hrtime(true);
        $work    = PrivateTempDirectory::create('nowo-site-backup-drill-', $this->workDir);

        try {
            $this->archiver->extractTo($artifact, $work, $tick, $password);

            return $this->drillDump($work . '/database/dump.sql', $expected, $schema, $rowTolerance, $tick, $started);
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
     * @param array<string, array{rows: int, checksum: ?string}> $expected {@see self::expectedStats()}
     * @param (callable(): void)|null $tick
     * @param float|int|null $startedNs hrtime(true) when the drill started
     *
     * @throws InvalidArgumentException when there is no dump
     */
    public function drillDump(string $dump, array $expected, string $schema, int $rowTolerance = 0, ?callable $tick = null, int|float|null $startedNs = null): DrillReport
    {
        if (!is_file($dump)) {
            throw new InvalidArgumentException('The backup holds no database dump.');
        }

        $created = false;
        try {
            $this->createSchema($schema);
            $created = true;

            return $this->importAndCompare($dump, $expected, $schema, $rowTolerance, $tick, $startedNs);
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
     * @param (callable(): void)|null $tick
     * @param float|int|null $startedNs hrtime(true) when the drill started
     *
     * @throws InvalidArgumentException when there is no dump
     */
    public function importAndCompare(string $dump, array $expected, string $schema, int $rowTolerance = 0, ?callable $tick = null, int|float|null $startedNs = null): DrillReport
    {
        $started = $startedNs ?? hrtime(true);
        if (!is_file($dump)) {
            throw new InvalidArgumentException('The backup holds no database dump.');
        }
        $this->importer->importInto($dump, $schema, $tick);
        $mismatches = self::compare($expected, $this->collector->collect($schema), $rowTolerance);

        return new DrillReport($mismatches === [], count($expected), $mismatches, round((hrtime(true) - $started) / 1e9, 3));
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
