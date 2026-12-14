<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Database;

use function explode;
use function in_array;
use function preg_match;
use function preg_replace;
use function preg_replace_callback;
use function rtrim;
use function str_replace;
use function strlen;
use function strpos;
use function strtolower;
use function strtoupper;
use function substr;

/**
 * 1.43 (audit ZJJ-2, ZJJ-3): the statement scan of drill imports, always on. It refuses a dump, before anything is
 * imported, when the statements the client would receive (the lines {@see DrillDumpFilter} passes, routine bodies
 * included) hold a statement a drill never runs and that the drill account's grants could let through:
 *
 * - `GTID_NEXT` (errant GTIDs), `binlog_format`, `SQL_LOG_BIN` (also as `` `name` `` or `"name"`);
 * - `PREPARE` / `EXECUTE` / `DEALLOCATE` (dynamic SQL hides any statement), `GLOBAL` (`SET GLOBAL`,
 *   `SET @@GLOBAL.`), `PERSIST` / `PERSIST_ONLY`, `PURGE` (binary logs), `BINLOG`, `RESET MASTER|BINARY|REPLICA|SLAVE`,
 *   `CHANGE MASTER|REPLICATION`, `START|STOP SLAVE|REPLICA|GROUP_REPLICATION`;
 * - (ZJJ-11) a `sql_mode` change other than the forms dumps write: a string literal whose every mode is on
 *   {@see self::SQL_MODES} (never `NO_BACKSLASH_ESCAPES`, `ANSI_QUOTES` or a combination mode such as `ANSI`,
 *   `ORACLE`, `MSSQL`, `DB2`, `POSTGRESQL`, `MAXDB`), or a value saved from `@@sql_mode` (`@OLD_SQL_MODE`,
 *   `@saved_sql_mode`);
 * - (ZJJ-12) a change of the client character set (`SET NAMES`, `SET CHARACTER SET`, `SET CHARSET`,
 *   `character_set_client`) to anything but {@see self::CHARSETS} (ASCII-safe: a multi-byte character never ends with
 *   the byte of `\` or a quote), or a value saved from `@@character_set_client` (`@OLD_CHARACTER_SET_CLIENT`,
 *   `@saved_cs_client`).
 *
 * The last two keep the lexer right: drill imports start with `SET NAMES utf8mb4` and without
 * `NO_BACKSLASH_ESCAPES` / `ANSI_QUOTES` ({@see DumpImporter::DRILL_INIT_SQL_MODE}), and the dump may not leave that
 * reading of literals, so the server splits quotes and backslash escapes exactly as the scan does.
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

    /**
     * ZJJ-11: the modes a dump may set (`SET sql_mode = '…'`, routines and triggers): every MySQL / MariaDB mode that
     * leaves the reading of string literals and identifiers unchanged. Never `NO_BACKSLASH_ESCAPES`, `ANSI_QUOTES`, nor
     * the combinations that imply one (`ANSI`, `ORACLE`, `MSSQL`, `DB2`, `POSTGRESQL`, `MAXDB`, `MYSQL323`, `MYSQL40`).
     */
    public const SQL_MODES = [
        'ALLOW_INVALID_DATES', 'EMPTY_STRING_IS_NULL', 'ERROR_FOR_DIVISION_BY_ZERO', 'HIGH_NOT_PRECEDENCE', 'IGNORE_BAD_TABLE_OPTIONS',
        'IGNORE_SPACE', 'NO_AUTO_CREATE_USER', 'NO_AUTO_VALUE_ON_ZERO', 'NO_DIR_IN_CREATE', 'NO_ENGINE_SUBSTITUTION', 'NO_FIELD_OPTIONS',
        'NO_KEY_OPTIONS', 'NO_TABLE_OPTIONS', 'NO_UNSIGNED_SUBTRACTION', 'NO_ZERO_DATE', 'NO_ZERO_IN_DATE', 'ONLY_FULL_GROUP_BY',
        'PAD_CHAR_TO_FULL_LENGTH', 'PIPES_AS_CONCAT', 'REAL_AS_FLOAT', 'SIMULTANEOUS_ASSIGNMENT', 'STRICT_ALL_TABLES', 'STRICT_TRANS_TABLES',
        'TIME_ROUND_FRACTIONAL', 'TIME_TRUNCATE_FRACTIONAL', 'TRADITIONAL',
    ];

    /** ZJJ-12: the client character sets a dump may set (no multi-byte character ends with the byte of `\`, `'` or `"`). */
    public const CHARSETS = ['ascii', 'binary', 'latin1', 'utf8', 'utf8mb3', 'utf8mb4'];

    /** Bytes of the guard stream kept between two runs of code. */
    private const GUARD_TAIL = 256;

    /** A bare (or backtick-quoted) allowed charset in the guard stream. */
    private const CHARSET_WORD = '(?:ascii|binary|latin1|utf8mb3|utf8mb4|utf8)(?![\w$])';

    /** The value of a guarded setting is followed by the end of the statement or of a SET item. */
    private const VALUE_END = '(?=\s*(?:[,;]|FOR\b|COLLATE\b|$))';

    /**
     * Guarded settings in the guard stream: [pattern up to the value, allowed value, refusal]. A pattern that matches
     * with nothing after it yet is checked again when the next run of code comes.
     *
     * @var list<array{string, string, string}>
     */
    private const GUARDS = [
        // sql_mode written (a read such as `@OLD_SQL_MODE=@@SQL_MODE` is not followed by `=`).
        ['(?<![\w@$.])(?:@@(?:SESSION\.|LOCAL\.)?)?sql_mode\s*:?=', "(?:'M'|@saved_sql_mode(?![\w$])|@old_sql_mode(?![\w$]))", 'a SQL_MODE change'],
        ['@(?:saved_sql_mode|old_sql_mode)\s*:?=', '@@(?:SESSION\.)?sql_mode(?![\w$])', 'a SQL_MODE change'],
        ['(?<![\w@$.])(?:@@(?:SESSION\.|LOCAL\.)?)?character_set_client\s*:?=', "(?:'C'|" . self::CHARSET_WORD . '|@saved_cs_client(?![\w$])|@old_character_set_client(?![\w$]))', 'a client character set change'],
        ['@(?:saved_cs_client|old_character_set_client)\s*:?=', '@@(?:SESSION\.)?character_set_client(?![\w$])', 'a client character set change'],
        ['(?<![\w@$.])NAMES(?![\w$])', "(?:'C'|" . self::CHARSET_WORD . ')', 'a client character set change'],
        ['(?:(?<![\w@$.])SET|,)\s*(?:CHARACTER\s+SET|CHARSET)(?![\w$])(?!\s*[=(])', "(?:'C'|" . self::CHARSET_WORD . ')', 'a client character set change'],
    ];

    /** The saved values may only be written by `SET` from the session value, never `SELECT … INTO`. */
    private const SAVED_INTO = '/\bINTO\b[^;]*@(?:saved_sql_mode|old_sql_mode|saved_cs_client|old_character_set_client)(?![\w$])/i';

    /**
     * @return array{mode: string, carry: string, k: string, v: string, g: string}
     */
    public static function start(): array
    {
        return ['mode' => 'code', 'carry' => '', 'k' => '', 'v' => '', 'g' => ''];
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
     * @param array{mode: string, carry: string, k: string, v: string, g: string} $state updated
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
            $state['g'] .= ' ';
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
     * @param array{mode: string, carry: string, k: string, v: string, g: string} $state updated
     */
    public static function finish(array &$state): ?string
    {
        return self::scan($state, '', true);
    }

    /**
     * Where the literal or comment the scan is in closes in $chunk (from $pos), or null when it runs to the end.
     *
     * @param array{mode: string, carry: string, k: string, v: string, g: string} $state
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
        // A literal over several pieces is never an allowed value; a quoted name is kept.
        $state['g'] .= $mode === '`' ? ' ' . ($m[1] ?? '') . ' ' : " 'X' ";

        return $pos + strlen($m[0]);
    }

    /**
     * Normalises a run of code (literals and plain comments become a blank, versioned comment marks too) and looks
     * for the statements, across the tail kept from the previous run.
     *
     * @param array{mode: string, carry: string, k: string, v: string, g: string} $state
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
        $guards = (string) preg_replace('/\s+/', ' ', $state['g'] . self::guardStream($run));
        $found  = self::guarded($guards);
        if ($found !== null) {
            return $found;
        }
        $state['g'] = self::guardTail($guards);
        $state['k'] = substr($keywords, -self::TAIL);
        $state['v'] = substr(str_replace(['``', '""'], ['`', '"'], $variables), -self::TAIL);

        return null;
    }

    /**
     * The guard stream of a run of code: string literals become `'M'` (a list of {@see self::SQL_MODES}), `'C'` (one
     * of {@see self::CHARSETS}) or `'X'`, quoted names their name, comments and versioned comment marks a blank.
     */
    private static function guardStream(string $run): string
    {
        $code = (string) preg_replace_callback(self::CONSTRUCTS, static function (array $m): string {
            $quote = $m[0][0];
            if ($quote === '`') {
                return ' ' . ($m[1] ?? '') . ' ';
            }
            if ($quote !== "'" && $quote !== '"') {
                return ' ';
            }

            return ' ' . self::literal(substr($m[0], 1, -1)) . ' ';
        }, $run);

        return (string) preg_replace(self::MARKS, ' ', $code);
    }

    private static function literal(string $text): string
    {
        if (preg_match('/^[A-Za-z0-9_,]*$/', $text) !== 1) {
            // Escapes, doubled quotes, blanks: never an allowed value.
            return "'X'";
        }
        if (in_array(strtolower($text), self::CHARSETS, true)) {
            return "'C'";
        }
        foreach (explode(',', strtoupper($text)) as $mode) {
            if ($mode !== '' && !in_array($mode, self::SQL_MODES, true)) {
                return "'X'";
            }
        }

        return "'M'";
    }

    /**
     * The refusal for the first guarded setting written with a value that is not allowed, or null.
     */
    private static function guarded(string $guards): ?string
    {
        if (preg_match(self::SAVED_INTO, $guards) === 1) {
            return 'a SQL_MODE or client character set change';
        }
        foreach (self::GUARDS as [$setting, $value, $refusal]) {
            // Refused: the setting, then a value that is not an allowed one (nothing yet: checked with the next run).
            if (preg_match('/' . $setting . '\s*(?=\S)(?!' . $value . self::VALUE_END . ')/i', $guards) === 1) {
                return $refusal;
            }
        }

        return null;
    }

    /**
     * The end of the guard stream, cut between two tokens.
     */
    private static function guardTail(string $guards): string
    {
        $cut = strlen($guards) - self::GUARD_TAIL;
        if ($cut <= 0) {
            return $guards;
        }

        return (string) preg_replace('/^[\w@$.\x80-\xff]+(?=[^\w@$.\x80-\xff])/', '', substr($guards, $cut));
    }
}
