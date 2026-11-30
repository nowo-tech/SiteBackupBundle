<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Database;

use InvalidArgumentException;
use Nowo\SiteBackupBundle\Enum\TableRule;
use Nowo\SiteBackupBundle\Exception\DumpFailedException;
use Nowo\SiteBackupBundle\Exception\InvalidBackupOptionsException;
use Nowo\SiteBackupBundle\Exception\UnsafeTableRuleException;
use Nowo\SiteBackupBundle\Incremental\DumpCoordinatesParser;
use Nowo\SiteBackupBundle\Incremental\MysqlToolVersion;
use Nowo\SiteBackupBundle\Log\SecretRedactor;
use Nowo\SiteBackupBundle\Process\ProcessDeadline;
use Nowo\SiteBackupBundle\Settings\SiteBackupConfigProviderInterface;
use SensitiveParameter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

use function array_filter;
use function count;
use function explode;
use function fclose;
use function fgets;
use function fopen;
use function fseek;
use function fstat;
use function in_array;
use function max;
use function mb_substr;
use function min;
use function preg_match;
use function preg_replace;
use function sprintf;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function stream_copy_to_stream;
use function stream_get_contents;
use function strlen;
use function strtolower;
use function trim;

/**
 * `backup.database.dumper: builtin` (1.28+): runs `mysqldump` directly into the staging file.
 *
 * - No shell and no PHP in the pipe: `--result-file` writes the dump (the 1.27 nested console re-streamed it and
 *   buffered a plaintext copy in `php://temp`).
 * - Password in `MYSQL_PWD`, never argv; the database name follows `--` ({@see MysqlDumpCommandFactory}).
 * - Table rules: a data pass with `--ignore-table=<db>.<t>` for every ruled table, then (when a table is
 *   structure-only) a `--no-data` pass of those tables appended to the same file. Rules are checked against the live
 *   schema first ({@see TableSafetyChecker}).
 * - `--set-gtid-purged=OFF` with the Oracle MySQL client, so the dump never carries `SET @@GLOBAL.GTID_PURGED`
 *   (which fails on import into a server with history). The MariaDB client does not know the flag.
 */
final class BuiltinMysqlDumper
{
    /**
     * 1.39+: says what the dump still holds. Measured on MySQL 9.7.2: the dump is byte-identical with and without the
     * grant; only `CREATE MASKING POLICY` statements (MySQL Enterprise Dynamic Data Masking) can be missing.
     */
    /**
     * The permission error of the masking-policy step (ZFF-I1): mysqldump 9.7 without SELECT on
     * performance_schema.column_masking_policy, in both spellings mysqldump prints.
     */
    public const MASKING_ERROR = "/^mysqldump:[ \\t]*Error:[ \\t]*'SELECT command denied to user '[^'\\r\\n]*'@'[^'\\r\\n]*' for table '(?:[A-Za-z0-9_$]+\\.)?column_masking_policy'' when trying to dump masking pol(?:icies|ciies)[ \\t]*\\r?$/mi";

    public const MASKING_WARNING = 'mysqldump could not read the column masking policies (MySQL 9.7+: no SELECT on performance_schema.column_masking_policy). The dump is still complete for the data: every table, row, view and trigger is in it. Only the masking policy definitions (CREATE MASKING POLICY, MySQL Enterprise) are left out, so after a restore masked columns are shown unmasked until the policies are re-created. Without the Enterprise masking component the server has no policies and nothing is lost. See USAGE "Accounts and MySQL grants".';

    public const FLAVOUR_MYSQL   = 'mysql';
    public const FLAVOUR_MARIADB = 'mariadb';

    /** Options that would write elsewhere, read credentials or files, or change the output shape. */
    private const FORBIDDEN_OPTIONS = [
        '--result-file', '--password', '--tab', '--log-error', '--defaults-file', '--defaults-extra-file',
        '--defaults-group-suffix', '--plugin-dir', '--init-command', '--xml', '--no-data', '--ignore-table',
        '--all-databases', '--databases', '--tables', '--where',
    ];

    /**
     * @param list<string> $extraOptions `backup.database.extra_options` (each must start with `--`)
     * @param list<string> $requiredTables never skipped nor dumped without rows
     */
    public function __construct(
        private readonly ?string $databaseUrl,
        private readonly string $binary = 'mysqldump',
        private readonly bool $skipSslVerifyServerCert = false,
        private readonly array $extraOptions = [],
        private readonly int $timeoutSeconds = 600,
        private readonly ?SchemaInspectorInterface $schemaInspector = null,
        private readonly array $requiredTables = [],
        private readonly string $migrationsTable = TableSafetyChecker::DEFAULT_MIGRATIONS_TABLE,
        private readonly Filesystem $filesystem = new Filesystem(),
        #[SensitiveParameter]
        private readonly ?string $binlogDatabaseUrl = null,
        private readonly ?SiteBackupConfigProviderInterface $settings = null,
    ) {
    }

