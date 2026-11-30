<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Integration\Kernel;

use Nowo\SiteBackupBundle\Backup\BackupArchiver;
use Nowo\SiteBackupBundle\Command\DatabaseDumpCommand;
use Nowo\SiteBackupBundle\Crypto\AgeBinaryEncryptor;
use Nowo\SiteBackupBundle\Database\BuiltinMysqlDumper;
use Nowo\SiteBackupBundle\Database\DumpImporter;
use Nowo\SiteBackupBundle\Database\MysqlClientSchemaInspector;
use Nowo\SiteBackupBundle\Database\TableStatsCollector;
use Nowo\SiteBackupBundle\Incremental\BinlogReplayer;
use Nowo\SiteBackupBundle\Incremental\MysqlBinlogTool;
use Nowo\SiteBackupBundle\Incremental\MysqlClientBinlogServer;
use Nowo\SiteBackupBundle\Lock\BackupOperationLock;
use Nowo\SiteBackupBundle\Restore\RestoreOrchestrator;
use Nowo\SiteBackupBundle\Service\SiteBackupManager;
use Nowo\SiteBackupBundle\Settings\BoundedSiteBackupConfigProvider;
use Nowo\SiteBackupBundle\Settings\ConfiguredSiteBackupConfigProvider;
use Nowo\SiteBackupBundle\Settings\SiteBackupConfig;
use Nowo\SiteBackupBundle\Settings\SiteBackupConfigProviderInterface;
use Nowo\SiteBackupBundle\Setup\ConsoleProcessRunner;
use Nowo\SiteBackupBundle\Tests\Support\Settings\MutableConfigProvider;
use Nowo\SiteBackupBundle\Tests\Unit\Engine\EngineFixtures;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Contracts\Service\ResetInterface;

use function file_get_contents;
use function sys_get_temp_dir;
use function uniqid;

/**
 * REQ-RUNTIME-004 (1.40) on a booted kernel: the default keeps the 1.39 values, env placeholders are resolved at
 * runtime (G3: no compile-time (int) cast), and a host provider aliased over the port changes every consumer at its
 * next use, without a container rebuild, across the requests of a long-lived worker.
 */
final class RuntimeSettingsKernelTest extends TestCase
{
    private const URL = 'mysql://app:test-only@db/app';

    /** Services whose subprocess timeout comes from the port. */
    private const TIMEOUT_CONSUMERS = [
        MysqlClientSchemaInspector::class, DumpImporter::class, BuiltinMysqlDumper::class, AgeBinaryEncryptor::class,
        TableStatsCollector::class, MysqlClientBinlogServer::class, MysqlBinlogTool::class, BinlogReplayer::class,
        'nowo_site_backup.chain.importer', BackupArchiver::class, ConsoleProcessRunner::class, DatabaseDumpCommand::class,
    ];

    private string $baseDir;

