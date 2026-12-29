<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Retention;

use Nowo\SiteBackupBundle\Contract\RetentionSuspensionInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Asks the host's {@see RetentionSuspensionInterface} once for a run (1.44+, LH-PURGE-HOOKS): fail closed, nothing
 * cached. A hook that throws suspends the run and logs one warning (the exception class only).
 */
final class RetentionSuspension
{
    public static function isSuspended(?RetentionSuspensionInterface $hook, ?LoggerInterface $logger, string $action): bool
    {
        if (!$hook instanceof RetentionSuspensionInterface) {
            return false;
        }

        try {
            return $hook->suspended();
        } catch (Throwable $e) {
            $logger?->warning('SiteBackup: retention suspension check failed; the run deletes nothing.', ['bundle' => 'site_backup', 'action' => $action, 'exception' => $e::class]);

            return true;
        }
    }
}
