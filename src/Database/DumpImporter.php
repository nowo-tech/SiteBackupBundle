<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Database;

use InvalidArgumentException;
use Nowo\SiteBackupBundle\Exception\BackupAlreadyRunningException;
use Nowo\SiteBackupBundle\Exception\DumpFailedException;
use Nowo\SiteBackupBundle\Lock\BackupOperationLock;
use Nowo\SiteBackupBundle\Lock\BackupOperationLockHandle;
use Nowo\SiteBackupBundle\Process\ProcessDeadline;
use Nowo\SiteBackupBundle\Settings\SiteBackupConfigProviderInterface;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

use function array_map;
use function escapeshellarg;
use function fclose;
use function fgets;
use function fopen;
use function hrtime;
use function implode;
use function is_file;
use function is_readable;
use function min;
use function preg_match;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function stripos;
use function strlen;
use function strspn;
use function strtolower;
use function trim;
use function version_compare;

/**
 * Streams a SQL dump into the `DATABASE_URL` database with the `mysql` client (1.28+).
 *
 * The client reads the file through a shell redirect, so PHP never holds the dump in memory (the 1.27 PDO import
 * read the whole file into one string). The password stays in `MYSQL_PWD`; the argv holds no secret.
 *
 * EN-M1: the client would otherwise run client commands found in the file (`\! cmd`, `\T file`, `source …`). The
 * importer always disables them: `--commands=OFF` for Oracle clients (8.0.43+, 8.4.6+, 9.4+; it disables `system`, `tee`,
 * `source`, `connect`, … — `--system-command=OFF` alone left `\T` and `source` usable, re-audit EN-M1) and `--sandbox`
 * for MariaDB clients (10.5.25+, 10.6.18+, 10.11.8+, 11.0.6+, 11.1.5+, 11.2.4+, 11.4.2+, 11.5+). A client that
 * supports neither is refused. Imports take the operation lock when it is wired (EN-I9).
 */
final class DumpImporter
{
    /**
     * @param string $sedBinary @internal the `sed` of drill imports (tests)
     * @param bool $drillSkipBinlog 1.43 (`backup.drill.skip_binlog`): the drill's sessions (create, import, drop of
     *                              the drill schema) start with `SET SESSION sql_log_bin = 0`, so a drill adds
     *                              nothing to the binary log / GTID stream. Needs `SESSION_VARIABLES_ADMIN`; refused
     *                              on MariaDB servers (ZJJ-1)
     */
    public function __construct(
        private readonly ?string $databaseUrl,
        private readonly string $clientBinary = 'mysql',
        private readonly bool $skipSslVerifyServerCert = false,
        private readonly int $timeoutSeconds = 600,
        private readonly ?BackupOperationLock $operationLock = null,
        private readonly ?SiteBackupConfigProviderInterface $settings = null,
        private readonly string $sedBinary = 'sed',
        private readonly bool $drillSkipBinlog = false,
    ) {
    }

    /**
     * EO-R1 (best effort): a statement whose target is `db`.`table` with a database other than the drill schema.
     * Group 1 / 2 = the backtick-quoted or bare qualifier.
     */
    private const QUALIFIED_TARGET = '#^\s*(?:/\*!\d*\s*)?(?:(?:INSERT|REPLACE)(?:\s+(?:LOW_PRIORITY|DELAYED|HIGH_PRIORITY|IGNORE))*(?:\s+INTO)?|UPDATE(?:\s+(?:LOW_PRIORITY|IGNORE))*|DELETE(?:\s+(?:LOW_PRIORITY|QUICK|IGNORE))*\s+FROM|TRUNCATE(?:\s+TABLE)?|LOCK\s+TABLES?|RENAME\s+TABLE|(?:CREATE|DROP|ALTER)(?:\s+(?:OR\s+REPLACE|TEMPORARY|ONLINE|IGNORE))*\s+(?:TABLE|VIEW|TRIGGER|PROCEDURE|FUNCTION|EVENT|INDEX\s+\S+\s+ON)(?:\s+IF\s+(?:NOT\s+)?EXISTS)?|LOAD\s+DATA\b.*?\bINTO\s+TABLE)\s+(?:`((?:[^`]|``)+)`|([A-Za-z0-9_$]+))\s*\.#i';

