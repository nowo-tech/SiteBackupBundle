<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Database;

use function fclose;
use function fopen;
use function fread;
use function in_array;
use function is_array;
use function ltrim;
use function preg_match;
use function str_replace;
use function strcspn;
use function strlen;
use function strpos;
use function substr;

/**
 * Counts the rows of every table in a `mysqldump` / `mariadb-dump` file (1.42+): the table statistics of the dump's
 * own snapshot (`--single-transaction`), so rows written while the backup runs never show up as drill differences.
 *
 * Streaming, constant memory (1 MiB reads): a table is a `CREATE TABLE` at a line start, a row is a top-level tuple of
 * an `INSERT [IGNORE] INTO` / `REPLACE INTO` statement (extended or not, with or without a column list). Quoted strings
 * (backslash escapes and doubled quotes) are skipped; `DELIMITER` blocks (triggers, routines, events) are ignored.
 *
 * Line breaks between tuples are allowed (mariadb-dump 11.x writes one tuple per line); a truncated statement still
 * fails on the next statement's first letters. Anything that does not look like dump output (an `INSERT` it cannot
 * read, a truncated statement, text between two tuples) makes {@see self::count()} return null: the caller then keeps the 1.29 statistics. No state between calls.
 */
final class DumpRowCounter
{
    private const CHUNK = 1_048_576;

    /** Longest line start read to recognise a statement (a column list included). */
    private const HEAD_MAX = 65_536;

    private const CREATE = '/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?(?:`((?:[^`]|``)+)`|([A-Za-z0-9_$]+))/i';

    private const INSERT = '/^(?:INSERT(?:\s+(?:LOW_PRIORITY|DELAYED|HIGH_PRIORITY|IGNORE))*|REPLACE(?:\s+(?:LOW_PRIORITY|DELAYED))*)\s+INTO\s+(?:`((?:[^`]|``)+)`|([A-Za-z0-9_$]+))\s*(?:\((?:[^()`\']|`(?:[^`]|``)*`)*\)\s*)?VALUES\s*/i';

    private const MODE_HEAD = 0;

    private const MODE_SKIP = 1;

    private const MODE_VALUES = 2;

    /** {@see self::values()}: the buffer ended inside the statement. */
    private const MORE = -1;

    /** {@see self::values()}: not dump output. */
    private const INVALID = -2;