    /**
     * @param array<string, TableRule> $tableRules
     * @param (callable(): void)|null $tick called while the dump runs
     * @param bool $recordBinlogCoordinates 1.36+: `--source-data=2` (+ `--set-gtid-purged=COMMENTED`) on the data pass,
     *                                      parsed into {@see DumpReport::$binlogCoordinates}; needs the Oracle
     *                                      mysqldump 8.0.26+ (the MariaDB client cannot read MySQL binlog coordinates)
     * @param bool $routines 1.36+: `--routines --events` on the data pass (opt-in, chain full backups)
     * @param bool $serverGtidOn 1.36+ (PP-D2-H1): the server's `gtid_mode` is ON / ON_PERMISSIVE; only then does a
     *                           coordinates dump ask for `--set-gtid-purged=COMMENTED` (with GTID off mysqldump prints
     *                           "Error: Server has GTIDs disabled.", exits 0 and writes an empty dump)
     *
     * @throws DumpFailedException|InvalidBackupOptionsException|UnsafeTableRuleException
     */
    public function dump(string $target, array $tableRules = [], bool $allowUnsafeTableRules = false, ?callable $tick = null, bool $recordBinlogCoordinates = false, bool $routines = false, bool $serverGtidOn = false): DumpReport
    {
        self::assertExtraOptions($this->extraOptions);
        if ($recordBinlogCoordinates && $tableRules !== []) {
            throw new InvalidBackupOptionsException('recordBinlogCoordinates cannot be combined with table rules: a binlog replay needs every table.');
        }

        // 1.36+ (PP-M4): a dump that records binlog coordinates needs RELOAD + REPLICATION CLIENT: it runs with the
        // dedicated backup.database.binlog_url account when one is configured, never widening the app's account.
        // 1.39.1: an unconfigured binlog account (refused at runtime) fails here, before any process.
        $url = $recordBinlogCoordinates && $this->binlogDatabaseUrl !== null && $this->binlogDatabaseUrl !== '' ? $this->binlogDatabaseUrl : (string) $this->databaseUrl;
        try {
            $spec     = MysqlDumpCommandFactory::fromDatabaseUrl($url, $this->skipSslVerifyServerCert, $this->binary, $this->extraOptions);
            $database = MysqlDumpCommandFactory::databaseName($url);
            if ($database !== MysqlDumpCommandFactory::databaseName((string) $this->databaseUrl)) {
                throw new InvalidArgumentException('backup.database.binlog_url must name the same database as backup.database.url.');
            }
        } catch (InvalidArgumentException $e) {
            throw new DumpFailedException('Database dump: ' . $e->getMessage(), 0, $e);
        }

        $warnings = [];
        if ($tableRules !== []) {
            if (!$this->schemaInspector instanceof SchemaInspectorInterface) {
                throw new InvalidBackupOptionsException('Table rules need a schema inspector (backup.database.dumper: builtin).');
            }
            $warnings = TableSafetyChecker::check($tableRules, $this->schemaInspector->inspect(), $this->requiredTables, $allowUnsafeTableRules, $this->migrationsTable);
        }

        [$flavour, $version] = $this->probeClient();
        $gtidOff             = $flavour === self::FLAVOUR_MYSQL;
        if ($recordBinlogCoordinates) {
            if ($flavour !== self::FLAVOUR_MYSQL || !MysqlToolVersion::supports(MysqlToolVersion::oracleClient($version))) {
                throw new InvalidBackupOptionsException(sprintf('recordBinlogCoordinates needs the Oracle mysqldump %s+ (backup.database.binary); the MariaDB client tools cannot read MySQL binlog coordinates.', MysqlToolVersion::MINIMUM));
            }
        }
        // `--set-gtid-purged=COMMENTED` exists from 8.0.32; older 8.0 clients record the coordinates without the GTID set.
        $gtidCommented = $serverGtidOn && MysqlToolVersion::supports(MysqlToolVersion::oracleClient($version), '8.0.32');
        $commands      = self::planCommands($spec['command'], $database, $tableRules, $gtidOff, $recordBinlogCoordinates, $gtidCommented, $routines);

        // Owner-only before mysqldump opens it: the dump is a plaintext copy of the database.
        $this->filesystem->touch($target);
        $this->filesystem->chmod($target, 0o600);

        $structureFile = $target . '.structure';
        try {
            foreach ($commands as $index => $command) {
                $file = $index === 0 ? $target : $structureFile;
                if ($index > 0) {
                    $this->filesystem->touch($file);
                    $this->filesystem->chmod($file, 0o600);
                }
                if ($this->run(MysqlDumpCommandFactory::withOptions($command, ['--result-file=' . $file]), $spec['env'], $tick)) {
                    // ZFF-I1: an error turned into a warning needs the proof that mysqldump reached the end.
                    if (!$this->hasDumpTrailer($file)) {
                        throw new DumpFailedException('Database dump failed: mysqldump could not read the column masking policies and the dump has no "-- Dump completed" trailer, so it may be incomplete (backup.database.extra_options must not hold --skip-comments or --compact).');
                    }
                    $warnings[] = self::MASKING_WARNING;
                }
                if ($index > 0) {
                    $this->append($file, $target);
                }
            }
        } finally {
            $this->filesystem->remove($structureFile);
        }

        $coordinates = null;
        if ($recordBinlogCoordinates) {
            // PP-D2-H1: a chain's full must be a whole dump (mysqldump may exit 0 after an error with an empty file).
            $incomplete = $this->incompleteDump($target);
            if ($incomplete !== null) {
                throw new DumpFailedException($incomplete);
            }
            $coordinates = DumpCoordinatesParser::parse($target);
            if ($coordinates === null) {
                throw new DumpFailedException('The dump holds no binlog coordinates: is log_bin on, and does the account have RELOAD and REPLICATION CLIENT?');
            }
        }

        return new DumpReport($flavour, $version, count($commands), $gtidOff, $warnings, $coordinates);
    }

