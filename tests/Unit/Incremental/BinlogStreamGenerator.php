<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Unit\Incremental;

use function count;
use function file_put_contents;
use function implode;
use function intdiv;
use function sprintf;
use function str_repeat;

/**
 * Generated captures for the complexity guards and the equivalence fixtures (1.41.1): raw v4 binary logs whose events
 * all have the same size, and the decoded stream mysqlbinlog would print for them (a transaction of row events, a
 * dropped other-schema query and a kept multi-line query, in turn).
 */
final class BinlogStreamGenerator
{
    public const EVENT_SIZE = 40;

    /**
     * Writes one raw log per entry of $eventsPerFile (that many events after the format description) and their decoded
     * stream.
     *
     * @param list<int> $eventsPerFile
     *
     * @return array{0: list<string>, 1: string} raw log paths, decoded stream path
     */
    public static function write(string $dir, string $name, array $eventsPerFile, int $from = 0): array
    {
        $paths   = [];
        $decoded = ["DELIMITER /*!*/;\n"];
        $global  = 0;
        foreach ($eventsPerFile as $f => $count) {
            $path = $dir . '/' . $name . '.raw' . $f;
            FakeBinlog::write($path, self::ends($count));
            $paths[]   = $path;
            $decoded[] = FakeBinlog::start(4);
            for ($k = 1; $k <= $count; ++$k) {
                $at = self::start($k);
                if ($f === 0 && $k <= $from) {
                    continue;
                }
                $decoded[] = self::event($at, $at + self::EVENT_SIZE, $global++);
            }
            $decoded[] = "# End of log file\n";
            if ($f < count($eventsPerFile) - 1) {
                $decoded[] = "ROLLBACK /* added by mysqlbinlog */ /*!*/;\n";
            }
        }
        $decoded[] = "SET @@SESSION.GTID_NEXT= 'AUTOMATIC' /* added by mysqlbinlog */ /*!*/;\nDELIMITER ;\n";
        $stream    = $dir . '/' . $name . '.decoded';
        file_put_contents($stream, implode('', $decoded));

        return [$paths, $stream];
    }

    /**
     * The start of event $k (1-based, after the format description) of a generated log.
     */
    public static function start(int $k): int
    {
        return 127 + ($k - 1) * self::EVENT_SIZE;
    }

    /**
     * @return list<int>
     */
    public static function ends(int $count): array
    {
        $ends = [127];
        for ($k = 1; $k <= $count; ++$k) {
            $ends[] = self::start($k) + self::EVENT_SIZE;
        }

        return $ends;
    }

    /**
     * The header time of the $n-th generated event (one second every ten events).
     */
    public static function time(int $n): string
    {
        $seconds = intdiv($n, 10);

        return sprintf('261101 %2d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds, 60) % 60, $seconds % 60);
    }

    /**
     * A query whose statement spans $lines lines (a multi-line string literal).
     */
    public static function longQuery(int $at, int $end, int $lines, string $time = '261101  0:30:00'): string
    {
        return FakeBinlog::event($at, $end, "Query\tthread_id=7", "use `app`/*!*/;\nALTER TABLE notes COMMENT='" . str_repeat("line of a long note\n", $lines) . "'\n/*!*/;\n", $time);
    }

    private static function event(int $at, int $end, int $n): string
    {
        $time = self::time($n);

        return match ($n % 6) {
            0       => FakeBinlog::event($at, $end, "Query\tthread_id=1", "use `app`/*!*/;\nBEGIN\n/*!*/;\n", $time),
            1       => FakeBinlog::event($at, $end, 'Table_map: `app`.`pitr` mapped to number 1', '', $time),
            2       => FakeBinlog::event($at, $end, 'Write_rows: table id 1 flags: STMT_END_F', "\nBINLOG '\nAPPROWS" . $n . "\n'/*!*/;\n### INSERT INTO `app`.`pitr`\n### SET\n###   @1=" . $n . "\n", $time),
            3       => FakeBinlog::event($at, $end, 'Xid = ' . $n, "COMMIT/*!*/;\n", $time),
            4       => FakeBinlog::event($at, $end, "Query\tthread_id=2", "use `other`/*!*/;\nCREATE TABLE o" . $n . " (c INT)\n/*!*/;\n", $time),
            default => FakeBinlog::event($at, $end, "Query\tthread_id=3", "use `app`/*!*/;\nALTER TABLE t COMMENT='first\nsecond " . $n . "'\n/*!*/;\n", $time),
        };
    }
}
