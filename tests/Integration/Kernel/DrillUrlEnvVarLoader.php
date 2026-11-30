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

    /** 1.39.1: a value of only white space. */
    public const BLANK = 'NOWO_SITE_BACKUP_TEST_DRILL_URL_BLANK';

    /** 1.39.1: the fallback flags as env vars (%env(bool:...)%). */
    public const FLAG_ON = 'NOWO_SITE_BACKUP_TEST_FALLBACK_ON';

    public const FLAG_OFF = 'NOWO_SITE_BACKUP_TEST_FALLBACK_OFF';

    /** ZFF-I3: the live URL as an env var (the realistic %env(DATABASE_URL)%). */
    public const LIVE = 'NOWO_SITE_BACKUP_TEST_LIVE_URL';

    /** ZFF-L1: the live account with other text (another database, the default port, query parameters). */
    public const SAME_ACCOUNT = 'NOWO_SITE_BACKUP_TEST_DRILL_URL_SAME_ACCOUNT';

    public const SAME_ACCOUNT_URL = 'mysql://app:test-only@db:3306/nowo_drill?serverVersion=8.0.32';

    public const LIVE_URL = 'mysql://app:test-only@db/beacon';

    public const DRILL_URL = 'mysql://drill:test-only@db/beacon_drill';

    public function loadEnvVars(): array
    {
        return [self::SET => self::DRILL_URL, self::EMPTY => '', self::BLANK => " \t", self::FLAG_ON => 'true', self::FLAG_OFF => 'false', self::LIVE => self::LIVE_URL, self::SAME_ACCOUNT => self::SAME_ACCOUNT_URL];
    }
}