    /**
     * @return array<string, int>|null table => rows (tables without rows included), or null when the file cannot be
     *                                 read as a dump
     */
    public static function count(string $file): ?array
    {
        $handle = @fopen($file, 'r');
        if ($handle === false) {
            return null;
        }

        try {
            return self::scan($handle);
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param resource $handle
     *
     * @return array<string, int>|null
     */
    private static function scan($handle): ?array
    {
        $rows      = [];
        $mode      = self::MODE_HEAD;
        $head      = '';
        $table     = '';
        $depth     = 0;
        $inString  = false;
        $escaped   = false;
        $quoteSeen = false;
        $delimited = false;

        while (($chunk = fread($handle, self::CHUNK)) !== false && $chunk !== '') {
            $length = strlen($chunk);
            $i      = 0;
            while ($i < $length) {
                if ($mode === self::MODE_SKIP) {
                    $newline = strpos($chunk, "\n", $i);
                    if ($newline === false) {
                        $i = $length;
                        continue;
                    }
                    $i    = $newline + 1;
                    $mode = self::MODE_HEAD;
                    $head = '';
                    continue;
                }

                if ($mode === self::MODE_HEAD) {
                    $take = strcspn($chunk, "\n", $i);
                    $head .= substr($chunk, $i, $take);
                    $i += $take;
                    $complete = $i < $length;
                    if (!$complete && strlen($head) < self::HEAD_MAX) {
                        continue;
                    }
                    $line = self::line($head, $rows, $delimited);
                    if ($line === false) {
                        return null;
                    }
                    if ($line === null) {
                        $mode = self::MODE_SKIP;
                        continue;
                    }
                    // An INSERT: re-read its values from where the header ends.
                    [$table, $offset] = $line;
                    $values           = substr($head, $offset);
                    $head             = '';
                    $mode             = self::MODE_VALUES;
                    $depth            = 0;
                    $inString         = $escaped = $quoteSeen = false;
                    $stop             = self::values($values, 0, $rows, $table, $depth, $inString, $escaped, $quoteSeen);
                    if ($stop === self::INVALID) {
                        return null;
                    }
                    if ($stop !== self::MORE) {
                        $mode = self::MODE_SKIP;
                    }
                    continue;
                }

                $stop = self::values($chunk, $i, $rows, $table, $depth, $inString, $escaped, $quoteSeen);
                if ($stop === self::INVALID) {
                    return null;
                }
                // At the closing `;` the rest of the line is skipped; else the statement goes on in the next chunk.
                $mode = $stop === self::MORE ? self::MODE_VALUES : self::MODE_SKIP;
                $i    = $stop === self::MORE ? $length : $stop;
            }
        }

        if ($mode === self::MODE_VALUES) {
            return null;
        }
        if ($mode === self::MODE_HEAD && $head !== '') {
            // The last line has no newline.
            $line = self::line($head, $rows, $delimited);
            if ($line === false || (is_array($line) && self::values(substr($head, $line[1]), 0, $rows, $line[0], $depth, $inString, $escaped, $quoteSeen) < 0)) {
                return null;
            }
        }

        return $rows;
    }

    /**
     * Reads one line start.
     *
     * @param array<string, int> $rows
     *
     * @return array{0: string, 1: int}|false|null [table, end of the INSERT header] for an INSERT, null for any other
     *                                             line, false for an INSERT it cannot read
     */
    private static function line(string $head, array &$rows, bool &$delimited): array|false|null
    {
        $trimmed = ltrim($head, " \t\r");
        if (preg_match('/^DELIMITER\s+(\S+)/i', $trimmed, $m) === 1) {
            $delimited = $m[1] !== ';';

            return null;
        }
        if ($delimited) {
            return null;
        }
        if (preg_match('/^(?:\/\*!\d+\s+)?SET\b.*NO_BACKSLASH_ESCAPES/i', $trimmed) === 1) {
            // Quotes are then doubled and a backslash is data: not read (the 1.29 statistics are kept).
            return false;
        }
        if (preg_match(self::CREATE, $trimmed, $m) === 1) {
            $name = self::name($m);
            $rows[$name] ??= 0;

            return null;
        }
        if (preg_match('/^(?:INSERT|REPLACE)\b/i', $trimmed) !== 1) {
            return null;
        }
        if (preg_match(self::INSERT, $trimmed, $m) !== 1) {
            return false;
        }
        $name = self::name($m);
        $rows[$name] ??= 0;

        return [$name, strlen($head) - strlen($trimmed) + strlen($m[0])];
    }

    /**
     * @param array<int|string, string> $m
     */
    private static function name(array $m): string
    {
        return ($m[1] ?? '') !== '' ? str_replace('``', '`', $m[1]) : (string) ($m[2] ?? '');
    }

    /**
     * Counts the top-level tuples of an INSERT from $from on. Returns the position just after the closing `;`,
     * {@see self::MORE} when the buffer ends inside the statement, {@see self::INVALID} on anything unexpected.
     *
     * @param array<string, int> $rows
     */
    private static function values(string $buffer, int $from, array &$rows, string $table, int &$depth, bool &$inString, bool &$escaped, bool &$quoteSeen): int
    {
        $length = strlen($buffer);
        $i      = $from;
        while ($i < $length) {
            if ($escaped) {
                $escaped = false;
                ++$i;
                continue;
            }
            if ($quoteSeen) {
                // A quote inside a string: doubled (`''`) = an escaped quote, else the end of the string.
                $quoteSeen = false;
                if ($buffer[$i] === "'") {
                    ++$i;
                    continue;
                }
                $inString = false;
            }
            if ($inString) {
                $i += strcspn($buffer, "\\'", $i);
                if ($i >= $length) {
                    break;
                }
                if ($buffer[$i] === '\\') {
                    $escaped = true;
                } else {
                    $quoteSeen = true;
                }
                ++$i;
                continue;
            }
            if ($depth > 0) {
                $i += strcspn($buffer, "'();\n", $i);
                if ($i >= $length) {
                    break;
                }
                $char = $buffer[$i];
                ++$i;
                if ($char === "'") {
                    $inString = true;
                } elseif ($char === '(') {
                    ++$depth;
                } elseif ($char === ')') {
                    --$depth;
                } else {
                    return self::INVALID;
                }
                continue;
            }
            $char = $buffer[$i];
            ++$i;
            if ($char === '(') {
                $depth = 1;
                ++$rows[$table];
            } elseif ($char === ';') {
                return $i;
            } elseif (!in_array($char, [',', ' ', "\t", "\r", "\n"], true)) {
                // ZJD-M3: mariadb-dump 11.x writes one tuple per line (`VALUES\n(1,'a'),\n(2,'b');`).
                return self::INVALID;
            }
        }

        return self::MORE;
    }
}
