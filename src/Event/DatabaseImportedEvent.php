<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Event;

use Nowo\SiteBackupBundle\Service\SiteBackupManager;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * The bundle wrote the database from a dump or a backup chain (1.44+): `restoreChain()` (and so
 * `nowo:site-backup:restore-chain`), `nowo:site-backup:db-import` and the setup wizard's SQL file step.
 *
 * Dispatched once the import ran, and also when it failed after it may have written something ({@see isPartial()}):
 * the database may differ from what any process cache holds, so listeners invalidate (e.g. Instance Settings / Cookie
 * Consent process snapshots) without a CLI step. Not dispatched when the run never reached the import (operation lock
 * busy, restore marker not writable, no file matched, a chain that fails its checks before it changes anything).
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
