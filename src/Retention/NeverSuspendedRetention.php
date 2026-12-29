<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Retention;

use Nowo\SiteBackupBundle\Contract\RetentionSuspensionInterface;

/**
 * Default {@see RetentionSuspensionInterface} (1.44+): the retention is never suspended (the 1.43 behaviour).
 */
final class NeverSuspendedRetention implements RetentionSuspensionInterface
{
    public function suspended(): bool
    {
        return false;
    }
}
