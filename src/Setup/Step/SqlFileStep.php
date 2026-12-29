<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Setup\Step;

use DateTimeImmutable;
use Nowo\SiteBackupBundle\Database\DumpImporter;
use Nowo\SiteBackupBundle\Event\DatabaseImportedEvent;
use Nowo\SiteBackupBundle\Event\DatabaseImportedNotifier;
use Nowo\SiteBackupBundle\Exception\BackupAlreadyRunningException;
use Nowo\SiteBackupBundle\Exception\DumpFailedException;
use Nowo\SiteBackupBundle\Exception\OperationLockUnavailableException;
use Nowo\SiteBackupBundle\Incremental\RestoreMarker;
use Nowo\SiteBackupBundle\Lock\BackupOperationLock;
use Nowo\SiteBackupBundle\Lock\BackupOperationLockHandle;
use Nowo\SiteBackupBundle\Setup\SetupContext;
use Nowo\SiteBackupBundle\Setup\SetupStepInput;
use Nowo\SiteBackupBundle\Setup\SetupStepResult;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\Finder\Finder;
use Throwable;

use function array_unique;
use function array_unshift;
use function array_values;
use function basename;
use function count;
use function file_get_contents;
use function get_debug_type;
use function glob;
use function is_dir;
use function is_file;
use function is_object;
use function is_string;
use function ltrim;
use function preg_match;
use function realpath;
use function rtrim;
use function sprintf;
use function str_contains;
use function trim;
use function unlink;

/**
 * Executes SQL files. Prefer idempotent SQL in apps.
 * When if_exists is true and no files match, the step succeeds as a no-op.
 */
final class SqlFileStep extends AbstractSetupStep
{
    /** Copied by RestoreOrchestrator; deleted after a successful import. */
    public const RESTORE_DUMP = 'var/site-backup/last-restore-dump.sql';

    /** 1.27 behaviour: the whole file through DBAL executeStatement() (memory grows with the dump). */
    public const IMPORTER_PDO = 'pdo';

    /** 1.28+: streamed through the `mysql` client ({@see DumpImporter}); constant memory, for large dumps. */
    public const IMPORTER_CLIENT = 'client';

    /**
     * @param list<string> $paths Absolute or project-relative paths / globs
     * @param BackupOperationLock|null $operationLock 1.37+: held for the whole import (every file, both importers), so a
     *                                                backup or restore never runs in the middle of it
     * @param EventDispatcherInterface|null $eventDispatcher 1.44+: receives {@see DatabaseImportedEvent} once a file was
     *                                                       imported (partial when the import failed or was stopped)
     * @param LoggerInterface|null $logger 1.44+: logs a listener of that event that throws
     */
    public function __construct(
        string $id,
        string $label,
        private readonly array $paths,
        private readonly bool $ifExists = false,
        private readonly mixed $connection = null,
        private readonly string $importer = self::IMPORTER_PDO,
        private readonly ?DumpImporter $dumpImporter = null,
        private readonly ?string $restoreMarkerPath = null,
        private readonly ?BackupOperationLock $operationLock = null,
        private readonly ?EventDispatcherInterface $eventDispatcher = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
        parent::__construct($id, $label);
    }

    public function isEnabled(SetupContext $ctx): bool
    {
        if (!$this->ifExists) {
            return true;
        }

        return $this->resolveFiles($ctx) !== [];
    }

    public function run(SetupContext $ctx, SetupStepInput $input): SetupStepResult
    {
        $fromAnswer = $ctx->getAnswer('sql_import_path');
        if (is_string($fromAnswer) && $fromAnswer !== '' && SqlImportPath::resolve($ctx->getProjectDir(), $fromAnswer) === null) {
            return SetupStepResult::fail('sql_import_path must be an existing .sql file inside var/site-backup/.');
        }

        $files = $this->resolveFiles($ctx);
        if ($files === []) {
            if ($this->ifExists) {
                return SetupStepResult::ok('No SQL files to import (skipped).');
            }

            return SetupStepResult::fail('No SQL files matched the configured paths.');
        }

        // 1.37+ (REQ-RUNTIME-003): one lock for every file, taken before anything is written (the retry is safe).
        try {
            $lock = $this->operationLock?->acquire();
        } catch (BackupAlreadyRunningException|OperationLockUnavailableException $e) {
            return SetupStepResult::fail(sprintf('SQL import not started: %s', $e->getMessage()));
        }

        $attempted = false;
        $partial   = true;
        try {
            $result  = $this->importLocked($ctx, $files, $lock, $attempted);
            $partial = !$result->isSuccess();

            return $result;
        } finally {
            // 1.44+: once per run, whatever the outcome.
            if ($attempted) {
                DatabaseImportedNotifier::notify($this->eventDispatcher, $this->logger, new DatabaseImportedEvent(DatabaseImportedEvent::SOURCE_SETUP_SQL_FILE, $this->getId(), $partial));
            }
            $lock?->release();
        }
    }

