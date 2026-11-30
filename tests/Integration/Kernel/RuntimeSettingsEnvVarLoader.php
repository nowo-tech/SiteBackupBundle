<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Integration\Kernel;

use Symfony\Component\DependencyInjection\EnvVarLoaderInterface;

/**
 * Host env vars of the REQ-RUNTIME-004 kernel test (1.40): integers given as env strings.
 */
final class RuntimeSettingsEnvVarLoader implements EnvVarLoaderInterface
{
    public const PROCESS_TIMEOUT = 'NOWO_SITE_BACKUP_TEST_PROCESS_TIMEOUT';

    public const KEEP_LAST = 'NOWO_SITE_BACKUP_TEST_KEEP_LAST';

    public const LOCK_WAIT = 'NOWO_SITE_BACKUP_TEST_LOCK_WAIT';

    public function loadEnvVars(): array
    {
        return [self::PROCESS_TIMEOUT => '900', self::KEEP_LAST => '2', self::LOCK_WAIT => '8'];
    }
}