    protected function setUp(): void
    {
        $this->baseDir = sys_get_temp_dir() . '/sb_runtime_settings_kernel_' . uniqid('', true);
        (new Filesystem())->mkdir($this->baseDir . '/tools');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->baseDir);
    }

    public function testDefaultKeepsThe139Values(): void
    {
        $kernel = new RuntimeSettingsTestKernel($this->baseDir, false, ['backup' => ['database' => ['dumper' => 'builtin', 'url' => self::URL]]]);
        $kernel->boot();

        try {
            $container = $this->container($kernel);
            $provider  = $container->get(SiteBackupConfigProviderInterface::class);
            self::assertInstanceOf(BoundedSiteBackupConfigProvider::class, $provider);
            self::assertEquals(new SiteBackupConfig(), $provider->current());
            self::assertInstanceOf(ConfiguredSiteBackupConfigProvider::class, $container->get(ConfiguredSiteBackupConfigProvider::class));

            foreach (self::TIMEOUT_CONSUMERS as $id) {
                self::assertSame(600, $this->timeout($container, $id), $id);
            }
            $manager = $container->get(SiteBackupManager::class);
            self::assertInstanceOf(SiteBackupManager::class, $manager);
            self::assertFalse($manager->defaultOptions()->recordTableStats);
            self::assertSame(1200, (new ReflectionProperty(RestoreOrchestrator::class, 'staleAfterSeconds'))->getValue($container->get(RestoreOrchestrator::class)));
            self::assertSame(2700.0, (new ReflectionProperty(BackupOperationLock::class, 'ttlSeconds'))->getValue($container->get(BackupOperationLock::class)));
        } finally {
            $kernel->shutdown();
        }
    }

    public function testEnvPlaceholdersAreResolvedAtRuntime(): void
    {
        $kernel = new RuntimeSettingsTestKernel($this->baseDir, false, [
            'process_timeout' => '%env(int:' . RuntimeSettingsEnvVarLoader::PROCESS_TIMEOUT . ')%',
            'backup'          => [
                'retention' => ['keep_last' => '%env(int:' . RuntimeSettingsEnvVarLoader::KEEP_LAST . ')%'],
                'drill'     => ['stats_lock_wait_timeout' => '%env(int:' . RuntimeSettingsEnvVarLoader::LOCK_WAIT . ')%'],
            ],
        ]);
        $kernel->boot();

        try {
            $container = $this->container($kernel);
            $provider  = $container->get(SiteBackupConfigProviderInterface::class);
            self::assertInstanceOf(SiteBackupConfigProviderInterface::class, $provider);
            $config = $provider->current();
            self::assertSame(900, $config->processTimeout(), 'before 1.40 a compile-time (int) cast gave 0');
            self::assertSame(2, $config->retentionKeepLast());
            self::assertSame(8, $config->statsLockWaitTimeout());
            self::assertSame(900, $this->timeout($container, DumpImporter::class));
            self::assertSame(1800, (new ReflectionProperty(RestoreOrchestrator::class, 'staleAfterSeconds'))->getValue($container->get(RestoreOrchestrator::class)));
            self::assertSame(3900.0, (new ReflectionProperty(BackupOperationLock::class, 'ttlSeconds'))->getValue($container->get(BackupOperationLock::class)));
        } finally {
            $kernel->shutdown();
        }
    }

    public function testHostAliasChangesEveryConsumerAtItsNextUseAcrossWorkerRequests(): void
    {
        $log    = $this->baseDir . '/args';
        $client = EngineFixtures::client($this->baseDir . '/tools', 'fake-mysql', <<<SH
            for a in "\$@"; do echo "\$a" >> "{$log}"; done
            SH);
        $kernel = new RuntimeSettingsTestKernel($this->baseDir, true, ['runtime_settings' => ['max_process_timeout' => 7200], 'backup' => ['database' => ['dumper' => 'builtin', 'url' => self::URL, 'client_binary' => $client]]]);
        $kernel->boot();

        try {
            $container = $this->container($kernel);
            $host      = $container->get(MutableConfigProvider::class);
            self::assertInstanceOf(MutableConfigProvider::class, $host);
            // The host alias wins; the bundle only caps its timeout at the ceiling (ZFL-v-I3).
            $port = $container->get(SiteBackupConfigProviderInterface::class);
            self::assertInstanceOf(BoundedSiteBackupConfigProvider::class, $port);
            self::assertSame($host, (new ReflectionProperty(BoundedSiteBackupConfigProvider::class, 'inner'))->getValue($port));
            $resetter = $kernel->getContainer()->get('services_resetter');
            self::assertInstanceOf(ResetInterface::class, $resetter);
            $stats   = $container->get(TableStatsCollector::class);
            $manager = $container->get(SiteBackupManager::class);
            self::assertInstanceOf(TableStatsCollector::class, $stats);
            self::assertInstanceOf(SiteBackupManager::class, $manager);

            // One worker, many requests: the same service instances, a new value saved before each request.
            for ($request = 0; $request < 20; ++$request) {
                $host->config = new SiteBackupConfig(60 + $request, null, null, $request % 2 === 0, 1 + $request);
                foreach (self::TIMEOUT_CONSUMERS as $id) {
                    self::assertSame(60 + $request, $this->timeout($container, $id), $id . ' request ' . $request);
                }
                self::assertSame($request % 2 === 0, $manager->defaultOptions()->recordTableStats);

                (new Filesystem())->remove($log);
                $stats->collect();
                self::assertStringContainsString('--init-command=SET SESSION lock_wait_timeout=' . (1 + $request) . "\n", (string) file_get_contents($log));

                $resetter->reset();
            }
            self::assertGreaterThan(20 * 12, $host->calls, 'asked on every use, never once at build time');

            // An invalid host value is clamped by the bundle (a provider is never trusted).
            $host->config = new SiteBackupConfig(processTimeout: 1);
            self::assertSame(SiteBackupConfig::MIN_PROCESS_TIMEOUT, $this->timeout($container, DumpImporter::class));

            // ZFL-M1 / ZFL-v-I3: a host value above the ceiling (7200 s here) is capped; the lock TTL covers the ceiling.
            $host->config = new SiteBackupConfig(processTimeout: 86400);
            self::assertSame(7200, $this->timeout($container, DumpImporter::class));
            $lock = $container->get(BackupOperationLock::class);
            self::assertInstanceOf(BackupOperationLock::class, $lock);
            self::assertSame(4.0 * 7200 + 300, $lock->ttlSeconds());

            // ZFL-v-L2: the restore gate (every request during a restore) never asks the port; its window covers
            // the ceiling.
            $orchestrator = $container->get(RestoreOrchestrator::class);
            self::assertInstanceOf(RestoreOrchestrator::class, $orchestrator);
            $calls = $host->calls;
            self::assertFalse($orchestrator->isRestoreActive());
            self::assertFalse($orchestrator->isRestoreStale());
            self::assertSame($calls, $host->calls);
            self::assertSame(14400, (new ReflectionProperty(RestoreOrchestrator::class, 'staleAfterSeconds'))->getValue($orchestrator));
        } finally {
            $kernel->shutdown();
        }
    }

    private function container(RuntimeSettingsTestKernel $kernel): ContainerInterface
    {
        $container = $kernel->getContainer()->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $container);

        return $container;
    }

    private function timeout(ContainerInterface $container, string $id): int
    {
        $service = $container->get($id);
        self::assertIsObject($service, $id);
        $timeout = (new ReflectionMethod($service, 'timeout'))->invoke($service);
        self::assertIsInt($timeout);

        return $timeout;
    }
}
