<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Database;

use function array_pop;
use function explode;
use function preg_match;
use function preg_replace;
use function rtrim;
use function str_ends_with;
use function substr;

/**
 * The filter of drill imports (1.42+, ZJD-M2; 1.42.1): the `sed -E` script the dump is streamed through
 * ({@see self::sedScript()}) and its PHP twin ({@see self::feed()}), used by the EO-M3 / EO-R1 scan, so the scan sees
 * exactly the lines the client receives. Every pattern is POSIX ERE that PCRE reads the same way (byte-wise,
 * `LC_ALL=C`); letters are matched case-insensitively with bracket pairs (`[Ss][Ee][Tt]`), never with a sed flag.
 *
 * In this order:
 * 1. `SET @@GLOBAL.GTID_PURGED = …` (mysqldump with GTIDs on, including the `/*!80000 '+'*\/` form) and
 *    `SET GLOBAL gtid_slave_pos = …` (mariadb-dump `--gtid --master-data=1`) are always dropped: a drill never touches
 *    the server's global GTID state. The GTID set may span several lines; the statement is dropped up to the first
 *    line ending with `;` (a one-line statement first, then a range, as sed reads them).
 * 2. `SET [@@][SESSION.|LOCAL.]SQL_LOG_BIN = …` lines are dropped (no `SESSION_VARIABLES_ADMIN` needed), unless the
 *    drill keeps them (`backup.drill.skip_binlog`, 1.42.1): then the dump's own `SET @@SESSION.SQL_LOG_BIN= 0;`
 *    reaches the server, as in 1.41.
 * 3. `DEFINER=<user>@<host>` clauses are removed on lines starting with a versioned comment or with `CREATE` /
 *    `ALTER` (ZJD-L5); row data is never rewritten.
 *
 * Stateless (FrankenPHP worker mode): the state of a scan (the GTID range) is a value the caller holds
 * ({@see self::start()}) and passes to {@see self::feed()}.
 *
 * @internal
 */
final class DrillDumpFilter
{
    /** `SET [@@][SESSION.|LOCAL.]SQL_LOG_BIN =` / `SET SESSION|LOCAL SQL_LOG_BIN =`, any case. */
    public const SQL_LOG_BIN_LINE = '^[[:space:]]*[Ss][Ee][Tt][[:space:]]+(@@(([Ss][Ee][Ss][Ss][Ii][Oo][Nn]|[Ll][Oo][Cc][Aa][Ll])\\.)?|([Ss][Ee][Ss][Ss][Ii][Oo][Nn]|[Ll][Oo][Cc][Aa][Ll])[[:space:]]+)?[Ss][Qq][Ll]_[Ll][Oo][Gg]_[Bb][Ii][Nn][[:space:]]*:?=';

    /** `SET @@GLOBAL.GTID_PURGED =` / `SET GLOBAL gtid_slave_pos =` (and the other spellings), any case. */
    public const GTID_LINE = '^[[:space:]]*[Ss][Ee][Tt][[:space:]]+(@@[Gg][Ll][Oo][Bb][Aa][Ll]\\.|[Gg][Ll][Oo][Bb][Aa][Ll][[:space:]]+)([Gg][Tt][Ii][Dd]_[Pp][Uu][Rr][Gg][Ee][Dd]|[Gg][Tt][Ii][Dd]_[Ss][Ll][Aa][Vv][Ee]_[Pp][Oo][Ss])[[:space:]]*:?=';

    /** The last line of a statement. */
    public const STATEMENT_END = ';[[:space:]]*$';

    public const DEFINER_LINE = '^[[:space:]]*(\\/\\*!|CREATE[[:space:]]|ALTER[[:space:]])';

    public const DEFINER = "DEFINER[[:space:]]*=[[:space:]]*(`([^`]|``)*`|'([^']|'')*'|[A-Za-z0-9_.%$-]+)[[:space:]]*@[[:space:]]*(`([^`]|``)*`|'([^']|'')*'|[A-Za-z0-9_.%$:-]+)";

    private const GTID_COMMANDS = '/' . self::GTID_LINE . '.*' . self::STATEMENT_END . '/d;/' . self::GTID_LINE . '/,/' . self::STATEMENT_END . '/d;';

