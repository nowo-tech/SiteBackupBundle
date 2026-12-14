<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Database;

use function array_pop;
use function explode;
use function preg_match;
use function preg_replace;
use function rtrim;
use function str_ends_with;
use function strlen;
use function substr;

/**
 * The filter of drill imports (1.42+, ZJD-M2; 1.43): the `sed -E` script the dump is streamed through
 * ({@see self::SED_SCRIPT}) and its PHP twin ({@see self::feed()}), used by the EO-M3 / EO-R1 scan and the statement
 * scan ({@see DrillStatementScanner}), so the scans see exactly the lines the client receives. Every pattern is POSIX
 * ERE that PCRE reads the same way (byte-wise, `LC_ALL=C`); letters are matched case-insensitively with bracket pairs
 * (`[Ss][Ee][Tt]`), never with a sed flag.
 *
 * Outside `DELIMITER ;;` … `DELIMITER ;` blocks (routine, trigger and event bodies, kept byte for byte: ZJJ-5), in this
 * order:
 * 1. Statements a drill never runs, dropped up to the first line ending with `;` (a one-line statement first, then a
 *    range, as sed reads them; the GTID set of mysqldump spans several lines):
 *    - `SET @@GLOBAL.GTID_PURGED = …` (mysqldump with GTIDs on, including the `/*!80000 '+'*\/` form) and
 *      `SET GLOBAL gtid_slave_pos = …` (mariadb-dump `--gtid --master-data=1`);
 *    - `CHANGE MASTER TO …` / `CHANGE REPLICATION SOURCE TO …` (`--master-data=1` / `--source-data=1`, ZJJ-3).
 * 2. `SET [@@][SESSION.|LOCAL.]SQL_LOG_BIN = …` lines and mysqldump's `SET @MYSQLDUMP_TEMP_LOG_BIN = …` (no
 *    `SESSION_VARIABLES_ADMIN` needed; with `backup.drill.skip_binlog` the session already runs with
 *    `sql_log_bin = 0`, ZJJ-4).
 *
 * Everywhere: `DEFINER=<user>@<host>` clauses are removed on lines starting with a versioned comment or with `CREATE` /
 * `ALTER` (ZJD-L5); row data is never rewritten.
 *
 * Stateless (FrankenPHP worker mode): the state of a scan is a value the caller holds ({@see self::start()}) and
 * passes to {@see self::feed()}.
 *
 * @internal
 */
final class DrillDumpFilter
{
    /** `SET [@@][SESSION.|LOCAL.]SQL_LOG_BIN =`, `SET SESSION|LOCAL SQL_LOG_BIN =`, `SET @MYSQLDUMP_TEMP_LOG_BIN =`, any case. */
    public const SQL_LOG_BIN_LINE = '^[[:space:]]*[Ss][Ee][Tt][[:space:]]+((@@(([Ss][Ee][Ss][Ss][Ii][Oo][Nn]|[Ll][Oo][Cc][Aa][Ll])\\.)?|([Ss][Ee][Ss][Ss][Ii][Oo][Nn]|[Ll][Oo][Cc][Aa][Ll])[[:space:]]+)?[Ss][Qq][Ll]_[Ll][Oo][Gg]_[Bb][Ii][Nn]|@[Mm][Yy][Ss][Qq][Ll][Dd][Uu][Mm][Pp]_[Tt][Ee][Mm][Pp]_[Ll][Oo][Gg]_[Bb][Ii][Nn])[[:space:]]*:?=';

    /** A statement the drill drops: global GTID state or replication source, any case. */
    public const DROP_STATEMENT = '^[[:space:]]*([Ss][Ee][Tt][[:space:]]+(@@[Gg][Ll][Oo][Bb][Aa][Ll]\\.|[Gg][Ll][Oo][Bb][Aa][Ll][[:space:]]+)([Gg][Tt][Ii][Dd]_[Pp][Uu][Rr][Gg][Ee][Dd]|[Gg][Tt][Ii][Dd]_[Ss][Ll][Aa][Vv][Ee]_[Pp][Oo][Ss])[[:space:]]*:?=|[Cc][Hh][Aa][Nn][Gg][Ee][[:space:]]+([Mm][Aa][Ss][Tt][Ee][Rr]|[Rr][Ee][Pp][Ll][Ii][Cc][Aa][Tt][Ii][Oo][Nn][[:space:]]+[Ss][Oo][Uu][Rr][Cc][Ee])([^A-Za-z0-9_$]|$))';

    /** The last line of a statement. */
    public const STATEMENT_END = ';[[:space:]]*$';

    /** `DELIMITER <anything but ;>`: a block of routine / trigger / event bodies starts. */
    public const DELIMITER_START = '^[[:space:]]*[Dd][Ee][Ll][Ii][Mm][Ii][Tt][Ee][Rr][[:space:]]+([^;[:space:]]|;[^[:space:]])';

    /** `DELIMITER ;`: the block ends. */
    public const DELIMITER_END = '^[[:space:]]*[Dd][Ee][Ll][Ii][Mm][Ii][Tt][Ee][Rr][[:space:]]+;[[:space:]]*$';

    public const DEFINER_LINE = '^[[:space:]]*(\\/\\*!|CREATE[[:space:]]|ALTER[[:space:]])';

    public const DEFINER = "DEFINER[[:space:]]*=[[:space:]]*(`([^`]|``)*`|'([^']|'')*'|[A-Za-z0-9_.%$-]+)[[:space:]]*@[[:space:]]*(`([^`]|``)*`|'([^']|'')*'|[A-Za-z0-9_.%$:-]+)";

