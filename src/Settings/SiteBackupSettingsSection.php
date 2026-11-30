<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Settings;

use Nowo\InstanceSettingsBundle\Section\AbstractSettingsSection;
use Nowo\InstanceSettingsBundle\Section\SettingField;
use Symfony\Component\Validator\Constraints\Range;

/**
 * The `site_backup` Instance Settings section (1.40, REQ-RUNTIME-004): the runtime settings of
 * {@see SiteBackupSettings} that may come from the database. Registered only with
 * `runtime_settings.source: instance_settings`. Every field left empty falls back to the bundle configuration
 * ({@see InstanceSettingsSiteBackupConfigProvider}). No secret and no URL: those settings are env-only.
 */
final class SiteBackupSettingsSection extends AbstractSettingsSection
{
    public const TRANSLATION_DOMAIN = 'NowoSiteBackupBundle';

    /**
     * `site_backup`.
     */
    public function getName(): string
    {
        return SiteBackupSettings::SECTION;
    }

    /**
     * Section title key.
     */
    public function getLabel(): string
    {
        return 'settings.label';
    }

    /**
     * `NowoSiteBackupBundle`.
     */
    public function getTranslationDomain(): string
    {
        return self::TRANSLATION_DOMAIN;
    }

    /**
     * Intro key.
     */
    public function getIntro(): string
    {
        return 'settings.intro';
    }

    /**
     * `tabler:database-export`.
     */
    public function getIcon(): string
    {
        return 'tabler:database-export';
    }

    /**
     * Fields in form order; numeric ranges match the clamps of {@see SiteBackupConfig}. 1.40 (audit ZFL): the stored
     * values are further bounded by the configuration in {@see SiteBackupConfig::with()} (timeout ceiling, retention
     * floor, lock wait cap).
     *
     * @return iterable<SettingField>
     */
    public function getFields(): iterable
    {
        yield SettingField::int(SiteBackupSettings::PROCESS_TIMEOUT, null, 'settings.process_timeout', 'settings.process_timeout_help', constraints: [new Range(min: SiteBackupConfig::MIN_PROCESS_TIMEOUT, max: SiteBackupConfig::MAX_PROCESS_TIMEOUT)]);
        yield SettingField::int(SiteBackupSettings::RETENTION_KEEP_LAST, null, 'settings.retention_keep_last', 'settings.retention_help', constraints: [new Range(min: 1, max: SiteBackupConfig::MAX_RETENTION)]);
        yield SettingField::int(SiteBackupSettings::RETENTION_MAX_AGE_DAYS, null, 'settings.retention_max_age_days', 'settings.retention_help', constraints: [new Range(min: 1, max: SiteBackupConfig::MAX_RETENTION)]);
        yield SettingField::choice(SiteBackupSettings::DRILL_RECORD_TABLE_STATS, [
            'settings.record_table_stats_on'  => 'true',
            'settings.record_table_stats_off' => 'false',
        ], null, 'settings.record_table_stats', 'settings.record_table_stats_help');
        yield SettingField::int(SiteBackupSettings::DRILL_STATS_LOCK_WAIT_TIMEOUT, null, 'settings.stats_lock_wait_timeout', 'settings.stats_lock_wait_timeout_help', constraints: [new Range(min: SiteBackupConfig::MIN_STATS_LOCK_WAIT_TIMEOUT, max: SiteBackupConfig::MAX_STATS_LOCK_WAIT_TIMEOUT)]);
    }
}
