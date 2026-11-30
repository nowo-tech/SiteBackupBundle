<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Settings;

/**
 * Decorator of {@see SiteBackupConfigProviderInterface} (1.40, audit ZFL-v-I3 / ZFL-v-L2): caps the `process_timeout`
 * of whatever provider serves the port (the configured one, Instance Settings or a host alias) at the env-only ceiling
 * `runtime_settings.max_process_timeout` (default: the configured `process_timeout`).
 *
 * With every provider bounded, the stale-restore window can be computed from the configuration alone (no store read on
 * the per-request restore gate), and the operation lock TTL always covers the timeout in use. Stateless: worker-safe.
 */
final readonly class BoundedSiteBackupConfigProvider implements SiteBackupConfigProviderInterface
{
    public function __construct(
        private SiteBackupConfigProviderInterface $inner,
        private SiteBackupConfigProviderInterface $configured,
    ) {
    }

    /**
     * The inner provider's settings, `process_timeout` capped at the configured ceiling.
     */
    public function current(): SiteBackupConfig
    {
        return $this->inner->current()->boundedBy($this->configured->current());
    }
}
