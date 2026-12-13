<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Database;

use function preg_match;
use function preg_match_all;
use function preg_replace;
use function preg_replace_callback;
use function rtrim;
use function str_replace;
use function stripos;
use function strlen;
use function strpos;
use function strtoupper;
use function substr;

use const PREG_OFFSET_CAPTURE;

/**
 * 1.43 (audit ZJJ-2, ZJJ-3): the statement scan of drill imports, always on. It refuses a dump, before anything is
 * imported, when the statements the client would receive (the lines {@see DrillDumpFilter} passes, routine bodies
 * included) hold a statement a drill never runs and that the drill account's grants could let through:
 *
 * - `GTID_NEXT` (errant GTIDs), `binlog_format`, `SQL_LOG_BIN` (also as `` `name` `` or `"name"`);
 * - `PREPARE` / `EXECUTE` / `DEALLOCATE` (dynamic SQL hides any statement), `GLOBAL` (`SET GLOBAL`,
 *   `SET @@GLOBAL.`), `PERSIST` / `PERSIST_ONLY`, `PURGE` (binary logs), `BINLOG`, `RESET MASTER|BINARY|REPLICA|SLAVE`,
 *   `CHANGE MASTER|REPLICATION`, `START|STOP SLAVE|REPLICA|GROUP_REPLICATION`;
 * - a `sql_mode` change other than the forms dumps write (a string literal without `NO_BACKSLASH_ESCAPES` /
 *   `ANSI_QUOTES`, or the saved value), so the backslash escapes the scan reads stay those of the server. The drill
 *   import session also starts without `NO_BACKSLASH_ESCAPES` ({@see DumpImporter::DRILL_INIT_SQL_MODE}).
 *
 * mysqldump and mariadb-dump never write them outside the lines the filter drops. The scan is a small SQL lexer:
 * string literals and comments are not code (row data never causes a refusal), versioned comments (`/*!80000 … *\/`,
 * `/*M!100000 … *\/`) are code, comments separate words (`SET/**\/GLOBAL`). Lines are fed in pieces (fgets()); a
 * construct cut between two pieces is carried to the next one.
 *
 * Best effort, like the EO-M3 / EO-R1 scan: the drill account's grants stay the real limit.
 *
 * Stateless (FrankenPHP worker mode): the caller holds the state ({@see self::start()}).
 *
 * @internal
 */
final class DrillStatementScanner
{
    /** Statement keywords (quoted names are identifiers, not keywords). */
    private const KEYWORDS = '/\b(?:PREPARE|EXECUTE|DEALLOCATE|PURGE|GLOBAL|PERSIST|PERSIST_ONLY|BINLOG|RESET\s+(?:MASTER|BINARY|REPLICA|SLAVE)|CHANGE\s+(?:MASTER|REPLICATION)|(?:START|STOP)\s+(?:SLAVE|REPLICA|GROUP_REPLICATION))\b/i';

    /** System variable names (also quoted). */
    private const VARIABLES = '/\b(?:GTID_NEXT|BINLOG_FORMAT|SQL_LOG_BIN)\b/i';

    /** A `DELIMITER` line: the client command; only `;`, `;;`, `//`, `$$` are accepted (a quote would desync the scan). */
    private const DELIMITER = '/^\s*DELIMITER\b(?:[ \t]+(\S*))?/i';

    private const SAFE_DELIMITER = '/^(?:;|;;|\/\/|\$\$)$/';

    /** Client commands that change the delimiter (`\d`) are refused. */
    private const CLIENT_DELIMITER = '/^\s*\\\\d/';

    /** A backslash in code is a client command; only `\-` (mariadb-dump's sandbox line) is accepted. */
    private const CLIENT_COMMAND = '/\\\\(?!-)./s';

    /** Bytes of normalised code kept between two pieces (the longest keyword pair fits). */
    private const TAIL = 64;

    /** An unterminated construct this close to the end of a cut piece is carried to the next piece. */
    private const HOLD = 256;

    /** Larger carries are refused (a line of quotes, backslashes or dashes). */
    private const MAX_CARRY = 1 << 20;

    private const SQ = "'(?:[^'\\\\]++|\\\\[\\s\\S]|'')*+'";

    /** Group 1 = the name (kept in the variable stream). */
    private const BQ = '`((?:[^`]++|``)*+)`';

    /** Group 2 = the content (an identifier with ANSI_QUOTES: kept in the variable stream). */
    private const DQ = '"((?:[^"\\\\]++|\\\\[\s\S]|"")*+)"';

    private const BLOCK_COMMENT = '\/\*(?!M?!)(?:[^*]++|\*(?!\/))*+\*\/';

