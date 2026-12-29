<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Contract;

use Nowo\SiteBackupBundle\Exception\BackupDeletionRefusedException;
use Nowo\SiteBackupBundle\Retention\NeverSuspendedRetention;

/**
 * Host hook that suspends the backup retention (1.44+, LH-PURGE-HOOKS).
 *
 * Asked once per run (a local retention run after a backup, a remote prune, a manual delete), after the operation lock
 * the run already takes; the answer is never kept between runs. While it answers true no backup is pruned and every
 * manual delete through the bundle is refused with {@see BackupDeletionRefusedException}.
 * A hook that throws counts as suspended (fail closed).
 *
 * Default: {@see NeverSuspendedRetention} (never suspended). Alias this interface to
 * your service to replace it.
 */
interface RetentionSuspensionInterface
{
    /** Whether the retention (keep_last, max_age_days) is suspended now: no backup is pruned. */
    public function suspended(): bool;
}