    private const DATABASE_SWITCH = '#^\s*(?:/\*!\d*\s*)?(?:USE\b|\\\\u\b|\\\\r\b|CONNECT\b|(?:CREATE|DROP|ALTER)\s+(?:DATABASE|SCHEMA)\b|-- Current Database:)#i';

    /**
     * 1.42+ (ZJD-M2): drill imports stream the dump through `LC_ALL=C sed -E` with {@see self::DRILL_FILTER}
     * ({@see DrillDumpFilter}). `DEFINER=<user>@<host>` clauses are removed only on the lines where dumps write them
     * (ZJD-L5): lines starting with a versioned comment (`/*!50013 DEFINER=…`, `/*!50003 CREATE*/ /*!50017 DEFINER=…`)
     * or with `CREATE` / `ALTER` (`CREATE DEFINER=… PROCEDURE`). Row data is never rewritten: `INSERT` lines and the
     * one-tuple-per-line rows of mariadb-dump 11.x start with neither. Views, triggers, routines and events are then
     * created by the drill account itself (no `SET_ANY_DEFINER` needed or wanted). Outside routine bodies, the filter
     * drops `SET … SQL_LOG_BIN` lines (no `SESSION_VARIABLES_ADMIN`) and, 1.43, `SET @@GLOBAL.GTID_PURGED`,
     * `SET GLOBAL gtid_slave_pos` and `CHANGE MASTER|REPLICATION SOURCE TO` statements. A clause it does not strip
     * still fails with ERROR 1227 on an account without those privileges, which is the safe outcome. The EO-M3 / EO-R1
     * scan and, 1.43, the statement scan ({@see DrillStatementScanner}) of {@see self::assertSingleDatabaseDump()}
     * check the lines as filtered ({@see DrillDumpFilter::feed()}, the same patterns), so removing a clause cannot
     * reveal a statement they did not see.
     */
    public const DRILL_FILTER = DrillDumpFilter::SED_SCRIPT;

    /** 1.43: the first statement of every drill session with `backup.drill.skip_binlog`. */
    public const SKIP_BINLOG_INIT_COMMAND = '--init-command=SET SESSION sql_log_bin = 0';

    /**
     * 1.43 (ZJJ-2, ZJJ-11): drill imports start without `NO_BACKSLASH_ESCAPES` / `ANSI_QUOTES` (nor the combined
     * modes that imply `ANSI_QUOTES`), so string literals are read as the statement scan reads them
     * ({@see DrillStatementScanner}); every other mode of the server is kept. The dump may then only set `sql_mode`
     * to modes of {@see DrillStatementScanner::SQL_MODES} or back to a value saved from `@@sql_mode`.
     */
    public const DRILL_INIT_SQL_MODE = "SESSION sql_mode = TRIM(BOTH ',' FROM REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(CONCAT(',', @@SESSION.sql_mode, ','), ',NO_BACKSLASH_ESCAPES,', ','), ',ANSI_QUOTES,', ','), ',ANSI,', ','), ',ORACLE,', ','), ',MSSQL,', ','), ',DB2,', ','), ',POSTGRESQL,', ','), ',MAXDB,', ','))";

    /**
     * 1.43 (ZJJ-12): drill imports start with this client character set (`--default-character-set` and the init
     * command), in which no multi-byte character ends with the byte of `\` or a quote. The dump may then only switch to
     * {@see DrillStatementScanner::CHARSETS} or back to a value saved from `@@character_set_client`.
     */
    public const DRILL_CHARSET = 'utf8mb4';

    /** 1.43 (ZJJ-1, ZJJ-14): one query, one connection: the version, its comment and the Aria engine (MariaDB only). */
    private const SERVER_PROBE = "SELECT CONCAT_WS(' ', VERSION(), @@version_comment, (SELECT COUNT(*) FROM information_schema.ENGINES WHERE ENGINE = 'Aria'))";

