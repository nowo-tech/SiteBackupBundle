<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Drill;

use InvalidArgumentException;
use Nowo\SiteBackupBundle\Database\DumpRowCounter;

use function array_key_exists;
use function array_keys;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function ksort;
use function sort;

/**
 * Table statistics of the dump's own snapshot (1.42+, Beacon/DEVOPS after the first production remote drill): hot
 * tables written while the backup runs (logs, queues, telemetry) no longer make a clean drill fail.
 *
 * The 1.29 statistics (`table_stats`: COUNT(*) + CHECKSUM TABLE on the live database right after the dump) are read
 * outside the dump's `--single-transaction` snapshot, and MySQL / MariaDB cannot share a snapshot between two
 * sessions. So, with `recordTableStats`:
 * - the archiver reads the statistics before AND after the dump; a table whose rows or checksum changed in between
 *   was written during the backup ("unstable"): its live checksum is not the snapshot's and is not compared;
 * - the rows of every table are counted in the dump file itself ({@see DumpRowCounter}):
 *   the snapshot's exact row counts, compared with the restored schema for every table.
 *
 * Stored in the archive meta as `table_stats_snapshot` = {version: 1, rows: {table: n}, unstable: [table…]}, next to
 * the unchanged `table_stats` (older bundles keep reading it as before). Archives without it (before 1.42, or when the
 * dump could not be read) are compared exactly as in 1.41.
 */
final class SnapshotTableStats
{
    public const META_KEY = 'table_stats_snapshot';

    public const VERSION = 1;

    /**
     * Builds the snapshot statistics, or null when they cannot be trusted: no dump row counts, or a table present
     * before and after the dump (so in its snapshot) missing from the dump (the file was not read as a dump).
     *
     * ZJD-M1: a table nobody wrote during the backup (same live statistics before and after the dump) keeps its live
     * row count even when the dump counts other rows (a filter in the dump options, a dumper bug): it is listed in
     * `dump_differs` (a backup warning) and the drill compares it with the live statistics, so it fails as in 1.41.
     *
     * @param array<string, array{rows: int, checksum: ?string}> $before statistics read before the dump (table rules applied)
     * @param array<string, array{rows: int, checksum: ?string}> $after statistics read after the dump (table rules applied)
     * @param array<string, int>|null $dumpRows rows counted in the dump (table rules applied)
     *
     * @return array{version: int, rows: array<string, int>, unstable: list<string>, dump_differs: list<string>}|null
     */
    public static function build(array $before, array $after, ?array $dumpRows): ?array
    {
        if ($dumpRows === null) {
            return null;
        }
        foreach (array_keys($before) as $table) {
            if (isset($after[$table]) && !array_key_exists($table, $dumpRows)) {
                return null;
            }
        }

        $unstable = [];
        $differs  = [];
        foreach ([...array_keys($before), ...array_keys($after), ...array_keys($dumpRows)] as $table) {
            $table = (string) $table;
            if (in_array($table, $unstable, true) || in_array($table, $differs, true)) {
                continue;
            }
            if (!isset($before[$table], $after[$table], $dumpRows[$table]) || $before[$table] !== $after[$table]) {
                $unstable[] = $table;
            } elseif ($after[$table]['rows'] !== $dumpRows[$table]) {
                // Nobody wrote it, yet the dump holds other rows: keep the live count (the drill then fails on it).
                $differs[]        = $table;
                $dumpRows[$table] = $after[$table]['rows'];
            }
        }
        sort($unstable);
        sort($differs);
        ksort($dumpRows);

        return ['version' => self::VERSION, 'rows' => $dumpRows, 'unstable' => $unstable, 'dump_differs' => $differs];
    }

    /**
     * The statistics a drill compares with, from an archive's metadata.
     *
     * @param array<string, mixed> $meta
     *
     * @throws InvalidArgumentException when the archive has no table statistics ({@see RestoreDrill::NO_TABLE_STATS})
     *
     * `stats` holds, for the tables written during the backup, the snapshot's rows (no checksum); for every other
     * table, the live statistics (rows and checksum)
     *
     * @return array{stats: array<string, array{rows: int, checksum: ?string}>, unstable: list<string>, in_snapshot: bool}
     */
    public static function expected(array $meta): array
    {
        $live     = RestoreDrill::expectedStats($meta);
        $snapshot = self::read($meta[self::META_KEY] ?? null);
        if ($snapshot === null) {
            return ['stats' => $live, 'unstable' => [], 'in_snapshot' => false];
        }

        $stats = [];
        foreach ($snapshot['rows'] as $table => $rows) {
            // ZJD-M1: only a table written during the backup is compared with the dump's own count.
            $stats[$table] = in_array((string) $table, $snapshot['unstable'], true)
                ? ['rows' => $rows, 'checksum' => null]
                : ($live[$table] ?? ['rows' => $rows, 'checksum' => null]);
        }

        return ['stats' => $stats, 'unstable' => $snapshot['unstable'], 'in_snapshot' => true];
    }

    /**
     * @return array{rows: array<string, int>, unstable: list<string>}|null null when absent or malformed (the 1.41
     *                                                                      comparison is used then)
     */
    private static function read(mixed $raw): ?array
    {
        if (!is_array($raw) || ($raw['version'] ?? null) !== self::VERSION || !is_array($raw['rows'] ?? null) || !is_array($raw['unstable'] ?? null)) {
            return null;
        }
        $rows = [];
        foreach ($raw['rows'] as $table => $count) {
            if (!is_int($count) || $count < 0) {
                return null;
            }
            $rows[(string) $table] = $count;
        }
        $unstable = [];
        foreach ($raw['unstable'] as $table) {
            if (!is_string($table)) {
                return null;
            }
            $unstable[] = $table;
        }

        return ['rows' => $rows, 'unstable' => $unstable];
    }
}
