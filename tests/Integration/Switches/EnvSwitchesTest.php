<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Integration\Switches;

use Nowo\SiteBackupBundle\Database\DumpImporter;
use Nowo\SiteBackupBundle\Database\TableStatsCollector;
use Nowo\SiteBackupBundle\EventSubscriber\RestoreRequestSubscriber;
use Nowo\SiteBackupBundle\Security\AllowAllSiteBackupAccessChecker;
use Nowo\SiteBackupBundle\Security\ConfigurableSiteBackupAccessChecker;
use Nowo\SiteBackupBundle\Security\SiteBackupAccessCheckerInterface;
use Nowo\SiteBackupBundle\Setup\Detector\SetupNeedEvaluator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Exception\EnvNotFoundException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\RateLimiter\RateLimiterFactory;

use function assert;

/**
 * Options written as `%env(...)%` on a real kernel (compiled and dumped, debug off): the value counts at run time, or the
 * build says that the option takes a literal.
 */
final class EnvSwitchesTest extends TestCase
{
    private const SWITCH = '%env(bool:NOWO_TEST_SWITCH)%';

    private const NUMBER = '%env(int:NOWO_TEST_SWITCH)%';

    protected function setUp(): void
    {
        (new Filesystem())->remove(SwitchesKernel::root());
    }

    protected function tearDown(): void
    {
        self::setVariable(null);
        (new Filesystem())->remove(SwitchesKernel::root());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string|null, string}>
     */
    public static function refusals(): iterable
    {
        yield 'variable' => [['security' => ['allow_unauthenticated' => self::SWITCH]], null, 'test'];
        yield 'variable and access_checker' => [['security' => ['allow_unauthenticated' => self::SWITCH, 'access_checker' => 'app.checker']], null, 'test'];
        yield 'variable left by when@<env>' => [[], 'literal_overrides_variable', 'other'];
        yield 'variable set by when@<env>' => [[], 'variable_overrides_literal', 'variable'];
        yield 'parameter that holds a variable' => [[], 'parameter_variable', 'test'];
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('refusals')]
    public function testAllowUnauthenticatedRefusesAVariable(array $config, ?string $file, string $environment): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('"nowo_site_backup.security.allow_unauthenticated" must be a literal true or false');
        $this->container($config, $file, $environment);
    }

    /**
     * @return iterable<string, array{string, string, class-string}>
     */
    public static function literals(): iterable
    {
        yield 'true replaces the variable' => ['literal_overrides_variable', 'on', AllowAllSiteBackupAccessChecker::class];
        yield 'false replaces the variable' => ['literal_overrides_variable', 'off', ConfigurableSiteBackupAccessChecker::class];
        yield 'other environment' => ['variable_overrides_literal', 'other', ConfigurableSiteBackupAccessChecker::class];
        yield 'parameter that holds false' => ['parameter_literal', 'test', ConfigurableSiteBackupAccessChecker::class];
        yield 'parameter that holds true' => ['parameter_literal', 'on', AllowAllSiteBackupAccessChecker::class];
    }

    /**
     * @param class-string $checker
     */
    #[DataProvider('literals')]
    public function testALiteralChoosesTheAccessChecker(string $file, string $environment, string $checker): void
    {
        self::assertInstanceOf($checker, $this->container([], $file, $environment)->get(SiteBackupAccessCheckerInterface::class));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, class-string, string}>
     */
    public static function switches(): iterable
    {
        yield 'backup.database.skip_ssl_verify_server_cert in DumpImporter' => [['backup' => ['database' => ['skip_ssl_verify_server_cert' => self::SWITCH]]], DumpImporter::class, 'skipSslVerifyServerCert'];
        yield 'backup.database.skip_ssl_verify_server_cert in TableStatsCollector' => [['backup' => ['database' => ['skip_ssl_verify_server_cert' => self::SWITCH]]], TableStatsCollector::class, 'skipSslVerifyServerCert'];
        yield 'setup.reopen_when_detector_requires in SetupNeedEvaluator' => [['setup' => ['reopen_when_detector_requires' => self::SWITCH]], SetupNeedEvaluator::class, 'reopenWhenDetectorRequires'];
    }

    /**
     * @param array<string, mixed> $config
     * @param class-string $service
     */
    #[DataProvider('switches')]
    public function testASwitchFollowsTheVariable(array $config, string $service, string $property): void
    {
        self::setVariable('0');
        self::assertFalse($this->property($config, $service, $property));
        self::setVariable('1');
        self::assertTrue($this->property($config, $service, $property), 'same container');
        self::setVariable('yess');
        self::assertFalse($this->property($config, $service, $property), 'text that is not a boolean');
        self::setVariable(null);
        $this->expectException(EnvNotFoundException::class);
        $this->property($config, $service, $property);
    }

    public function testTheStatusCodeFollowsTheVariable(): void
    {
        self::setVariable('500');

        self::assertSame(500, $this->property(['status_code' => self::NUMBER], RestoreRequestSubscriber::class, 'statusCode'));
    }

    public function testTheLoginLimitFollowsTheVariable(): void
    {
        $config = ['security' => ['login_throttle' => ['limit' => self::NUMBER]]];
        self::setVariable('2');
        $factory = $this->container($config)->get('nowo_site_backup.login_limiter');
        self::assertInstanceOf(RateLimiterFactory::class, $factory);

        self::assertSame(2, $factory->create('client')->consume(0)->getLimit());
    }

    public function testTheListenerPriorityRefusesAVariable(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('"nowo_site_backup.subscriber_priority" must be a literal number');
        $this->container(['subscriber_priority' => self::NUMBER]);
    }

    /**
     * @param array<string, mixed> $config
     * @param class-string $service
     */
    private function property(array $config, string $service, string $property): mixed
    {
        return (new ReflectionProperty($service, $property))->getValue($this->container($config)->get($service));
    }

    /**
     * Services of a fresh kernel. The container is built once per test, then read from its dump.
     *
     * @param array<string, mixed> $config
     */
    private function container(array $config, ?string $file = null, string $environment = 'test'): ContainerInterface
    {
        $kernel = new SwitchesKernel($config, $file, $environment);
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        assert($container instanceof ContainerInterface);

        return $container;
    }

    private static function setVariable(?string $value): void
    {
        $_ENV['NOWO_TEST_SWITCH'] = $value; // @phpstan-ignore frankenphp.worker.noEnvMutation
    }
}