    /** 1.43 (ZJJ-1): where the risks of `backup.drill.skip_binlog` are described. */
    private const SKIP_BINLOG_DOCS = 'see docs/SECURITY.md#restore-drills-and-the-binary-log-backupdrillskip_binlog';

    /** fgets() piece size of the scans (a longer line is read in pieces). */
    private const SCAN_PIECE = 65536;

    /** Printed on stderr when the filter fails (ZJD-I5: /bin/sh may have no pipefail). */
    private const DRILL_FILTER_FAILED = 'nowo-site-backup: drill filter failed';

    /** Minimum MariaDB client per major.minor for `--sandbox`; later lines all have it. */
    private const MARIADB_SANDBOX = ['10.5' => '10.5.25', '10.6' => '10.6.18', '10.11' => '10.11.8', '11.0' => '11.0.6', '11.1' => '11.1.5', '11.2' => '11.2.4', '11.3' => '11.3.2', '11.4' => '11.4.2'];

    /** Minimum Oracle client per major.minor for `--commands=OFF` (8.0.43, 8.4.6, 9.4.0); later lines all have it. */
    private const ORACLE_COMMANDS = ['8.0' => '8.0.43', '8.4' => '8.4.6'];

    /**
     * The client option that disables client commands in the imported file (EN-M1).
     *
     * @throws DumpFailedException when the client cannot disable them
     */
    public function safetyOption(): string
    {
        $process = new Process([$this->clientBinary, '--version']);
        try {
            ProcessDeadline::run($process, min(30, $this->timeout()));
        } catch (ProcessTimedOutException) {
            throw new DumpFailedException('mysql --version timed out.');
        }
        $version = trim($process->getOutput());
        if (!$process->isSuccessful() || $version === '') {
            throw new DumpFailedException(sprintf('The mysql client "%s" is not usable.', $this->clientBinary));
        }

        $option = self::safetyOptionFor($version);
        if ($option === null) {
            throw new DumpFailedException('This mysql client cannot disable client commands (\\!, \\T, source) in imported dumps: use Oracle mysql 8.0.43+ / 8.4.6+ / 9.4+ (--commands=OFF) or MariaDB 10.5.25+ / 10.6.18+ / 10.11.8+ / 11.4.2+ (--sandbox).');
        }

        return $option;
    }

    /**
     * @return string|null `--sandbox`, `--commands=OFF` or null (unsupported) for a `mysql --version` line
     */
    public static function safetyOptionFor(string $version): ?string
    {
        if (stripos($version, 'mariadb') !== false) {
            if (preg_match('/(\d+)\.(\d+)\.(\d+)-MariaDB/i', $version, $m) !== 1) {
                return null;
            }

            return self::atLeast($m[1] . '.' . $m[2], $m[1] . '.' . $m[2] . '.' . $m[3], self::MARIADB_SANDBOX, '11.5') ? '--sandbox' : null;
        }

        if (preg_match('/Distrib (\d+)\.(\d+)\.(\d+)/', $version, $m) !== 1 && preg_match('/Ver (\d+)\.(\d+)\.(\d+)/', $version, $m) !== 1) {
            return null;
        }

        return self::atLeast($m[1] . '.' . $m[2], $m[1] . '.' . $m[2] . '.' . $m[3], self::ORACLE_COMMANDS, '9.4') ? '--commands=OFF' : null;
    }

    /**
     * @param array<string, string> $minimums major.minor => minimum full version
     */
    private static function atLeast(string $line, string $full, array $minimums, string $allFrom): bool
    {
        if (isset($minimums[$line])) {
            return version_compare($full, $minimums[$line], '>=');
        }

        return version_compare($line . '.0', $allFrom . '.0', '>=');
    }

