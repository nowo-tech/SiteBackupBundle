<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Integration\Switches;

use Nowo\SiteBackupBundle\NowoSiteBackupBundle;
use Nowo\UiKitBundle\NowoUiKitBundle;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

use function str_starts_with;
use function sys_get_temp_dir;

/**
 * Application kernel with debug off, configured by an array or by a YAML file with `when@<env>` blocks: every compiler
 * pass runs and the container is dumped, as in an application.
 */
final class SwitchesKernel extends Kernel implements CompilerPassInterface
{
    use MicroKernelTrait;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(private readonly array $config, private readonly ?string $file, string $environment)
    {
        parent::__construct($environment, false);
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new TwigBundle();
        yield new SecurityBundle();
        yield new NowoUiKitBundle();
        yield new NowoSiteBackupBundle();
    }

    /**
     * Keeps every service that the extension configures, so a test can read the arguments of the unused and inlined ones.
     */
    public function process(ContainerBuilder $container): void
    {
        foreach ($container->getDefinitions() as $id => $definition) {
            if (str_starts_with($id, 'Nowo\\SiteBackupBundle\\') && $definition->getArguments() !== []) {
                $definition->setPublic(true);
            }
        }
    }

    public function getProjectDir(): string
    {
        return self::root();
    }

    public function getCacheDir(): string
    {
        return self::root() . '/cache';
    }

    public function getLogDir(): string
    {
        return self::root() . '/log';
    }

    public static function root(): string
    {
        return sys_get_temp_dir() . '/nowo-site-backup-switches';
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret'                => 'switches-test',
            'test'                  => true,
            'http_method_override'  => false,
            'handle_all_throwables' => true,
            'router'                => ['utf8' => true],
            'session'               => ['storage_factory_id' => 'session.storage.factory.mock_file'],
            'form'                  => ['enabled' => true],
            'csrf_protection'       => ['enabled' => true],
            'php_errors'            => ['log' => true],
        ]);
        $container->extension('nowo_site_backup', $this->config);
        if ($this->file !== null) {
            $container->import(__DIR__ . '/config/' . $this->file . '.yaml');
        }
        $container->services()->set('logger', NullLogger::class);
        $container->services()->set(AuthorizationCheckerInterface::class, DenyAllAuthorizationChecker::class);
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
    }
}