    /** The sed script: line drops outside DELIMITER blocks, then DEFINER clauses everywhere. */
    public const SED_SCRIPT = '/' . self::DELIMITER_START . '/,/' . self::DELIMITER_END . '/!{/' . self::DROP_STATEMENT . '.*' . self::STATEMENT_END . '/d;/'
        . self::DROP_STATEMENT . '/,/' . self::STATEMENT_END . '/d;/' . self::SQL_LOG_BIN_LINE . '/d;};/' . self::DEFINER_LINE . '/s/' . self::DEFINER . '//g';

    /** Whitespace as `[[:space:]]` reads it in the C locale. */
    public const SPACE = " \t\n\r\v\f";

    /** `DELIMITER ;` without the end-of-line check (made on the whole line). */
    private const DELIMITER_END_PREFIX = '^[[:space:]]*[Dd][Ee][Ll][Ii][Mm][Ii][Tt][Ee][Rr][[:space:]]+;';

    /**
     * The state at the start of a file: `inDelimiter` / `inDrop` = sed's DELIMITER / drop range is active, `inBlock`
     * = the current line is in a DELIMITER block, `startsDrop` = it starts a dropped statement, `dropped` = it is
     * dropped, `delimiterEnd` = it is `DELIMITER ;` so far, `last` = its last non-blank byte so far.
     *
     * @return array{inDelimiter: bool, inDrop: bool, inBlock: bool, startsDrop: bool, dropped: bool, delimiterEnd: bool, last: string}
     */
    public static function start(): array
    {
        return ['inDelimiter' => false, 'inDrop' => false, 'inBlock' => false, 'startsDrop' => false, 'dropped' => false, 'delimiterEnd' => false, 'last' => ''];
    }

    /**
     * Feeds one piece of the dump (a whole line, or a part of a long line read with fgets()). For a piece at the start
     * of a line, returns that piece as sed passes it to the client ('' for a dropped line); otherwise null (the rest
     * of a dropped line is dropped too: `$state['dropped']`).
     *
     * @param array{inDelimiter: bool, inDrop: bool, inBlock: bool, startsDrop: bool, dropped: bool, delimiterEnd: bool, last: string} $state updated
     */
    public static function feed(array &$state, string $piece, bool $atLineStart): ?string
    {
        $result = null;
        if ($atLineStart) {
            $state['last']         = '';
            $state['delimiterEnd'] = false;
            if ($state['inDelimiter']) {
                // sed checks the end of a range from the line after its start.
                $state['inBlock'] = true;
                if (preg_match('/' . self::DELIMITER_END_PREFIX . '/', $piece, $m) === 1) {
                    $state['delimiterEnd'] = rtrim(substr($piece, strlen($m[0])), self::SPACE) === '';
                }
            } else {
                $state['inBlock']     = preg_match('/' . self::DELIMITER_START . '/', $piece) === 1;
                $state['inDelimiter'] = $state['inBlock'];
            }
            $state['startsDrop'] = !$state['inBlock'] && preg_match('/' . self::DROP_STATEMENT . '/', $piece) === 1;
            $state['dropped']    = !$state['inBlock'] && ($state['inDrop'] || $state['startsDrop'] || preg_match('/' . self::SQL_LOG_BIN_LINE . '/', $piece) === 1);
            $result              = $state['dropped'] ? '' : self::definers($piece);
        } elseif ($state['delimiterEnd']) {
            $state['delimiterEnd'] = rtrim($piece, self::SPACE) === '';
        }

        $trimmed = rtrim($piece, self::SPACE);
        if ($trimmed !== '') {
            $state['last'] = substr($trimmed, -1);
        }
        if (str_ends_with($piece, "\n")) {
            self::endOfLine($state);
        }

        return $result;
    }

    /**
     * Filters whole lines (each ending with "\n", except maybe the last), as `sed -E` with {@see self::SED_SCRIPT}.
     */
    public static function filter(string $text): string
    {
        $state = self::start();
        $out   = '';
        $lines = explode("\n", $text);
        $last  = array_pop($lines);
        foreach ($lines as $line) {
            $out .= (string) self::feed($state, $line . "\n", true);
        }
        if ($last !== '') {
            $out .= (string) self::feed($state, $last, true);
        }

        return $out;
    }

    /**
     * @param array{inDelimiter: bool, inDrop: bool, inBlock: bool, startsDrop: bool, dropped: bool, delimiterEnd: bool, last: string} $state
     */
    private static function endOfLine(array &$state): void
    {
        if ($state['inBlock']) {
            // The drop range is not evaluated inside a block (sed's `!{…}`); the block may end here.
            if ($state['delimiterEnd']) {
                $state['inDelimiter'] = false;
            }

            return;
        }
        if ($state['inDrop'] || $state['startsDrop']) {
            $ends = $state['last'] === ';';
            // sed: a one-line statement is deleted by the first command, before the range is evaluated, so it neither
            // starts nor ends a range (inside a range, the range goes on). Otherwise a statement line outside a range
            // starts one, and the range ends on its first line ending with `;` (that line included).
            if (!$state['startsDrop'] || !$ends) {
                $state['inDrop'] = !$state['inDrop'] || !$ends;
            }
        }
    }

    private static function definers(string $piece): string
    {
        if (preg_match('/' . self::DEFINER_LINE . '/', $piece) !== 1) {
            return $piece;
        }

        return (string) preg_replace('/' . self::DEFINER . '/', '', $piece);
    }
}