    /**
     * @param (callable(): void)|null $tick called while the client runs
     * @param BackupOperationLockHandle|null $heldLock 1.37+: the caller already holds the operation lock (several files
     *                                                 imported as one unit); it is refreshed, never released here
     * @param (callable(): void)|null $onStart 1.44+: called once, right before the client starts: whatever is thrown
     *                                         after it, the database may be partly written
     *
     * @throws BackupAlreadyRunningException|DumpFailedException
     */
    public function import(string $file, ?callable $tick = null, ?BackupOperationLockHandle $heldLock = null, ?callable $onStart = null): void
    {
        if ($heldLock instanceof BackupOperationLockHandle) {
            if (!is_file($file) || !is_readable($file)) {
                throw new DumpFailedException('SQL import: the dump file is missing or not readable.');
            }
            $this->run($file, null, $tick, $heldLock, $onStart);

            return;
        }

        $this->importInto($file, null, $tick, $onStart);
    }

    /**
     * Imports into another schema of the same server (1.29+, restore drills). The dump must not select its own
     * database (mysqldump with one database name does not).
     *
     * @param (callable(): void)|null $tick
     * @param (callable(): void)|null $onStart 1.44+: see {@see self::import()}
     *
     * @throws BackupAlreadyRunningException|DumpFailedException
     */
    public function importInto(string $file, ?string $schema, ?callable $tick = null, ?callable $onStart = null): void
    {
        if (!is_file($file) || !is_readable($file)) {
            throw new DumpFailedException('SQL import: the dump file is missing or not readable.');
        }

        if ($schema !== null) {
            // EO-M3: a dump that switches database would write outside the target schema (the live one).
            self::assertSingleDatabaseDump($file, $schema);
            if ($this->drillSkipBinlog) {
                $this->assertSkipBinlogServer();
            }
        }

        $lock = $this->operationLock?->acquire();
        try {
            $this->run($file, $schema, $tick, $lock, $onStart);
        } finally {
            $lock?->release();
        }
    }

    /**
     * @param (callable(): void)|null $tick
     * @param (callable(): void)|null $onStart
     */
    private function run(string $file, ?string $schema, ?callable $tick, ?BackupOperationLockHandle $lock, ?callable $onStart): void
    {
        try {
            MysqlDumpCommandFactory::databaseName((string) $this->databaseUrl);
        } catch (InvalidArgumentException $e) {
            throw new DumpFailedException('SQL import: ' . $e->getMessage(), 0, $e);
        }
        $options = ['--batch', $this->safetyOption()];
        if ($schema !== null) {
            // EO-M3: the client itself skips statements for any other database (Oracle and MariaDB clients).
            $options[] = '--one-database';
            $options[] = '--default-character-set=' . self::DRILL_CHARSET;
            $options[] = '--init-command=SET NAMES ' . self::DRILL_CHARSET . ', ' . ($this->drillSkipBinlog ? 'SESSION sql_log_bin = 0, ' : '') . self::DRILL_INIT_SQL_MODE;
        }
        $spec = MysqlDumpCommandFactory::clientFromDatabaseUrl((string) $this->databaseUrl, $this->skipSslVerifyServerCert, $this->clientBinary, $options, $schema);

        $client      = implode(' ', array_map(escapeshellarg(...), $spec['command']));
        $commandLine = $schema !== null
            // 1.42+ (ZJD-M2): drill imports go through the DEFINER / SQL_LOG_BIN / GTID filter (streamed, no copy on
            // disk). ZJD-I5: a missing or failing sed prints a marker (checked below) instead of a silently cut import.
            ? '{ LC_ALL=C ' . escapeshellarg($this->sedBinary) . ' -E ' . escapeshellarg(self::DRILL_FILTER) . ' < ' . escapeshellarg($file)
                . ' || echo ' . escapeshellarg(self::DRILL_FILTER_FAILED) . ' >&2; } | ' . $client
            : 'exec ' . $client . ' < ' . escapeshellarg($file);
        $process = Process::fromShellCommandline($commandLine, null, $spec['env']);
        if ($onStart !== null) {
            $onStart();
        }

        try {
            $refreshed = hrtime(true);
            ProcessDeadline::run($process, $this->timeout(), static function () use ($tick, $lock, &$refreshed): void {
                if ($lock instanceof BackupOperationLockHandle && hrtime(true) - $refreshed > 5_000_000_000) {
                    $lock->refresh();
                    $refreshed = hrtime(true);
                }
                if ($tick !== null) {
                    $tick();
                }
            });
        } catch (ProcessTimedOutException) {
            throw new DumpFailedException(sprintf('SQL import timed out after %d seconds (process_timeout).', $this->timeout()));
        }
        if (str_contains($process->getErrorOutput(), self::DRILL_FILTER_FAILED)) {
            throw new DumpFailedException('SQL import: the drill filter (sed -E, must be on the PATH) failed: ' . self::safeError($process->getErrorOutput()));
        }
        if (!$process->isSuccessful()) {
            throw new DumpFailedException('SQL import failed: ' . $this->privilegeHint(self::safeError($process->getErrorOutput()), $schema !== null));
        }
    }