    /**
     * @param list<string> $files
     * @param bool $attempted set once the database may be written
     */
    private function importLocked(SetupContext $ctx, array $files, ?BackupOperationLockHandle $lock, bool &$attempted): SetupStepResult
    {
        // PP-D3-L1: an import writes the database (and its binary log): it closes the chains like a restore. Recorded
        // before anything is imported; when it cannot be recorded, nothing is imported.
        if ($this->restoreMarkerPath !== null) {
            try {
                RestoreMarker::write($this->restoreMarkerPath, new DateTimeImmutable(), 'sql_file', $this->getId());
            } catch (RuntimeException $e) {
                return SetupStepResult::fail($e->getMessage());
            }
        }

        if ($this->importer === self::IMPORTER_CLIENT) {
            return $this->importWithClient($ctx, $files, $lock, $attempted);
        }

        if ($this->connection === null || !is_object($this->connection) || !method_exists($this->connection, 'executeStatement')) {
            return SetupStepResult::fail(
                'SQL import requires a DBAL connection with executeStatement(). Wire doctrine.dbal.default_connection or use a console dump-import command instead.',
            );
        }

        $log     = [];
        $current = '';
        try {
            foreach ($files as $file) {
                $sql = file_get_contents($file);
                if ($sql === false || trim($sql) === '') {
                    $log[] = sprintf('skip empty: %s', $file);
                    continue;
                }
                $current = $file;
                $lock?->refresh();
                $attempted = true;
                $this->connection->executeStatement($sql);
                $log[] = sprintf('imported: %s', $file);
                $this->discardRestoreDump($ctx, $file);
            }

            return SetupStepResult::ok(sprintf('Imported %d SQL file(s).', count($files)), $log);
        } catch (Throwable $e) {
            // Driver messages quote the failing SQL (dump contents); only keep the SQLSTATE.
            return SetupStepResult::fail($this->safeErrorMessage($current, $e), $log);
        }
    }

    /**
     * @param list<string> $files
     * @param bool $attempted set once the client starts
     */
    private function importWithClient(SetupContext $ctx, array $files, ?BackupOperationLockHandle $lock, bool &$attempted): SetupStepResult
    {
        if (!$this->dumpImporter instanceof DumpImporter) {
            return SetupStepResult::fail('importer: client needs the mysql client importer (nowo_site_backup.backup.database.url).');
        }

        $log = [];
        foreach ($files as $file) {
            try {
                $this->dumpImporter->import($file, null, $lock, static function () use (&$attempted): void {
                    $attempted = true;
                });
            } catch (DumpFailedException|BackupAlreadyRunningException $e) {
                return SetupStepResult::fail(sprintf('SQL import failed for %s (%s).', basename($file), $e->getMessage()), $log);
            } catch (Throwable $e) {
                // 1.44+: a lost operation lock, a client killed by a signal…: a failed step, so the wizard stores and
                // shows it instead of staying "running" and importing again. The class only: the message is unknown.
                return SetupStepResult::fail(sprintf('SQL import failed for %s (%s).', basename($file), get_debug_type($e)), $log);
            }
            $log[] = sprintf('imported: %s', $file);
            $this->discardRestoreDump($ctx, $file);
        }

        return SetupStepResult::ok(sprintf('Imported %d SQL file(s).', count($files)), $log);
    }

    private function safeErrorMessage(string $file, Throwable $e): string
    {
        $state = preg_match('/SQLSTATE\[[0-9A-Z]{5}\]/', $e->getMessage(), $m) === 1 ? ' ' . $m[0] : '';

        return sprintf('SQL import failed for %s (%s%s); check the database server logs.', basename($file), (new ReflectionClass($e))->getShortName(), $state);
    }

    /**
     * The restore copy of the database dump is a plaintext copy of the whole DB: drop it once imported.
     */
    private function discardRestoreDump(SetupContext $ctx, string $file): void
    {
        $dump = realpath(rtrim($ctx->getProjectDir(), '/\\') . '/' . self::RESTORE_DUMP);
        if ($dump !== false && realpath($file) === $dump) {
            @unlink($dump);
        }
    }

    /**
     * @return list<string>
     */
    private function resolveFiles(SetupContext $ctx): array
    {
        $paths      = $this->paths;
        $fromAnswer = $ctx->getAnswer('sql_import_path');
        if (is_string($fromAnswer) && $fromAnswer !== '') {
            $confined = SqlImportPath::resolve($ctx->getProjectDir(), $fromAnswer);
            if ($confined !== null) {
                array_unshift($paths, $confined);
            }
        }

        $resolved = [];
        foreach ($paths as $path) {
            $path = $this->absolute($ctx, $path);
            if (str_contains($path, '*') || str_contains($path, '?')) {
                $matches = glob($path) ?: [];
                foreach ($matches as $match) {
                    if (is_file($match)) {
                        $resolved[] = $match;
                    }
                }
                continue;
            }
            if (is_file($path)) {
                $resolved[] = $path;
            } elseif (is_dir($path)) {
                $finder = (new Finder())->files()->in($path)->name('*.sql')->sortByName();
                foreach ($finder as $file) {
                    $resolved[] = $file->getPathname();
                }
            }
        }

        return array_values(array_unique($resolved));
    }

    private function absolute(SetupContext $ctx, string $path): string
    {
        if ($path !== '' && $path[0] === '/') {
            return $path;
        }

        return rtrim($ctx->getProjectDir(), '/\\') . '/' . ltrim($path, '/');
    }
}
