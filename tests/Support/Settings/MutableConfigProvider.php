<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Support\Settings;

use Nowo\SiteBackupBundle\Settings\SiteBackupConfig;
use Nowo\SiteBackupBundle\Settings\SiteBackupConfigProviderInterface;

/**
 * A host's own provider (REQ-RUNTIME-004 rule 4): the test changes `$config` between uses, as a host whose settings
 * live in its database would. Counts the calls (the bundle asks on every use, never once at build time).
 */
final class MutableConfigProvider implements SiteBackupConfigProviderInterface
{
    public SiteBackupConfig $config;

    public int $calls = 0;

    public function __construct()
    {
        $this->config = new SiteBackupConfig();
    }

    public function current(): SiteBackupConfig
    {
        ++$this->calls;

        return $this->config;
    }
}