    /**
     * EO-M3: refuses dumps that select or create databases (`USE`, `\u`, `CREATE/DROP/ALTER DATABASE|SCHEMA`,
     * `CONNECT`, `/*!… USE …`, `mysqldump --databases` / `--all-databases` output). Streaming scan of line starts.
     * EO-R1: with `$schema`, also refuses statements whose target is qualified with another database
     * (`INSERT INTO app.t …`), which `--one-database` does not stop. Best effort: names qualified inside a statement
     * body (views, triggers, routines, sub-queries) are not parsed, hence the restricted drill account.
     * With `$schema` (drills), the lines are checked as the drill filter passes them ({@see DrillDumpFilter}) and,
     * 1.43 (ZJJ-2), the statement scan ({@see DrillStatementScanner}) refuses binary log, GTID, replication and
     * dynamic SQL statements anywhere, routine bodies and versioned comments included.
     *
     * @throws DumpFailedException
     */
    public static function assertSingleDatabaseDump(string $file, ?string $schema = null): void
    {
        $handle = @fopen($file, 'r');
        if ($handle === false) {
            throw new DumpFailedException('SQL import: the dump file is missing or not readable.');
        }

        try {
            $filter      = DrillDumpFilter::start();
            $statements  = DrillStatementScanner::start();
            $atLineStart = true;
            $lineNumber  = 0;
            while (($piece = fgets($handle, self::SCAN_PIECE)) !== false) {
                $lineNumber += $atLineStart ? 1 : 0;
                $line = $atLineStart ? $piece : null;
                if ($schema !== null) {
                    $line = self::drillPiece($filter, $statements, $piece, $atLineStart, $lineNumber);
                }
                if ($line !== null) {
                    if (preg_match(self::DATABASE_SWITCH, $line) === 1) {
                        throw new DumpFailedException(sprintf('The dump selects or creates a database (line %d): refused for an import into another schema.', $lineNumber));
                    }
                    if ($schema !== null && preg_match(self::QUALIFIED_TARGET, $line, $m) === 1
                        && strtolower($m[1] !== '' ? str_replace('``', '`', $m[1]) : ($m[2] ?? '')) !== strtolower($schema)) {
                        throw new DumpFailedException(sprintf('The dump writes to a table of another database (line %d): refused for an import into another schema.', $lineNumber));
                    }
                }
                $atLineStart = str_ends_with($piece, "\n");
            }
            if ($schema !== null) {
                self::refuseStatement(DrillStatementScanner::finish($statements), $lineNumber);
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * One piece of a drill dump: filtered like sed, then scanned for statements (1.43).
     *
     * @param array{inDelimiter: bool, inDrop: bool, inBlock: bool, startsDrop: bool, dropped: bool, delimiterEnd: bool, last: string} $filter
     * @param array{mode: string, carry: string, k: string, v: string, g: string, s: string, n: string, c: string, d: string, b: string} $statements
     *
     * @throws DumpFailedException
     *
     * @return string|null the line start as the client receives it, null for a piece inside a line
     */
    private static function drillPiece(array &$filter, array &$statements, string $piece, bool $atLineStart, int $lineNumber): ?string
    {
        if ($atLineStart && strlen($piece) >= self::SCAN_PIECE - 1 && strspn($piece, DrillDumpFilter::SPACE) === strlen($piece)) {
            // The filter and the scans read a line start in its first piece.
            throw new DumpFailedException(sprintf('The dump has a line starting with more than 64 KiB of blanks (line %d): refused for a drill.', $lineNumber));
        }
        $line = DrillDumpFilter::feed($filter, $piece, $atLineStart);
        if ($line !== null) {
            self::refuseStatement(DrillStatementScanner::lineStart($line), $lineNumber);
        }
        $text = $line ?? ($filter['dropped'] ? '' : $piece);
        if ($text !== '') {
            self::refuseStatement(DrillStatementScanner::scan($statements, $text, str_ends_with($piece, "\n")), $lineNumber);
        }

        return $line;
    }

    /**
     * @throws DumpFailedException
     */
    private static function refuseStatement(?string $found, int $lineNumber): void
    {
        if ($found !== null) {
            throw new DumpFailedException(sprintf('The dump holds %s (line %d): refused for a drill, which never runs binary log, GTID, replication or dynamic SQL statements (see docs/SECURITY.md).', $found, $lineNumber));
        }
    }

    /**
     * The start of one dump line, read on its own, as {@see self::DRILL_FILTER} passes it to the client ('' for a
     * dropped line). Multi-line statements and DELIMITER blocks need the state of the lines before them: use
     * {@see DrillDumpFilter} for a whole file.
     */
    public static function drillFiltered(string $line): string
    {
        $state = DrillDumpFilter::start();

        return (string) DrillDumpFilter::feed($state, $line, true);
    }

    /**
     * 1.43: whether drill sessions run with `sql_log_bin = 0` (`backup.drill.skip_binlog`).
     */
    public function skipsBinlog(): bool
    {
        return $this->drillSkipBinlog;
    }

    /**
     * Creates an empty schema (fails when it exists: a drill never reuses, and so never drops, an existing schema).
     *
     * @throws DumpFailedException
     */
    public function createSchema(string $schema): void
    {
        if ($this->drillSkipBinlog) {
            $this->assertSkipBinlogServer();
        }
        $this->execute(sprintf('CREATE DATABASE `%s`', $this->schemaName($schema)), $this->drillSkipBinlog);
    }

    /**
     * @throws DumpFailedException
     */
    public function dropSchema(string $schema): void
    {
        $this->execute(sprintf('DROP DATABASE IF EXISTS `%s`', $this->schemaName($schema)), $this->drillSkipBinlog);
    }

    /**
     * 1.39.1: the "account not configured" error when this client's account was refused at runtime (an empty
     * backup.database.restore_url without the fallback flag), else null.
     */
    public function accountRefusal(): ?string
    {
        return AccountFallback::refusal($this->databaseUrl);
    }

    public function databaseName(): string
    {
        try {
            return MysqlDumpCommandFactory::databaseName((string) $this->databaseUrl);
        } catch (InvalidArgumentException $e) {
            throw new DumpFailedException('SQL import: ' . $e->getMessage(), 0, $e);
        }
    }

    private function schemaName(string $schema): string
    {
        if (preg_match('/^[A-Za-z0-9_]{1,64}$/', $schema) !== 1) {
            throw new DumpFailedException('Schema names must match [A-Za-z0-9_]{1,64}.');
        }

        return $schema;
    }

    private function execute(string $sql, bool $skipBinlog): void
    {
        try {
            $spec = MysqlDumpCommandFactory::clientFromDatabaseUrl((string) $this->databaseUrl, $this->skipSslVerifyServerCert, $this->clientBinary, ['--batch', $skipBinlog ? self::SKIP_BINLOG_INIT_COMMAND : '', '--execute=' . $sql]);
        } catch (InvalidArgumentException $e) {
            throw new DumpFailedException('SQL import: ' . $e->getMessage(), 0, $e);
        }

        $process = new Process($spec['command'], null, $spec['env']);
        try {
            ProcessDeadline::run($process, $this->timeout());
        } catch (ProcessTimedOutException) {
            throw new DumpFailedException('SQL statement timed out.');
        }
        if (!$process->isSuccessful()) {
            $error = self::safeError($process->getErrorOutput());
            if (str_starts_with($error, 'ERROR 1049 ')) {
                // EO-R1: the client connects to the database named in the URL before running the statement.
                $error .= ': the database named in the connection URL must already exist';
            }

            throw new DumpFailedException('SQL statement failed: ' . $this->privilegeHint($error, $skipBinlog));
        }
    }

    /**
     * 1.43 (ZJJ-1): `backup.drill.skip_binlog` is refused on MariaDB servers. There, `SET SESSION sql_log_bin` needs
     * BINLOG ADMIN, which also lets a dump purge the binary logs and change their global settings.
     *
     * @throws DumpFailedException|InvalidArgumentException
     */
    private function assertSkipBinlogServer(): void
    {
        try {
            $spec = MysqlDumpCommandFactory::clientFromDatabaseUrl((string) $this->databaseUrl, $this->skipSslVerifyServerCert, $this->clientBinary, ['--batch', '--skip-column-names', '--execute=' . self::SERVER_PROBE]);
        } catch (InvalidArgumentException $e) {
            throw new DumpFailedException('SQL import: ' . $e->getMessage(), 0, $e);
        }
        $process = new Process($spec['command'], null, $spec['env']);
        try {
            ProcessDeadline::run($process, min(30, $this->timeout()));
        } catch (ProcessTimedOutException) {
            throw new DumpFailedException('The server probe of backup.drill.skip_binlog timed out.');
        }
        if (!$process->isSuccessful()) {
            throw new DumpFailedException('SQL statement failed: ' . self::safeError($process->getErrorOutput()));
        }
        if (preg_match('/^(.+) (\d+)$/s', trim($process->getOutput()), $probe) !== 1) {
            throw new DumpFailedException('backup.drill.skip_binlog: the server could not be identified (' . self::SKIP_BINLOG_DOCS . ').');
        }
        // ZJJ-14: the version string can be changed (--version); the comment and the Aria engine are MariaDB's own.
        if (stripos($probe[1], 'mariadb') !== false || $probe[2] !== '0') {
            throw new InvalidArgumentException('backup.drill.skip_binlog is refused on MariaDB servers: it would need BINLOG ADMIN on the drill account, which lets a dump purge the binary logs and change their global settings. Drill without it, on a server without binary logging, or on a replica (' . self::SKIP_BINLOG_DOCS . ').');
        }
    }

    /**
     * 1.43 (ZJJ-7): ERROR 1227 (access denied) of a drill session with `backup.drill.skip_binlog` names the grant.
     */
    private function privilegeHint(string $error, bool $drillSession): string
    {
        if ($drillSession && $this->drillSkipBinlog && str_starts_with($error, 'ERROR 1227 ')) {
            return $error . ': with backup.drill.skip_binlog the drill account needs SESSION_VARIABLES_ADMIN (' . self::SKIP_BINLOG_DOCS . ')';
        }

        return $error;
    }

    /**
     * The client quotes the failing statement (row data): keep only "ERROR <code> (<sqlstate>) at line <n>".
     */
    public static function safeError(string $stderr): string
    {
        if (preg_match('/ERROR \d+ \([0-9A-Z]{5}\)(?: at line \d+)?/', $stderr, $m) === 1) {
            return $m[0];
        }

        return sprintf('mysql client error (%d bytes of output withheld)', strlen(trim($stderr)));
    }

    /**
     * 1.40 (REQ-RUNTIME-004): the runtime `process_timeout` when the settings port is wired, else the constructor value.
     */
    private function timeout(): int
    {
        return $this->settings?->current()->processTimeout() ?? $this->timeoutSeconds;
    }
}