    /**
     * The schema this dumper dumps (1.36+: the database of binlog coordinates and captures).
     *
     * @throws DumpFailedException when the URL is not usable
     */
    public function databaseName(): string
    {
        try {
            return MysqlDumpCommandFactory::databaseName((string) $this->databaseUrl);
        } catch (InvalidArgumentException $e) {
            throw new DumpFailedException('Database dump: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Argv of each pass (pure). Pass 1 dumps everything but the ruled tables; pass 2 (only with structure-only
     * tables) dumps those tables' definitions without rows.
     *
     * @param list<string> $baseCommand from {@see MysqlDumpCommandFactory::fromDatabaseUrl()} (ends with `--`, db)
     * @param array<string, TableRule> $tableRules
     *
     * @return list<list<string>>
     */
    public static function planCommands(array $baseCommand, string $database, array $tableRules, bool $gtidPurgedOff, bool $recordBinlogCoordinates = false, bool $gtidCommented = true, bool $routines = false): array
    {
        $common = $gtidPurgedOff ? ['--set-gtid-purged=OFF'] : [];
        // 1.36+: the data pass records the binlog coordinates of its snapshot (as a comment) and, from 8.0.32, the
        // snapshot's GTID set as a comment too (never executed on import).
        $data = $recordBinlogCoordinates ? ['--source-data=2', $gtidCommented ? '--set-gtid-purged=COMMENTED' : '--set-gtid-purged=OFF'] : $common;
        if ($routines) {
            // 1.36+ (PP-D1-L3, opt-in): stored routines and events too, so a chain restore re-creates them.
            $data = [...$data, '--routines', '--events'];
        }

        $ignore    = [];
        $structure = [];
        foreach ($tableRules as $table => $rule) {
            $ignore[] = '--ignore-table=' . $database . '.' . $table;
            if ($rule === TableRule::StructureOnly) {
                $structure[] = $table;
            }
        }

        $commands = [MysqlDumpCommandFactory::withOptions($baseCommand, [...$data, ...$ignore])];
        if ($structure !== []) {
            $commands[] = [...MysqlDumpCommandFactory::withOptions($baseCommand, [...$common, '--no-data']), ...$structure];
        }

        return $commands;
    }

    /**
     * @param list<string> $options
     *
     * @throws InvalidBackupOptionsException
     */
    public static function assertExtraOptions(array $options): void
    {
        foreach ($options as $option) {
            if ($option === '') {
                continue;
            }
            if (!str_starts_with($option, '--') || preg_match('/[\x00-\x1F\x7F]/', $option) === 1) {
                throw new InvalidBackupOptionsException('backup.database.extra_options entries must be long options ("--name[=value]").');
            }
            // EN-I4: `--loose-` / `--maximum-` prefixes and `_` spellings name the same option.
            $name = str_replace('_', '-', strtolower(explode('=', $option, 2)[0]));
            $name = (string) preg_replace('/^--(?:loose-|maximum-)+/', '--', $name);
            // The MariaDB client accepts unambiguous prefixes (`--pass=`, `--res=`): a prefix of a refused option is refused.
            $isPrefix = strlen($name) >= 5 && array_filter(self::FORBIDDEN_OPTIONS, static fn (string $f): bool => str_starts_with($f, $name)) !== [];
            if (in_array($name, self::FORBIDDEN_OPTIONS, true) || $isPrefix) {
                throw new InvalidBackupOptionsException(sprintf('backup.database.extra_options must not contain %s.', $name));
            }
        }
    }

    /**
     * @return array{0: string, 1: string} flavour, first line of `--version` (≤ 200 chars)
     */
    public function probeClient(): array
    {
        $process = new Process([$this->binary, '--version']);

        try {
            ProcessDeadline::run($process, min(30, $this->timeout()));
        } catch (ProcessTimedOutException) {
            throw new DumpFailedException('mysqldump --version timed out.');
        }
        if (!$process->isSuccessful()) {
            throw new DumpFailedException(sprintf('Database dump client "%s" is not usable (exit %d).', $this->binary, (int) $process->getExitCode()));
        }

        $version = mb_substr(trim(explode("\n", trim($process->getOutput()))[0]), 0, 200);

        return [str_contains(strtolower($version), 'mariadb') ? self::FLAVOUR_MARIADB : self::FLAVOUR_MYSQL, $version];
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $env
     * @param (callable(): void)|null $tick
     *
     * @return bool true when mysqldump could not dump the column masking policies (MySQL 9.x; it continues without them)
     */
    private function run(array $command, array $env, ?callable $tick): bool
    {
        $process = new Process($command, null, $env);

        try {
            ProcessDeadline::run($process, $this->timeout(), $tick);
        } catch (ProcessTimedOutException) {
            // Not chained: Symfony's message embeds the command line.
            throw new DumpFailedException(sprintf('Database dump timed out after %d seconds (process_timeout).', $this->timeout()));
        }
        // PP-D2-H1: mysqldump reports some errors ("Error: Server has GTIDs disabled.") and still exits 0. The one about
        // column masking policies (Oracle mysqldump 9.7+, an account without SELECT on
        // performance_schema.column_masking_policy) leaves the data whole: it becomes a warning. 1.39+: mysqldump 9.7
        // also prints it as "masking polciies" (sic) for the policy details step. ZFF-I1: only the permission error
        // counts (any other error in that step still fails), and the caller then requires the "Dump completed" trailer.
        $stderr = $process->getErrorOutput();
        $rest   = preg_replace(self::MASKING_ERROR, '', $stderr);
        // ZFF-I2: a PCRE failure (null / false) must not hide the error lines: it fails the dump.
        if (!$process->isSuccessful() || $rest === null || preg_match('/^(?:mysqldump:\s*)?(?:Error\b|\[ERROR\]|Got error\b)/mi', $rest) !== 0) {
            throw new DumpFailedException('Database dump failed: ' . mb_substr(SecretRedactor::redact(trim($stderr)), 0, 500));
        }

        return $rest !== $stderr;
    }

    /**
     * Whether the last 8 KiB of a dump hold mysqldump's `-- Dump completed` trailer.
     */
    private function hasDumpTrailer(string $path): bool
    {
        $handle = @fopen($path, 'r');
        if ($handle === false) {
            return false;
        }
        try {
            $size = (int) (fstat($handle)['size'] ?? 0);
            fseek($handle, max(0, $size - 8192));
            $tail = (string) stream_get_contents($handle);
        } finally {
            fclose($handle);
        }

        return preg_match('/^-- Dump completed/m', $tail) === 1;
    }

    /**
     * Why a coordinates dump cannot start a chain, or null: mysqldump's `-- Dump completed` trailer and a table.
     */
    private function incompleteDump(string $path): ?string
    {
        $handle = @fopen($path, 'r');
        if ($handle === false) {
            return 'The dump is not readable: the chain was not started.';
        }
        $table     = false;
        $completed = false;
        try {
            while (($line = fgets($handle, 1 << 16)) !== false) {
                $table     = $table || str_starts_with($line, 'CREATE TABLE ');
                $completed = $completed || str_starts_with($line, '-- Dump completed');
            }
        } finally {
            fclose($handle);
        }
        if (!$completed) {
            return 'The dump is incomplete (no "Dump completed" trailer): the chain was not started.';
        }

        // PP-D3-I4: a chain needs something to replay into.
        return $table ? null : 'The schema has no tables: a chain cannot start on an empty schema. Create the schema (migrations) first, then take the full backup.';
    }

    private function append(string $from, string $to): void
    {
        $in  = fopen($from, 'r');
        $out = fopen($to, 'a');
        if ($in === false || $out === false) {
            throw new DumpFailedException('Unable to append the structure-only pass to the dump.');
        }

        try {
            stream_copy_to_stream($in, $out);
        } finally {
            fclose($in);
            fclose($out);
        }
    }

    /**
     * 1.40 (REQ-RUNTIME-004): the runtime `process_timeout` when the settings port is wired, else the constructor value.
     */
    private function timeout(): int
    {
        return $this->settings?->current()->processTimeout() ?? $this->timeoutSeconds;
    }
}
