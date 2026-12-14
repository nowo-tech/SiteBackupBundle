<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Settings;

use function array_filter;
use function array_keys;

/**
 * Declared env-style settings of the bundle (REQ-RUNTIME-004 rule 5), the same list as the "Runtime settings" table
 * in docs/CONFIGURATION.md (a test keeps both in sync).
 *
 * Runtime settings (`env_only` false) are served by {@see SiteBackupConfigProviderInterface} and may come from the
 * database. Env-only settings (`env_only` true) are never read from a database (rule 6): connection URLs and
 * credentials, the backup signing key, the panel password hash and the setup token (the panel and the setup wizard
 * must work while the database is missing or being restored), security controls, and compile-time wiring.
 *
 * `key` is the Instance Settings field name (section {@see self::SECTION}) for runtime settings and the configuration
 * path for env-only ones; `config` is the `nowo_site_backup` configuration path; `env` is the environment variable
 * the recipe / documentation uses (null when the host chooses it in its YAML).
 */
final class SiteBackupSettings
{
    /** Instance Settings section name (key prefix `site_backup.`). */
    public const SECTION = 'site_backup';

    public const PROCESS_TIMEOUT               = 'process_timeout';
    public const RETENTION_KEEP_LAST           = 'retention_keep_last';
    public const RETENTION_MAX_AGE_DAYS        = 'retention_max_age_days';
    public const DRILL_RECORD_TABLE_STATS      = 'drill_record_table_stats';
    public const DRILL_STATS_LOCK_WAIT_TIMEOUT = 'drill_stats_lock_wait_timeout';