    private const DEFINER_COMMAND = '/' . self::DEFINER_LINE . '/s/' . self::DEFINER . '//g';

    /** The sed script (default: `SQL_LOG_BIN` lines dropped). */
    public const SED_SCRIPT = self::GTID_COMMANDS . '/' . self::SQL_LOG_BIN_LINE . '/d;' . self::DEFINER_COMMAND;

    /** The sed script with `backup.drill.skip_binlog` (the dump's `SQL_LOG_BIN` lines kept). */
    public const SED_SCRIPT_KEEP_SQL_LOG_BIN = self::GTID_COMMANDS . self::DEFINER_COMMAND;

    /** Whitespace as `[[:space:]]` reads it in the C locale. */
    private const SPACE = " \t\n\r\v\f";

    public static function sedScript(bool $keepSqlLogBin = false): string
    {
        return $keepSqlLogBin ? self::SED_SCRIPT_KEEP_SQL_LOG_BIN : self::SED_SCRIPT;
    }

    /**
     * The state at the start of a file: `inGtid` = inside a multi-line GTID statement (sed's range is active),
     * `gtidLine` = the current line belongs to a GTID statement (dropped), `startsGtid` = it starts like one, `last` =
     * its last non-blank byte so far.
     *
     * @return array{inGtid: bool, gtidLine: bool, startsGtid: bool, last: string}
     */
    public static function start(): array
    {
        return ['inGtid' => false, 'gtidLine' => false, 'startsGtid' => false, 'last' => ''];
    }

    /**
     * Feeds one piece of the dump (a whole line, or a part of a long line read with fgets()). For a piece at the start
     * of a line, returns that piece as sed passes it to the client ('' for a dropped line); otherwise null.
     *
     * @param array{inGtid: bool, gtidLine: bool, startsGtid: bool, last: string} $state updated
     */
    public static function feed(array &$state, string $piece, bool $atLineStart, bool $keepSqlLogBin = false): ?string
    {
        $result = null;
        if ($atLineStart) {
            $state['last']       = '';
            $state['startsGtid'] = preg_match('/' . self::GTID_LINE . '/', $piece) === 1;
            $state['gtidLine']   = $state['inGtid'] || $state['startsGtid'];
            $result              = self::lineStart($piece, $state['gtidLine'], $keepSqlLogBin);
        }

        $trimmed = rtrim($piece, self::SPACE);
        if ($trimmed !== '') {
            $state['last'] = substr($trimmed, -1);
        }
        if ($state['gtidLine'] && str_ends_with($piece, "\n")) {
            $ends = $state['last'] === ';';
            // sed: a one-line GTID statement is deleted by the first command, before the range is evaluated, so it
            // neither starts nor ends a range (inside a range, the range goes on). Otherwise a GTID line outside a
            // range starts one, and the range ends on its first line ending with `;` (that line included).
            if (!$state['startsGtid'] || !$ends) {
                $state['inGtid'] = !$state['inGtid'] || !$ends;
            }
        }

        return $result;
    }

    /**
     * Filters whole lines (each ending with "\n", except maybe the last), as `sed -E` with {@see self::sedScript()}.
     */
    public static function filter(string $text, bool $keepSqlLogBin = false): string
    {
        $state = self::start();
        $out   = '';
        $lines = explode("\n", $text);
        $last  = array_pop($lines);
        foreach ($lines as $line) {
            $out .= (string) self::feed($state, $line . "\n", true, $keepSqlLogBin);
        }
        if ($last !== '') {
            $out .= (string) self::feed($state, $last, true, $keepSqlLogBin);
        }

        return $out;
    }

    private static function lineStart(string $piece, bool $gtidLine, bool $keepSqlLogBin): string
    {
        if ($gtidLine) {
            return '';
        }
        if (!$keepSqlLogBin && preg_match('/' . self::SQL_LOG_BIN_LINE . '/', $piece) === 1) {
            return '';
        }
        if (preg_match('/' . self::DEFINER_LINE . '/', $piece) !== 1) {
            return $piece;
        }

        return (string) preg_replace('/' . self::DEFINER . '/', '', $piece);
    }
}
