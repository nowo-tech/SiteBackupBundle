<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Settings;

/**
 * Source of the runtime settings of the bundle (1.40, REQ-RUNTIME-004): the subprocess timeout
 * (`process_timeout`), the local retention (`backup.retention.keep_last` / `max_age_days`) and the table statistics
 * (`backup.drill.record_table_stats` / `stats_lock_wait_timeout`). The full list, env-only settings included, is
 * {@see SiteBackupSettings::SETTINGS}.
 *
 * The bundle asks the port on every use (each subprocess, each backup, each retention pass, each statistics query),
 * never once when the container is built, so a changed value applies to the next use without a cache clear or a
 * worker restart. The returned {@see SiteBackupConfig} validates and clamps every value itself: an implementation is
 * never trusted (rule 9), and an invalid retention deletes nothing.
 *
 * Default implementations: {@see ConfiguredSiteBackupConfigProvider} (bundle configuration and env, the 1.39
 * behaviour) and, when the host sets `runtime_settings.source: instance_settings`,
 * {@see InstanceSettingsSiteBackupConfigProvider} (the `site_backup` Instance Settings section over the bundle
 * configuration). A host serves the settings from its own store by aliasing this interface to its service.
 *
 * Connection URLs, credentials, signing keys, the panel password hash, the setup token and every security switch are
 * env-only: they are not on this port and never come from a database. An implementation must be worker-safe: do not
 * memoize across requests, or reset the memo with `kernel.reset`.
 */
interface SiteBackupConfigProviderInterface
{
    /**
     * Effective settings for a use happening now.
     */
    public function current(): SiteBackupConfig;
}
