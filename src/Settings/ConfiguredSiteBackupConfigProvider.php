<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Settings;

/**
 * {@see SiteBackupConfigProviderInterface} that reads only the bundle configuration (and the env variables it names):
 * the 1.39 behaviour, and the default unless the host opts in to `runtime_settings.source: instance_settings` or
 * aliases the port to its own provider.
 *
 * The arguments are the raw configuration values. An `%env()%` placeholder is resolved when the service is built, at
 * runtime, so `%env(int:SITE_BACKUP_PROCESS_TIMEOUT)%` gives its value instead of the 0 a compile-time `(int)` cast gave
 * before 1.40 (REQ-RUNTIME-004 rule 3). The values are fixed for the process (env and YAML), so the provider builds its
 * settings once. Immutable and stateless: worker-safe.
 */
final readonly class ConfiguredSiteBackupConfigProvider implements SiteBackupConfigProviderInterface
{
    private SiteBackupConfig $config;

    public function __construct(
        mixed $processTimeout = SiteBackupConfig::DEFAULT_PROCESS_TIMEOUT,
        mixed $retentionKeepLast = null,
        mixed $retentionMaxAgeDays = null,
        mixed $recordTableStats = false,
        mixed $statsLockWaitTimeout = SiteBackupConfig::DEFAULT_STATS_LOCK_WAIT_TIMEOUT,
        mixed $maxProcessTimeout = null,
        mixed $allowStoreRetention = false,
    ) {
        $this->config = new SiteBackupConfig($processTimeout, $retentionKeepLast, $retentionMaxAgeDays, $recordTableStats, $statsLockWaitTimeout, processTimeoutCeiling: $maxProcessTimeout, allowStoreRetention: $allowStoreRetention);
    }

    /**
     * The configured settings.
     */
    public function current(): SiteBackupConfig
    {
        return $this->config;
    }
}
