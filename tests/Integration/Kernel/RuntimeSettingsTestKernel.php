<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Integration\Kernel;

use Nowo\SiteBackupBundle\NowoSiteBackupBundle;
use Nowo\SiteBackupBundle\Settings\SiteBackupConfigProviderInterface;
use Nowo\SiteBackupBundle\Tests\Support\Settings\MutableConfigProvider;
use Nowo\SiteBackupBundle\Tests\Unit\RecordingLogger;
use Nowo\UiKitBundle\NowoUiKitBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/**
 * REQ-RUNTIME-004 host (1.40): the bundle with the given nowo_site_backup configuration and, with `$hostOverride`, a
 * host provider aliased over the settings port (as a host with its own database-backed provider would).
 */
final class RuntimeSettingsTestKernel extends Kernel
{
    use MicroKernelTrait;

    /**
     * @param array<string, mixed> $siteBackup extra nowo_site_backup configuration
     */
    public function __construct(private readonly string $baseDir, private readonly bool $hostOverride, private readonly array $siteBackup = [])
    {
        parent::__construct('test', false);
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new TwigBundle();
        yield new NowoUiKitBundle();
        yield new NowoSiteBackupBundle();
    }

    public function getProjectDir(): string
    {
        return $this->baseDir;
    }

    public function getCacheDir(): string
    {
        return $this->baseDir . '/cache';
    }

    public function getLogDir(): string
    {
        return $this->baseDir . '/log';
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret'               => 'integration-secret',
            'test'                 => true,
            'http_method_override' => false,
            'session'              => ['storage_factory_id' => 'session.storage.factory.mock_file'],
            'csrf_protection'      => true,
            'form'                 => ['csrf_protection' => true],
        ]);
        $container->extension('nowo_site_backup', ['security' => ['allow_unauthenticated' => true]] + $this->siteBackup);
        $services = $container->services();
        $services->set(RuntimeSettingsEnvVarLoader::class)->tag('container.env_var_loader');
        $services->set('logger', RecordingLogger::class)->public();
        if ($this->hostOverride) {
            $services->set(MutableConfigProvider::class)->public();
            // REQ-RUNTIME-004 rule 4: the host overrides the port by alias, nothing else.
            $services->alias(SiteBackupConfigProviderInterface::class, MutableConfigProvider::class)->public();
        }
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
    }
}
