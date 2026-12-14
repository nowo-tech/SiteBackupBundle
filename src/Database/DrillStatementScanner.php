<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Database;

use function array_pop;
use function explode;
use function in_array;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function preg_replace_callback;
use function rtrim;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function stripos;
use function strlen;
use function strpos;
use function strtolower;
use function strtoupper;
use function substr;
use function trim;

/**
 * 1.43 (audit ZJJ-2, ZJJ-3): the statement scan of drill imports, always on. It refuses a dump, before anything is
 * imported, when the statements the client would receive (the lines {@see DrillDumpFilter} passes, routine bodies
 * included) hold a statement a drill never runs and that the drill account's grants could let through:
 *
 * - `GTID_NEXT` (errant GTIDs), `binlog_format`, `SQL_LOG_BIN` (also as `` `name` `` or `"name"`);
 * - `PREPARE` / `EXECUTE` / `DEALLOCATE` (dynamic SQL hides any statement), `GLOBAL` (`SET GLOBAL`,
 *   `SET @@GLOBAL.`), `PERSIST` / `PERSIST_ONLY`, `PURGE` (binary logs), `BINLOG`, `RESET MASTER|BINARY|REPLICA|SLAVE`,
 *   `CHANGE MASTER|REPLICATION`, `START|STOP SLAVE|REPLICA|GROUP_REPLICATION`;
 * - (ZJJ-11, ZJJ-12, ZJJ-16) a statement that touches `sql_mode`, the client character set (`SET NAMES`,
 *   `SET CHARACTER SET`, `SET CHARSET`, `character_set_client`) or a saved variable (`@OLD_SQL_MODE`,
 *   `@saved_cs_client`, …) in any other form than the exact ones dumps write ({@see self::exact()}): `sql_mode` only
 *   to a literal list of {@see self::SQL_MODES}, the client character set only to a bare {@see self::CHARSETS} name,
 *   a saved name only from its own `@@variable`, and restored only after that save (the caller-held state records
 *   it);
 * - (ZJJ-16) a quoted or non-ASCII user variable name (`` @`x` ``, `@'x'`, `@"x"`).
 * - (ZJJ-21) anything that would make the server or the mysql client end a literal or comment elsewhere than the
 *   scan ({@see self::walk()}).
 * - (ZJJ-19) a statement cut at {@see self::STATEMENT_MAX} that names a guarded setting before the cut, and any
 *   `SET` statement longer than that.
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

    /**
     * A `DELIMITER` line: the client command; only `;`, `;;`, `//` are accepted (a quote would desync the scan; `$$`
     * would read as a dollar-quoted string, ZJJ-21).
     */
    private const DELIMITER = '/^\s*DELIMITER\b(?:[ \t]+(\S*))?/i';

    private const SAFE_DELIMITER = '/^(?:;|;;|\/\/)$/';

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
    private const LINE_COMMENT = '#[^\n]*+\n|--(?:\n|[\x00-\x09\x0b-\x20\x7f][^\n]*+\n)';

    /** The opening of a versioned comment (its content is code). */
    private const VERSIONED = '\/\*M?!\d*';

    /** Code up to the first literal or comment that does not end in the piece. */
    private const CODE_RUN = '/\G(?:[^\'"`#\/-]++|' . self::SQ . '|' . self::DQ . '|' . self::BQ . '|' . self::BLOCK_COMMENT . '|' . self::LINE_COMMENT . '|-(?!-[\x00-\x20\x7f])|\/(?!\*)|' . self::VERSIONED . ')*+/';

    /** Literals and comments of a run of code, in lexical order. */
    private const CONSTRUCTS = '/' . self::BQ . '|' . self::DQ . '|' . self::SQ . '|' . self::BLOCK_COMMENT . '|' . self::LINE_COMMENT . '/';

    /**
     * ZJJ-21: the tokens of a run of code that the versioned comment checks walk, in lexical order: versioned comment
     * openings and closings, literals, quoted names, comments and the client delimiters.
     */
    private const WALK = '/' . self::VERSIONED . '|\*\/|' . self::SQ . '|' . self::DQ . '|' . self::BQ . '|' . self::BLOCK_COMMENT . '|' . self::LINE_COMMENT . '|;;?|\/\//';

    /**
     * `--` then a control character other than a tab, a line end or a CR: the server reads a comment, the mysql client
     * code (ZJJ-21); a vertical tab or form feed too, fail safe (ZJJ-22, dumps never write one).
     */
    private const SPLIT_DASHES = '/^--[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/';

    /** A dollar-quoted string opening (`$$`, `$tag$`): MySQL 9 reads it in stored program bodies (ZJJ-21). */
    private const DOLLAR_QUOTE = '/(?<![\w$])\$[A-Za-z0-9_]*\$/';

    private const UNCLOSED = 'a versioned comment that is not closed before its statement ends';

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

    /** Bytes of a statement kept in the guard stream; a longer statement keeps its end only. */
    private const STATEMENT_MAX = 4096;

    /** Bytes kept from the end of a statement cut at {@see self::STATEMENT_MAX}. */
    private const STATEMENT_TAIL = 256;

    /** Marks a statement whose start was cut: it may not touch a guarded setting. */
    private const CUT = "\x01";

    /** mariadb-dump's first line: a comment for every server (version 999999), never part of a statement. */
    private const SANDBOX = '/*M!999999\\- enable the sandbox mode */';

    /** Versioned comment marks in the guard stream. */
    private const GUARD_MARKS = '/\/\*!|\*\//';

    /**
     * ZJJ-16.1: a user variable name is `@` and a plain name (`[A-Za-z0-9_$.]`, ASCII). A quoted name (`` @`x` ``,
     * `@'x'`, `@"x"`), a blank or comment after `@`, and a non-ASCII name (names compare case and accent insensitively)
     * are refused: dumps never write one. `$` closes the pattern at the end of a cut statement (the rest comes later).
     */
    private const UNSAFE_NAME = '/@(?![A-Za-z0-9_$@.]|$)|@[\w$.]*[\x80-\xff]/';

    /**
     * ZJJ-16.2: the saved names a dump writes, each with the only system variable it may be saved from and restored
     * to. A statement naming one is accepted only in the exact forms of {@see self::exact()}.
     */
    private const SAVED = [
        'old_sql_mode'              => 'sql_mode',
        'saved_sql_mode'            => 'sql_mode',
        'old_character_set_client'  => 'character_set_client',
        'saved_cs_client'           => 'character_set_client',
        'old_character_set_results' => 'character_set_results',
        'saved_cs_results'          => 'character_set_results',
        'old_collation_connection'  => 'collation_connection',
        'saved_col_connection'      => 'collation_connection',
    ];

    /**
     * ZJJ-16.3: a statement touches a guarded setting when (blanks, comments and versioned comment marks aside) it
     * writes `sql_mode` or `character_set_client` (any scope, quoted or not), holds `NAMES`, `CHARSET` or
     * `CHARACTER SET` after `SET` or a comma (not `CHARSET=`, `CHARSET(`), or names a saved variable.
     */
    private const TOUCHES = '/(?<![\w$])`?(?:sql_mode|character_set_client)`?\s*:?=|(?:\bSET|,)\s*(?:NAMES|CHARSET|CHARACTER\s+SET)(?![\w$])(?!\s*[=(])|@(?:old_sql_mode|saved_sql_mode|old_character_set_client|saved_cs_client|old_character_set_results|saved_cs_results|old_collation_connection|saved_col_connection)(?![\w$.])/i';

    /**
     * ZJJ-19: a statement cut at {@see self::STATEMENT_MAX} that names a guarded setting, written or not yet (`=` may
     * come after the cut): `sql_mode` / `character_set_client` bare anywhere, or quoted and then `=` or the end, after
     * `.` or `@`; `NAMES`, `CHARSET`, `CHARACTER SET` after `SET` or a comma; a saved variable.
     */
    private const NAMED = '/(?<![\w$`])(?:sql_mode|character_set_client)(?![\w$`])|(?<=[.@])\s*`(?:sql_mode|character_set_client)`|`(?:sql_mode|character_set_client)`(?=\s*(?::?=|$))|(?:\bSET|,)\s*(?:NAMES|CHARSET|CHARACTER(?:\s+SET)?\s*$|CHARACTER\s+SET)(?![\w$])(?!\s*[=(])|@(?:old_sql_mode|saved_sql_mode|old_character_set_client|saved_cs_client|old_character_set_results|saved_cs_results|old_collation_connection|saved_col_connection)(?![\w$.])/i';

    /** ZJJ-19: a SET statement (bare or in versioned comments); dumps never write one longer than 4 KiB. */
    private const SET_START = '/^\s*(?:\/\*!\s*)*SET(?![\w$])/i';

    /** The exact statement shape: `SET items`, alone or wrapped whole in one versioned comment. */
    private const EXACT = '/^\s*(?:\/\*!\s*SET\s+([^\/*]+?)\s*\*\/|SET\s+([^\/*]+?))\s*$/i';

    /** An allowed client character set, written bare. */
    private const CHARSET_WORD = '(?:ascii|binary|latin1|utf8mb3|utf8mb4|utf8)';

    /**
     * @return array{mode: string, carry: string, k: string, v: string, g: string, s: string, n: string, c: string, d: string, b: string}
     */
    public static function start(): array
    {
        return ['mode' => 'code', 'carry' => '', 'k' => '', 'v' => '', 'g' => '', 's' => ' ', 'n' => '', 'c' => '', 'd' => ';', 'b' => '1'];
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
            return 'a DELIMITER other than ;, ;; or //';
        }

        return null;
    }

    /**
     * Scans one piece the client receives. $endOfLine: the piece ends its line (nothing is carried).
     *
     * @param array{mode: string, carry: string, k: string, v: string, g: string, s: string, n: string, c: string, d: string, b: string} $state updated
     *
     * @return string|null the statement found (refusal), or null
     */
    public static function scan(array &$state, string $piece, bool $endOfLine): ?string
    {
        if (str_contains($piece, "\0")) {
            // ZJJ-21: dumps escape NUL (`\0`); the clients cut or refuse a raw one.
            return 'a NUL byte';
        }
        $chunk          = $state['carry'] . $piece;
        $state['carry'] = '';
        // A run of code that starts the line (a `DELIMITER` line is read there, ZJJ-21).
        $lineStart = $state['b'] === '1' && $state['mode'] === 'code';
        $hold      = '';
        if (!$endOfLine) {
            $kept  = rtrim($chunk, self::CUT_TAIL);
            $hold  = substr($chunk, strlen($kept));
            $chunk = $kept;
        }
        $n   = strlen($chunk);
        $pos = 0;
        while ($pos < $n) {
            if ($state['mode'] !== 'code') {
                $end   = self::closing($state, $chunk, $pos);
                $found = self::open($state, substr($chunk, $pos, ($end ?? $n) - $pos));
                if ($found !== null) {
                    return $found;
                }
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
            $stop      = $pos + strlen($run[0]);
            $found     = self::code($state, $run[0], $lineStart);
            $lineStart = false;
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
            $opener = $chunk[$stop];
            $found  = self::opening($state, substr($chunk, $stop, 3));
            if ($found !== null) {
                return $found;
            }
            $state['mode'] = $opener === '-' || $opener === '#' ? 'line' : ($opener === '/' ? 'block' : $opener);
            $state['k'] .= ' ';
            $state['v'] .= ' ';
            // A literal joins the guard stream when it closes (`@` then a quote stays visible); a comment is a blank.
            $state['g'] .= in_array($opener, ['-', '#', '/'], true) ? ' ' : '';
            $pos = $stop + ($opener === '-' || $opener === '/' ? 2 : 1);
        }

        if (strlen($hold) > self::MAX_CARRY) {
            return 'a line of more than 1 MiB of quotes, backslashes or dashes';
        }
        $state['carry'] = $hold;
        $state['b']     = $endOfLine ? '1' : '';

        return null;
    }

    /**
     * End of the file: scans what is still carried.
     *
     * @param array{mode: string, carry: string, k: string, v: string, g: string, s: string, n: string, c: string, d: string, b: string} $state updated
     */
    public static function finish(array &$state): ?string
    {
        $found      = self::scan($state, '', true);
        $last       = $state['g'];
        $flagged    = $state['n'];
        $state['g'] = $state['n'] = '';

        if ($found === null && $state['c'] !== '') {
            // ZJJ-21: a versioned comment still open at the end of the dump.
            $found = self::UNCLOSED;
        }

        return $found ?? ($flagged !== '' ? $flagged : self::statement($state, $last));
    }

    /**
     * Where the literal or comment the scan is in closes in $chunk (from $pos), or null when it runs to the end.
     *
     * @param array{mode: string, carry: string, k: string, v: string, g: string, s: string, n: string, c: string, d: string, b: string} $state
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
        $state['g'] .= self::token($mode, $mode === '`' ? ($m[1] ?? '') : "\x00");

        return $pos + strlen($m[0]);
    }

    /**
     * Normalises a run of code (literals and plain comments become a blank, versioned comment marks too) and looks
     * for the statements, across the tail kept from the previous run.
     *
     * @param array{mode: string, carry: string, k: string, v: string, g: string, s: string, n: string, c: string, d: string, b: string} $state
     */
    private static function code(array &$state, string $run, bool $lineStart): ?string
    {
        if ($run === '') {
            return null;
        }
        $normal = (string) preg_replace('/\s+/', ' ', (string) preg_replace(self::MARKS, ' ', (string) preg_replace(self::CONSTRUCTS, ' ', $run)));
        if ($lineStart && preg_match(self::DELIMITER, $run, $delimiter) === 1) {
            // ZJJ-21: a `DELIMITER` line (its value checked by lineStart()) sets the client delimiter.
            if ($state['c'] !== '') {
                return self::UNCLOSED;
            }
            $state['d'] = $delimiter[1] ?? '';
            $normal     = (string) preg_replace('/^\s*DELIMITER\b/i', ' ', $normal);
        }
        $keywords  = (string) preg_replace('/\s+/', ' ', $state['k'] . $normal);
        $variables = (string) preg_replace('/\s+/', ' ', $state['v'] . preg_replace(self::MARKS, ' ', (string) preg_replace(self::CONSTRUCTS, ' $1$2 ', $run)));

        if (preg_match(self::CLIENT_COMMAND, $normal, $m) === 1) {
            // The client runs `\d` (delimiter), `\.` (source), `\u` (use)… anywhere outside literals.
            return 'the client command ' . $m[0];
        }
        if (preg_match(self::KEYWORDS, $keywords, $m) === 1 || preg_match(self::VARIABLES, $variables, $m) === 1) {
            return strtoupper((string) preg_replace('/\s+/', ' ', $m[0]));
        }
        if (preg_match('/\bDELIMITER\b/i', $keywords) === 1) {
            // ZJJ-21: the mysql client runs `delimiter …` anywhere in a line, not only at its start.
            return 'a DELIMITER inside a line';
        }
        if (preg_match(self::DOLLAR_QUOTE, $keywords) === 1) {
            return 'a dollar-quoted string';
        }
        $found = self::walk($state, $run);
        if ($found !== null) {
            return $found;
        }
        $found = self::statements($state, self::guardStream($run));
        if ($found !== null) {
            return $found;
        }
        $state['k'] = substr($keywords, -self::TAIL);
        $state['v'] = substr(str_replace(['``', '""'], ['`', '"'], $variables), -self::TAIL);

        return null;
    }

    /**
     * ZJJ-21: the checks that keep the server's reading of literals and comments the scan's, whatever the server does
     * with a versioned comment (it runs its content, or skips it to the first `*\/` when the version is above its own;
     * MySQL always skips `/*M!`). Inside a versioned comment: no comment (`--`, `#`, `/*`), no nested versioned comment,
     * no literal or quoted name holding `*\/`, no client delimiter; anywhere: no optimizer hint (`/*+`, which the
     * mysql client reads quotes in), no backslash in a quoted name (the client reads it as an escape), no `--` then a
     * control character the client reads as code.
     *
     * @param array{mode: string, carry: string, k: string, v: string, g: string, s: string, n: string, c: string, d: string, b: string} $state
     */
    private static function walk(array &$state, string $run): ?string
    {
        if ($state['c'] === '' && !str_contains($run, '/*') && !str_contains($run, '--') && (!str_contains($run, '`') || !str_contains($run, '\\'))) {
            return null;
        }
        preg_match_all(self::WALK, $run, $tokens);
        foreach ($tokens[0] as $token) {
            $found = self::walkToken($state, $token);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * One token of {@see self::WALK}.
     *
     * @param array{mode: string, carry: string, k: string, v: string, g: string, s: string, n: string, c: string, d: string, b: string} $state
     */
    private static function walkToken(array &$state, string $token): ?string
    {
        $inside = $state['c'] !== '';
        if (preg_match('/^\/\*M?!/', $token) === 1) {
            if ($inside) {
                return 'a comment inside a versioned comment';
            }
            $state['c'] = '1';

            return null;
        }
        if ($token === '*/') {
            $state['c'] = '';

            return null;
        }
        if (in_array($token[0], ["'", '"', '`'], true)) {
            return self::open($state, $token, $token[0]);
        }
        if ($token[0] === ';' || $token === '//') {
            return $inside && ($token === $state['d'] || $state['d'] === ';') ? self::UNCLOSED : null;
        }

        return self::opening($state, $token);
    }

    /**
     * A comment opening (or a whole comment): refused inside a versioned comment, as an optimizer hint, or as `--`
     * followed by a control character the client reads as code.
     *
     * @param array{mode: string, carry: string, k: string, v: string, g: string, s: string, n: string, c: string, d: string, b: string} $state
     */
    private static function opening(array $state, string $comment): ?string
    {
        if (str_starts_with($comment, '/*+')) {
            return 'an optimizer hint comment';
        }
        if (preg_match(self::SPLIT_DASHES, $comment) === 1) {
            return 'a -- comment the client reads as code';
        }
        if ($state['c'] !== '' && $comment[0] !== "'" && $comment[0] !== '"' && $comment[0] !== '`') {
            return 'a comment inside a versioned comment';
        }

        return null;
    }

    /**
     * A literal or quoted name (or the part of one in a piece): a quoted name may not hold a backslash, and inside a
     * versioned comment nothing may hold `/*` or `*\/` (ZJJ-22).
     *
     * @param array{mode: string, carry: string, k: string, v: string, g: string, s: string, n: string, c: string, d: string, b: string} $state
     */
    private static function open(array $state, string $text, ?string $quote = null): ?string
    {
        $quote ??= $state['mode'];
        if ($quote === '`' && str_contains($text, '\\')) {
            return 'a backslash in a quoted name';
        }
        if ($state['c'] !== '' && in_array($quote, ["'", '"', '`'], true) && (str_contains($text, '*/') || str_contains($text, '/*'))) {
            // ZJJ-22: a server that skips the content ends it at the first `*/` and nests at a `/*`, quotes or not.
            return 'a literal holding /* or */ inside a versioned comment';
        }

        return null;
    }

    /**
     * The guard stream of a run of code: string literals become `'M'` (a list of {@see self::SQL_MODES}), `'C'` (one
     * of {@see self::CHARSETS}) or `'X'`, double-quoted strings `"X"`, quoted names `` `name` `` (bytes other than
     * `[A-Za-z0-9_$]` as `?`), comments a blank, versioned comment marks `/*!` and `*\/`.
     */
    private static function guardStream(string $run): string
    {
        $code = (string) preg_replace_callback(self::CONSTRUCTS, static function (array $m): string {
            $quote = $m[0][0];

            return in_array($quote, ['`', "'", '"'], true)
                ? self::token($quote, $quote === '`' ? ($m[1] ?? '') : substr($m[0], 1, -1))
                : ' ';
        }, str_replace(self::SANDBOX, ' ', $run));

        return (string) preg_replace('/' . self::VERSIONED . '/', ' /*! ', str_replace('*/', ' */ ', $code));
    }

    /**
     * The guard token of a literal or quoted name (no blank around it: `@'x'` stays a quoted user variable name).
     */
    private static function token(string $quote, string $text): string
    {
        if ($quote === '`') {
            return '`' . preg_replace('/[^A-Za-z0-9_$]/', '?', $text) . '`';
        }
        if ($quote === '"' || preg_match('/^[A-Za-z0-9_,]*$/', $text) !== 1) {
            // Double quotes, escapes, doubled quotes, blanks: never an allowed value.
            return $quote . 'X' . $quote;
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
     * Adds a run of the guard stream to the current statement and checks each statement it ends (`;`). A statement
     * longer than {@see self::STATEMENT_MAX} keeps its end only, once it is known not to touch a guarded setting.
     *
     * @param array{mode: string, carry: string, k: string, v: string, g: string, s: string, n: string, c: string, d: string, b: string} $state
     */
    private static function statements(array &$state, string $stream): ?string
    {
        $parts      = explode(';', (string) preg_replace('/\s+/', ' ', $state['g'] . $stream));
        $state['g'] = array_pop($parts);
        foreach ($parts as $statement) {
            // ZJJ-19: a statement flagged when it was cut is refused at its end.
            $found      = $state['n'] !== '' ? $state['n'] : self::statement($state, $statement);
            $state['n'] = '';
            if ($found !== null) {
                return $found;
            }
        }
        $current = $state['g'];
        if (strlen($current) <= self::STATEMENT_MAX) {
            return null;
        }
        $found = self::touched($current, true);
        if ($found !== null) {
            return $found;
        }
        // ZJJ-19: the cut never loses what matters. A statement that names a guarded setting before the cut, or a
        // SET statement (dumps never write one this long), is flagged; the kept end is flattened (no versioned comment
        // marks, single blanks), so a name split by the cut or a context word (`SET`, `,`) stays in it.
        $flat = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace(self::GUARD_MARKS, ' ', $current)));
        if ($state['n'] === '') {
            if (preg_match(self::NAMED, $flat) === 1) {
                $state['n'] = stripos($flat, 'sql_mode') !== false ? 'a SQL_MODE change' : 'a client character set change';
            } elseif (preg_match(self::SET_START, $current) === 1) {
                $state['n'] = 'a SET statement longer than 4 KiB';
            }
        }
        $state['g'] = self::CUT . ' ' . self::guardTail($flat);

        return null;
    }

    /**
     * Checks one statement of the guard stream: quoted or non-ASCII user variable names are refused; a statement
     * that touches a guarded setting must have an exact form.
     *
     * @param array{mode: string, carry: string, k: string, v: string, g: string, s: string, n: string, c: string, d: string, b: string} $state updated (saved names)
     */
    private static function statement(array &$state, string $statement): ?string
    {
        if (strlen($statement) > self::STATEMENT_MAX && preg_match(self::SET_START, $statement) === 1) {
            return 'a SET statement longer than 4 KiB';
        }
        $found = self::touched($statement, false);
        if ($found === '') {
            return self::exact($state, $statement)
                ? null
                : (stripos($statement, 'sql_mode') !== false ? 'a SQL_MODE change' : 'a client character set change');
        }

        return $found;
    }

    /**
     * Null when the statement neither holds an unsafe user variable name nor touches a guarded setting, '' when it
     * touches one (the exact form decides), or the refusal. $cut: the statement goes on (a touch is refused).
     */
    private static function touched(string $statement, bool $cut): ?string
    {
        $flat = (string) preg_replace(self::GUARD_MARKS, ' ', $statement);
        if (preg_match(self::UNSAFE_NAME, $flat) === 1) {
            return 'a quoted or non-ASCII user variable name';
        }
        if (preg_match(self::TOUCHES, $flat) !== 1) {
            return null;
        }
        if ($cut) {
            return stripos($flat, 'sql_mode') !== false ? 'a SQL_MODE change' : 'a client character set change';
        }

        return '';
    }

    /**
     * ZJJ-16.2 / 16.3: the forms mysqldump and mariadb-dump write, and only those: `SET item[, item…]`, alone or wrapped
     * whole in one versioned comment, each item one of.
     *
     * - `@saved = @@its_variable` (the save, recorded in $state['s']);
     * - `its_variable = @saved`, for a saved name already saved (the restore);
     * - `sql_mode = '<modes of SQL_MODES>'`, `character_set_client = <charset>`, `NAMES <charset>` (bare charset).
     *
     * @param array{mode: string, carry: string, k: string, v: string, g: string, s: string, n: string, c: string, d: string, b: string} $state updated
     */
    private static function exact(array &$state, string $statement): bool
    {
        if (preg_match(self::EXACT, $statement, $m) !== 1) {
            return false;
        }
        foreach (explode(',', $m[1] . ($m[2] ?? '')) as $item) {
            $item = trim($item);
            if (preg_match('/^@(\w+)\s*=\s*@@(\w+)$/', $item, $save) === 1) {
                $name = strtolower($save[1]);
                if ((self::SAVED[$name] ?? null) !== strtolower($save[2])) {
                    return false;
                }
                $state['s'] .= $name . ' ';
            } elseif (preg_match('/^(\w+)\s*=\s*@(\w+)$/', $item, $restore) === 1) {
                $name = strtolower($restore[2]);
                if ((self::SAVED[$name] ?? null) !== strtolower($restore[1]) || !str_contains($state['s'], ' ' . $name . ' ')) {
                    return false;
                }
            } elseif (preg_match("/^(?:sql_mode\\s*=\\s*'M'|character_set_client\\s*=\\s*" . self::CHARSET_WORD . '|NAMES\\s+' . self::CHARSET_WORD . ')$/i', $item) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * The end of a statement of the guard stream, cut between two tokens.
     */
    private static function guardTail(string $guards): string
    {
        return (string) preg_replace('/^[\w@$.\x80-\xff]+(?=[^\w@$.\x80-\xff])/', '', substr($guards, -self::STATEMENT_TAIL));
    }
}
