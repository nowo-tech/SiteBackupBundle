<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Contract;

use Nowo\SiteBackupBundle\Exception\BackupDeletionRefusedException;
use Nowo\SiteBackupBundle\Retention\NeverSuspendedRetention;

/**
 * Host hook that suspends the backup retention (1.44+, LH-PURGE-HOOKS).
 *
 * A local retention run (after a backup) and a manual delete ask once, under the operation lock they hold. A remote
 * prune holds no operation lock: it asks again before each archive it deletes. The answer is never kept. While it is
 * true no backup is pruned and every manual delete through the bundle is refused with
 * {@see BackupDeletionRefusedException}. A hook that throws counts as suspended (fail closed).
 *
 * The answer and the delete after it are not atomic: a hold placed in between does not save the archive a remote prune
 * is deleting at that moment, nor the backups of a local run that already has its answer. Place the hold, then wait for
 * the running backups and prunes to end. Deletes made outside the bundle (a bucket lifecycle rule, the host's own
 * deletes) never ask.
 *
 * Default: {@see NeverSuspendedRetention} (never suspended). Alias this interface to
 * your service to replace it.
 */
interface RetentionSuspensionInterface
{
    /** Whether the retention (keep_last, max_age_days) is suspended now: no backup is pruned. */
    public function suspended(): bool;
}