    /**
     * Every env-style setting: type, default, secret, env_only, configuration path and environment variable.
     *
     * @var array<string, array{type: string, default: bool|int|list<string>|string|null, secret: bool, env_only: bool, config: string, env: string|null}>
     */
    public const SETTINGS = [
        self::PROCESS_TIMEOUT                              => ['type' => 'int', 'default' => SiteBackupConfig::DEFAULT_PROCESS_TIMEOUT, 'secret' => false, 'env_only' => false, 'config' => 'process_timeout', 'env' => null],
        self::RETENTION_KEEP_LAST                          => ['type' => 'int', 'default' => null, 'secret' => false, 'env_only' => false, 'config' => 'backup.retention.keep_last', 'env' => null],
        self::RETENTION_MAX_AGE_DAYS                       => ['type' => 'int', 'default' => null, 'secret' => false, 'env_only' => false, 'config' => 'backup.retention.max_age_days', 'env' => null],
        self::DRILL_RECORD_TABLE_STATS                     => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => false, 'config' => 'backup.drill.record_table_stats', 'env' => null],
        self::DRILL_STATS_LOCK_WAIT_TIMEOUT                => ['type' => 'int', 'default' => SiteBackupConfig::DEFAULT_STATS_LOCK_WAIT_TIMEOUT, 'secret' => false, 'env_only' => false, 'config' => 'backup.drill.stats_lock_wait_timeout', 'env' => null],
        'runtime_settings.source'                          => ['type' => 'string', 'default' => 'config', 'secret' => false, 'env_only' => true, 'config' => 'runtime_settings.source', 'env' => null],
        'runtime_settings.max_process_timeout'             => ['type' => 'int', 'default' => null, 'secret' => false, 'env_only' => true, 'config' => 'runtime_settings.max_process_timeout', 'env' => null],
        'runtime_settings.allow_store_retention'           => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'config' => 'runtime_settings.allow_store_retention', 'env' => null],
        'backup.database.url'                              => ['type' => 'url', 'default' => '%env(default::DATABASE_URL)%', 'secret' => true, 'env_only' => true, 'config' => 'backup.database.url', 'env' => 'DATABASE_URL'],
        'backup.database.binlog_url'                       => ['type' => 'url', 'default' => null, 'secret' => true, 'env_only' => true, 'config' => 'backup.database.binlog_url', 'env' => null],
        'backup.database.binlog_fallback_to_database_url'  => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'config' => 'backup.database.binlog_fallback_to_database_url', 'env' => null],
        'backup.database.restore_url'                      => ['type' => 'url', 'default' => null, 'secret' => true, 'env_only' => true, 'config' => 'backup.database.restore_url', 'env' => null],
        'backup.database.restore_fallback_to_database_url' => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'config' => 'backup.database.restore_fallback_to_database_url', 'env' => null],
        'backup.drill.database_url'                        => ['type' => 'url', 'default' => null, 'secret' => true, 'env_only' => true, 'config' => 'backup.drill.database_url', 'env' => null],
        'backup.drill.skip_binlog'                         => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'config' => 'backup.drill.skip_binlog', 'env' => null],
        'backup.drill.tolerate_tables'                     => ['type' => 'list', 'default' => [], 'secret' => false, 'env_only' => true, 'config' => 'backup.drill.tolerate_tables', 'env' => null],
        'backup.drill.remote.prefix'                       => ['type' => 'string', 'default' => '', 'secret' => false, 'env_only' => true, 'config' => 'backup.drill.remote.prefix', 'env' => null],
        'backup.drill.remote.max_archive_bytes'            => ['type' => 'int', 'default' => 53_687_091_200, 'secret' => false, 'env_only' => true, 'config' => 'backup.drill.remote.max_archive_bytes', 'env' => null],
        'backup.drill.remote.download_timeout'             => ['type' => 'int', 'default' => 3600, 'secret' => false, 'env_only' => true, 'config' => 'backup.drill.remote.download_timeout', 'env' => null],
        'backup.drill.remote.approval_max_ttl'             => ['type' => 'int', 'default' => 900, 'secret' => false, 'env_only' => true, 'config' => 'backup.drill.remote.approval_max_ttl', 'env' => null],
        'setup.cold_start.mysql_host'                      => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'config' => 'setup.cold_start.mysql_host', 'env' => 'MYSQL_HOST'],
        'setup.cold_start.mysql_port'                      => ['type' => 'int', 'default' => 3306, 'secret' => false, 'env_only' => true, 'config' => 'setup.cold_start.mysql_port', 'env' => null],
        'setup.cold_start.mysql_user'                      => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'config' => 'setup.cold_start.mysql_user', 'env' => 'MYSQL_USER'],
        'setup.cold_start.mysql_password'                  => ['type' => 'string', 'default' => null, 'secret' => true, 'env_only' => true, 'config' => 'setup.cold_start.mysql_password', 'env' => 'MYSQL_PASSWORD'],
        'setup.cold_start.mysql_database'                  => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'config' => 'setup.cold_start.mysql_database', 'env' => 'MYSQL_DATABASE'],
        'backup.signing.secret_key'                        => ['type' => 'string', 'default' => null, 'secret' => true, 'env_only' => true, 'config' => 'backup.signing.secret_key', 'env' => 'SITE_BACKUP_SIGNING_KEY'],
        'backup.signing.key_id'                            => ['type' => 'string', 'default' => 'default', 'secret' => false, 'env_only' => true, 'config' => 'backup.signing.key_id', 'env' => 'SITE_BACKUP_SIGNING_KEY_ID'],
        'backup.signing.public_keys'                       => ['type' => 'map', 'default' => [], 'secret' => false, 'env_only' => true, 'config' => 'backup.signing.public_keys', 'env' => null],
        'backup.signing.required'                          => ['type' => 'bool', 'default' => null, 'secret' => false, 'env_only' => true, 'config' => 'backup.signing.required', 'env' => null],
        'security.password_hash'                           => ['type' => 'string', 'default' => null, 'secret' => true, 'env_only' => true, 'config' => 'security.password_hash', 'env' => 'SITE_BACKUP_PASSWORD_HASH'],
        'setup.setup_token'                                => ['type' => 'string', 'default' => null, 'secret' => true, 'env_only' => true, 'config' => 'setup.setup_token', 'env' => 'SITE_SETUP_TOKEN'],
        'security.password_protection'                     => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'config' => 'security.password_protection', 'env' => null],
        'security.allow_unauthenticated'                   => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'config' => 'security.allow_unauthenticated', 'env' => null],
        'security.login_throttle.enabled'                  => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'config' => 'security.login_throttle.enabled', 'env' => null],
        'security.login_throttle.limit'                    => ['type' => 'int', 'default' => 5, 'secret' => false, 'env_only' => true, 'config' => 'security.login_throttle.limit', 'env' => null],
        'security.login_throttle.interval'                 => ['type' => 'string', 'default' => '15 minutes', 'secret' => false, 'env_only' => true, 'config' => 'security.login_throttle.interval', 'env' => null],
        'security_guard.enabled'                           => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'config' => 'security_guard.enabled', 'env' => null],
        'security_guard.app_secret'                        => ['type' => 'string', 'default' => null, 'secret' => true, 'env_only' => true, 'config' => 'security_guard.app_secret', 'env' => 'APP_SECRET'],
        'security_guard.app_secret_min_length'             => ['type' => 'int', 'default' => 16, 'secret' => false, 'env_only' => true, 'config' => 'security_guard.app_secret_min_length', 'env' => null],
        'setup.allow_without_token'                        => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'config' => 'setup.allow_without_token', 'env' => null],
        'backup.extract_limits.max_bytes'                  => ['type' => 'int', 'default' => 107_374_182_400, 'secret' => false, 'env_only' => true, 'config' => 'backup.extract_limits.max_bytes', 'env' => null],
        'backup.extract_limits.max_entries'                => ['type' => 'int', 'default' => 200_000, 'secret' => false, 'env_only' => true, 'config' => 'backup.extract_limits.max_entries', 'env' => null],
        'backup.extract_limits.max_ratio'                  => ['type' => 'int', 'default' => 200, 'secret' => false, 'env_only' => true, 'config' => 'backup.extract_limits.max_ratio', 'env' => null],
        'restore.stale_after_seconds'                      => ['type' => 'int', 'default' => null, 'secret' => false, 'env_only' => true, 'config' => 'restore.stale_after_seconds', 'env' => null],
        'setup.progress_cache_ttl'                         => ['type' => 'int', 'default' => 86_400, 'secret' => false, 'env_only' => true, 'config' => 'setup.progress_cache_ttl', 'env' => null],
        'setup.worker_memo.schema_probe_ttl'               => ['type' => 'int', 'default' => 60, 'secret' => false, 'env_only' => true, 'config' => 'setup.worker_memo.schema_probe_ttl', 'env' => null],
        'setup.worker_memo.progress_ddl_ttl'               => ['type' => 'int', 'default' => 3600, 'secret' => false, 'env_only' => true, 'config' => 'setup.worker_memo.progress_ddl_ttl', 'env' => null],
        'bump_time_limit'                                  => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'config' => 'bump_time_limit', 'env' => null],
        'bump_time_limit_seconds'                          => ['type' => 'int', 'default' => null, 'secret' => false, 'env_only' => true, 'config' => 'bump_time_limit_seconds', 'env' => null],
        'backup.database.dumper'                           => ['type' => 'string', 'default' => 'command', 'secret' => false, 'env_only' => true, 'config' => 'backup.database.dumper', 'env' => null],
        'backup.storage_dir'                               => ['type' => 'string', 'default' => '%kernel.project_dir%/var/site-backup/archives', 'secret' => false, 'env_only' => true, 'config' => 'backup.storage_dir', 'env' => null],
        'backup.work_dir'                                  => ['type' => 'string', 'default' => '%kernel.project_dir%/var/site-backup/work', 'secret' => false, 'env_only' => true, 'config' => 'backup.work_dir', 'env' => null],
        'backup.remote.flysystem_storage'                  => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'config' => 'backup.remote.flysystem_storage', 'env' => null],
        'setup.locale.enabled'                             => ['type' => 'list', 'default' => ['en'], 'secret' => false, 'env_only' => true, 'config' => 'setup.locale.enabled', 'env' => null],
    ];

    /**
     * The declared settings (same as {@see self::SETTINGS}), for a host settings screen or a generic seed.
     *
     * @return array<string, array{type: string, default: bool|int|list<string>|string|null, secret: bool, env_only: bool, config: string, env: string|null}>
     */
    public static function settings(): array
    {
        return self::SETTINGS;
    }

    /**
     * Keys served by {@see SiteBackupConfigProviderInterface} (the settings that may come from the database).
     *
     * @return list<string>
     */
    public static function runtimeKeys(): array
    {
        return array_keys(array_filter(self::SETTINGS, static fn (array $s): bool => !$s['env_only']));
    }
}