    /** `#` and `-- ` (MySQL: `--` then a space or a control character) up to the end of the line. */
    private const LINE_COMMENT = '#[^\n]*+\n|--(?:\n|[\x00-\x09\x0b-\x20][^\n]*+\n)';

    /** The opening of a versioned comment (its content is code). */
    private const VERSIONED = '\/\*M?!\d*';

    /** Code up to the first literal or comment that does not end in the piece. */
    private const CODE_RUN = '/\G(?:[^\'"`#\/-]++|' . self::SQ . '|' . self::DQ . '|' . self::BQ . '|' . self::BLOCK_COMMENT . '|' . self::LINE_COMMENT . '|-(?!-[\x00-\x20])|\/(?!\*)|' . self::VERSIONED . ')*+/';

    /** Literals and comments of a run of code, in lexical order. */
    private const CONSTRUCTS = '/' . self::BQ . '|' . self::DQ . '|' . self::SQ . '|' . self::BLOCK_COMMENT . '|' . self::LINE_COMMENT . '/';

    /** Versioned comment marks become blanks. */
    private const MARKS = '/' . self::VERSIONED . '|\*\//';

    /** Trailing bytes of a cut piece that may pair with the next piece (`''`, `\'`, `--`, `/*`, `*\/`). */
    private const CUT_TAIL = '\\\'"`/*#-';

    /** A sql_mode write (not a user variable such as @saved_sql_mode). */
    private const SQL_MODE = '/(?<![\w@$])(?:@@(?:SESSION\.|LOCAL\.)?)?sql_mode\b/i';

    /** The forms dumps write: `sql_mode = '<literal>'`, `= @saved_sql_mode`, `= @OLD_SQL_MODE`, and `= @@sql_mode` reads. */
    private const SQL_MODE_ALLOWED = '/\G(?:@@(?:SESSION\.|LOCAL\.)?)?sql_mode\s*(?::?=\s*(?:\'L\'|@saved_sql_mode\b|@old_sql_mode\b)(?=\s*(?:[,;]|$))|(?!\s*:?=))/i';

    /** The saved sql_mode user variables, written only from @@sql_mode. */
    private const SAVED_SQL_MODE = '/@(?:saved_sql_mode|old_sql_mode)\b(?!\s*:?=\s*@@(?:SESSION\.)?sql_mode\b)(?=\s*:?=)|\bINTO\s+@(?:saved_sql_mode|old_sql_mode)\b/i';

    /**
     * @return array{mode: string, carry: string, k: string, v: string}
     */
    public static function start(): array
    {
        return ['mode' => 'code', 'carry' => '', 'k' => '', 'v' => ''];
    }

    /**
     * The client commands at the start of a line (filtered): `\d` and unsafe `DELIMITER` values.
     *
     * @return string|null the refusal, or null
     */
    public static function lineStart(string $line): ?string
    {
        if (preg_match(self::CLIENT_DELIMITER, $line) === 1) {
            return 'the client command \\d';
        }
        if (preg_match(self::DELIMITER, $line, $m) === 1 && preg_match(self::SAFE_DELIMITER, $m[1] ?? '') !== 1) {
            return 'a DELIMITER other than ;, ;;, // or $$';
        }

        return null;
    }

    /**
     * Scans one piece the client receives. $endOfLine: the piece ends its line (nothing is carried).
     *
     * @param array{mode: string, carry: string, k: string, v: string} $state updated
     *
     * @return string|null the statement found (refusal), or null
     */
    public static function scan(array &$state, string $piece, bool $endOfLine): ?string
    {
        $chunk          = $state['carry'] . $piece;
        $state['carry'] = '';
        $hold           = '';
        if (!$endOfLine) {
            $kept  = rtrim($chunk, self::CUT_TAIL);
            $hold  = substr($chunk, strlen($kept));
            $chunk = $kept;
        }
        $n   = strlen($chunk);
        $pos = 0;
        while ($pos < $n) {
            if ($state['mode'] !== 'code') {
                $end = self::closing($state, $chunk, $pos);
                if ($end === null) {
                    break;
                }
                $pos           = $end;
                $state['mode'] = 'code';
            }

            if (preg_match(self::CODE_RUN, $chunk, $run, 0, $pos) !== 1) {
                // A PCRE limit (backtrack / JIT stack): refused rather than read wrongly.
                return 'a line the scan cannot read';
            }
            $stop  = $pos + strlen($run[0]);
            $found = self::code($state, $run[0]);
            if ($found !== null) {
                return $found;
            }
            if ($stop >= $n) {
                break;
            }
            if (!$endOfLine && $n - $stop <= self::HOLD) {
                $hold = substr($chunk, $stop) . $hold;
                break;
            }
            // An unterminated literal or comment starts here and runs to the end of this piece.
            $opener        = $chunk[$stop];
            $state['mode'] = $opener === '-' || $opener === '#' ? 'line' : ($opener === '/' ? 'block' : $opener);
            $state['k'] .= ' ';
            $state['v'] .= ' ';
            $pos = $stop + ($opener === '-' || $opener === '/' ? 2 : 1);
        }

        if (strlen($hold) > self::MAX_CARRY) {
            return 'a line of more than 1 MiB of quotes, backslashes or dashes';
        }
        $state['carry'] = $hold;

        return null;
    }

