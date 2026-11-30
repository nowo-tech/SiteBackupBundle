<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Integration\Kernel;

use Nowo\SiteBackupBundle\NowoSiteBackupBundle;
use Nowo\SiteBackupBundle\Tests\Unit\RecordingLogger;
use Nowo\UiKitBundle\NowoUiKitBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/**
 * Minimal host whose backup.drill.database_url (and binlog_url / restore_url) is a literal or an env placeholder.
 */
final class DrillUrlTestKernel extends Kernel
{
    use MicroKernelTrait;

    /**
     * @param array<string, mixed> $database extra backup.database settings (1.39.1: the fallback flags, binaries)
     */
    public function __construct(private readonly string $baseDir, private readonly ?string $accountUrl, private readonly string $liveUrl = DrillUrlEnvVarLoader::LIVE_URL, private readonly array $database = [])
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
            // The panel refuses to compile without form CSRF (CsrfProtectionPass).
            'session'         => ['storage_factory_id' => 'session.storage.factory.mock_file'],
            'csrf_protection' => true,
            'form'            => ['csrf_protection' => true],
        ]);
        $container->extension('nowo_site_backup', [
            'security' => ['allow_unauthenticated' => true],
            'backup'   => [
                'database' => [
                    'dumper'      => 'builtin',
                    'url'         => $this->liveUrl,
                    'binlog_url'  => $this->accountUrl,
                    'restore_url' => $this->accountUrl,
                ] + $this->database,
                'drill' => ['database_url' => $this->accountUrl],
            ],
        ]);
        $container->services()->set(DrillUrlEnvVarLoader::class)->tag('container.env_var_loader');
        // 1.39.1: the fallback notices are asserted on this logger.
        $container->services()->set('logger', RecordingLogger::class)->public();
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
    }
}
