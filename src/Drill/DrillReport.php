<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Drill;

/**
 * Result of a {@see RestoreDrill} (1.29+). Table names and numbers only, no row data.
 *
 * 1.42+: `tolerated` lists the differences of tables matched by `backup.drill.tolerate_tables` / `--tolerate-table`
 * (warnings: they do not fail the drill); `written_during_backup` lists the tables written while the backup ran
 * (their checksum is not compared, their rows are compared with the dump's snapshot); `stats_in_snapshot` tells
 * whether the archive carries the snapshot statistics ({@see SnapshotTableStats}) or only the 1.29 ones.
 */
final readonly class DrillReport
{
    /**
     * @param list<array{table: string, expected_rows: ?int, actual_rows: ?int, expected_checksum: ?string, actual_checksum: ?string}> $mismatches
     * @param list<array{table: string, expected_rows: ?int, actual_rows: ?int, expected_checksum: ?string, actual_checksum: ?string}> $tolerated 1.42+
     * @param list<string> $writtenDuringBackup 1.42+
     * @param bool $statsInSnapshot 1.42+
     */
    public function __construct(
        public bool $passed,
        public int $tablesChecked,
        public array $mismatches,
        public float $durationSeconds,
        public array $tolerated = [],
        public array $writtenDuringBackup = [],
        public bool $statsInSnapshot = false,
    ) {
    }

    /**
     * @return array{passed: bool, tables_checked: int, mismatches: list<array{table: string, expected_rows: ?int, actual_rows: ?int, expected_checksum: ?string, actual_checksum: ?string}>, duration_seconds: float, tolerated: list<array{table: string, expected_rows: ?int, actual_rows: ?int, expected_checksum: ?string, actual_checksum: ?string}>, written_during_backup: list<string>, stats_in_snapshot: bool}
     */
    public function toArray(): array
    {
        return [
            'passed'                => $this->passed,
            'tables_checked'        => $this->tablesChecked,
            'mismatches'            => $this->mismatches,
            'duration_seconds'      => $this->durationSeconds,
            'tolerated'             => $this->tolerated,
            'written_during_backup' => $this->writtenDuringBackup,
            'stats_in_snapshot'     => $this->statsInSnapshot,
        ];
    }
}
