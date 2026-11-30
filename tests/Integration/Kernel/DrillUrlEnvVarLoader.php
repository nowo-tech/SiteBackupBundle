<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Integration\Kernel;

use Symfony\Component\DependencyInjection\EnvVarLoaderInterface;

/**
 * Host env vars of the drill / binlog / restore accounts (1.39+). UNSET is never provided: %env(default::UNSET)% is null.
 */
final class DrillUrlEnvVarLoader implements EnvVarLoaderInterface
{
    public const SET = 'NOWO_SITE_BACKUP_TEST_DRILL_URL';

    public const EMPTY = 'NOWO_SITE_BACKUP_TEST_DRILL_URL_EMPTY';

    public const UNSET = 'NOWO_SITE_BACKUP_TEST_DRILL_URL_UNSET';

    public const LIVE_URL = 'mysql://app:test-only@db/beacon';

    public const DRILL_URL = 'mysql://drill:test-only@db/beacon_drill';

    public function loadEnvVars(): array
    {
        return [self::SET => self::DRILL_URL, self::EMPTY => ''];
    }
}
