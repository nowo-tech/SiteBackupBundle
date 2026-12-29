<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Event;

use Nowo\SiteBackupBundle\Service\SiteBackupManager;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * The bundle ran a database import from a dump or a backup chain (1.44+): `restoreChain()` (and so
 * `nowo:site-backup:restore-chain`), `nowo:site-backup:db-import` and the setup wizard's SQL file step.
 *
 * Dispatched once the import ran, and also when it stopped after the client started ({@see isPartial()}): the database
 * may differ from what a cache holds, so listeners invalidate. "Partial" is conservative: a connection the server
 * refused is announced too. Nothing is sent when the PHP process itself is killed. Not dispatched when the database was not touched
 * (operation lock busy, restore marker not writable, no or a missing file, a refused client, an invalid URL, a chain
 * without a database step or that fails its checks before it changes anything). Exception: a chain
 * restore whose client is refused inside its database step is announced as partial.
 *
 * `restore_chain` and `setup_sql_file` are sent while the operation lock is held: a listener that starts a backup then
 * is refused.
 *
 * It reaches the listeners of its own process only. `db-import` and `restore-chain` are CLI processes: to reach
 * long-lived workers (FrankenPHP), a listener writes a shared version or marker that the workers compare.
 * A listener that throws never changes the result of the import; the failure is logged with the exception class only.
 * Carries no SQL, paths, credentials or row data.
 */
final class DatabaseImportedEvent extends Event
{
    /** {@see SiteBackupManager::restoreChain()} (reference: the head backup id). */
    public const SOURCE_RESTORE_CHAIN = 'restore_chain';

    /** `nowo:site-backup:db-import` (reference: the dump file's basename). */
    public const SOURCE_DB_IMPORT = 'db_import';

    /** The setup wizard's `sql_file` step (reference: the step id). */
    public const SOURCE_SETUP_SQL_FILE = 'setup_sql_file';

    public function __construct(
        private readonly string $source,
        private readonly string $reference,
        private readonly bool $partial = false,
        private readonly ?string $actor = null,
    ) {
    }

    public function getSource(): string
    {
        return $this->source;
    }

    public function getReference(): string
    {
        return $this->reference;
    }

    /** True when the import failed: the database may be changed and not consistent. */
    public function isPartial(): bool
    {
        return $this->partial;
    }

    public function getActor(): ?string
    {
        return $this->actor;
    }
}
