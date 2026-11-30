<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Settings;

use Nowo\InstanceSettingsBundle\Settings\InstanceSettingsInterface;
use Psr\Log\LoggerInterface;
use Throwable;

use function implode;

/**
 * {@see SiteBackupConfigProviderInterface} over the `site_backup` Instance Settings section
 * ({@see SiteBackupSettingsSection}); every field left empty falls back to the bundle configuration
 * ({@see ConfiguredSiteBackupConfigProvider}). Selected with `runtime_settings.source: instance_settings`.
 *
 * - Only the runtime settings of {@see SiteBackupSettings::runtimeKeys()} are read. A value stored under an env-only
 *   key (a connection URL, the signing key, the password hash, a security switch) is never read: those settings are
 *   not on the port.
 * - Every value is validated again by {@see SiteBackupConfig::with()}: an invalid timeout keeps the configured one, an
 *   invalid retention turns the retention off (nothing deleted). The rejected keys are logged, never their values.
 *
 * Reads the store on every call and keeps nothing (Instance Settings memoizes per request and clears its memo when a
 * section is saved), so a saved value applies to the next use, in FPM and in worker mode. A store that cannot be read
 * (no database yet, a restore replacing it) never breaks a backup, a restore or the setup wizard: the bundle
 * configuration applies and a warning with the exception class only is logged on the `site_backup` channel.
 */
final readonly class InstanceSettingsSiteBackupConfigProvider implements SiteBackupConfigProviderInterface
{
    public function __construct(
        private InstanceSettingsInterface $settings,
        private SiteBackupConfigProviderInterface $fallback,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Stored values over the bundle configuration.
     */
    public function current(): SiteBackupConfig
    {
        $fallback = $this->fallback->current();

        try {
            $config = $fallback->with(
                processTimeout: $this->value(SiteBackupSettings::PROCESS_TIMEOUT),
                retentionKeepLast: $this->value(SiteBackupSettings::RETENTION_KEEP_LAST),
                retentionMaxAgeDays: $this->value(SiteBackupSettings::RETENTION_MAX_AGE_DAYS),
                recordTableStats: $this->value(SiteBackupSettings::DRILL_RECORD_TABLE_STATS),
                statsLockWaitTimeout: $this->value(SiteBackupSettings::DRILL_STATS_LOCK_WAIT_TIMEOUT),
            );
        } catch (Throwable $e) {
            // The exception class only: a store error message is not needed and could quote a value or a DSN.
            $this->logger?->warning('SiteBackup settings could not be read from the instance settings ({exception_class}); using the bundle configuration.', ['exception_class' => $e::class]);

            return $fallback;
        }

        if ($config->invalidSettings() !== $fallback->invalidSettings()) {
            $this->logger?->warning('SiteBackup: invalid site_backup instance settings ignored or clamped: {keys}.', ['keys' => implode(', ', $config->invalidSettings())]);
        }

        return $config;
    }

    private function value(string $field): bool|float|int|string|null
    {
        return $this->settings->get(SiteBackupSettings::SECTION . '.' . $field);
    }
}