    /**
     * End of the file: scans what is still carried.
     *
     * @param array{mode: string, carry: string, k: string, v: string} $state updated
     */
    public static function finish(array &$state): ?string
    {
        return self::scan($state, '', true);
    }

    /**
     * Where the literal or comment the scan is in closes in $chunk (from $pos), or null when it runs to the end.
     *
     * @param array{mode: string, carry: string, k: string, v: string} $state
     */
    private static function closing(array &$state, string $chunk, int $pos): ?int
    {
        $mode = $state['mode'];
        if ($mode === 'block' || $mode === 'line') {
            $at = strpos($chunk, $mode === 'block' ? '*/' : "\n", $pos);

            return $at === false ? null : $at + ($mode === 'block' ? 2 : 1);
        }

        $pattern = match ($mode) {
            "'"     => substr(self::SQ, 1),
            '"'     => substr(self::DQ, 1),
            default => substr(self::BQ, 1),
        };
        if (preg_match('/\G' . $pattern . '/', $chunk, $m, 0, $pos) !== 1) {
            return null;
        }
        if ($mode !== "'") {
            $state['v'] .= ' ' . ($m[1] ?? '') . ' ';
        }

        return $pos + strlen($m[0]);
    }

    /**
     * Normalises a run of code (literals and plain comments become a blank, versioned comment marks too) and looks
     * for the statements, across the tail kept from the previous run.
     *
     * @param array{mode: string, carry: string, k: string, v: string} $state
     */
    private static function code(array &$state, string $run): ?string
    {
        if ($run === '') {
            return null;
        }
        $normal    = (string) preg_replace('/\s+/', ' ', (string) preg_replace(self::MARKS, ' ', (string) preg_replace(self::CONSTRUCTS, ' ', $run)));
        $keywords  = (string) preg_replace('/\s+/', ' ', $state['k'] . $normal);
        $variables = (string) preg_replace('/\s+/', ' ', $state['v'] . preg_replace(self::MARKS, ' ', (string) preg_replace(self::CONSTRUCTS, ' $1$2 ', $run)));

        if (preg_match(self::CLIENT_COMMAND, $normal, $m) === 1) {
            // The client runs `\d` (delimiter), `\.` (source), `\u` (use)… anywhere outside literals.
            return 'the client command ' . $m[0];
        }
        if (preg_match(self::KEYWORDS, $keywords, $m) === 1 || preg_match(self::VARIABLES, $variables, $m) === 1) {
            return strtoupper((string) preg_replace('/\s+/', ' ', $m[0]));
        }
        // A sql_mode of this run must be a form dumps write; one cut between two runs is refused.
        $cut = stripos(substr($state['k'], -7) . ' ' . $normal, 'sql_mode') === false && stripos(substr($state['k'], -7) . $normal, 'sql_mode') !== false;
        if ($cut || (stripos($normal, 'sql_mode') !== false && !self::sqlModeAllowed($run))) {
            return 'a SQL_MODE change';
        }
        $state['k'] = substr($keywords, -self::TAIL);
        $state['v'] = substr(str_replace(['``', '""'], ['`', '"'], $variables), -self::TAIL);

        return null;
    }

    /**
     * Every `sql_mode` of a run of code is a form dumps write.
     */
    private static function sqlModeAllowed(string $run): bool
    {
        $code = (string) preg_replace_callback(self::CONSTRUCTS, static function (array $m): string {
            if ($m[0][0] !== "'") {
                return ' ' . ($m[1] ?? '') . ($m[2] ?? '') . ' ';
            }

            return stripos($m[0], 'NO_BACKSLASH_ESCAPES') === false && stripos($m[0], 'ANSI_QUOTES') === false ? " 'L' " : " 'N' ";
        }, $run);
        $code = (string) preg_replace('/\s+/', ' ', (string) preg_replace(self::MARKS, ' ', $code));
        if (preg_match(self::SAVED_SQL_MODE, $code) === 1) {
            return false;
        }
        preg_match_all(self::SQL_MODE, $code, $found, PREG_OFFSET_CAPTURE);
        foreach ($found[0] as [, $offset]) {
            if (preg_match(self::SQL_MODE_ALLOWED, $code, $m, 0, $offset) !== 1) {
                return false;
            }
        }

        return true;
    }
}
