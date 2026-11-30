<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Unit\DependencyInjection;

use Nowo\SiteBackupBundle\Backup\BackupArchiver;
use Nowo\SiteBackupBundle\Command\BinlogCheckCommand;
use Nowo\SiteBackupBundle\Command\DatabaseDumpCommand;
use Nowo\SiteBackupBundle\Crypto\AgeBinaryEncryptor;
use Nowo\SiteBackupBundle\Database\AccountFallback;
use Nowo\SiteBackupBundle\Database\BuiltinMysqlDumper;
use Nowo\SiteBackupBundle\Database\DumpImporter;
use Nowo\SiteBackupBundle\Database\MysqlClientSchemaInspector;
use Nowo\SiteBackupBundle\Database\TableStatsCollector;
use Nowo\SiteBackupBundle\DependencyInjection\SiteBackupExtension;
use Nowo\SiteBackupBundle\EventSubscriber\LongRequestTimeLimitSubscriber;
use Nowo\SiteBackupBundle\Incremental\BinlogCapture;
use Nowo\SiteBackupBundle\Incremental\BinlogReplayer;
use Nowo\SiteBackupBundle\Incremental\MysqlBinlogTool;
use Nowo\SiteBackupBundle\Incremental\MysqlClientBinlogServer;
use Nowo\SiteBackupBundle\Lock\BackupOperationLock;
use Nowo\SiteBackupBundle\Restore\ChainRestorer;
use Nowo\SiteBackupBundle\Restore\RestoreOrchestrator;
use Nowo\SiteBackupBundle\Service\SiteBackupManager;
use Nowo\SiteBackupBundle\Settings\BoundedSiteBackupConfigProvider;
use Nowo\SiteBackupBundle\Settings\ConfiguredSiteBackupConfigProvider;
use Nowo\SiteBackupBundle\Settings\InstanceSettingsSiteBackupConfigProvider;
use Nowo\SiteBackupBundle\Settings\SiteBackupConfigProviderInterface;
use Nowo\SiteBackupBundle\Settings\SiteBackupSettingsSection;
use Nowo\SiteBackupBundle\Setup\ConsoleProcessRunner;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

use function array_replace_recursive;
use function sys_get_temp_dir;

/**
 * REQ-RUNTIME-004 wiring (1.40): the port, its default and opt-in providers, every consumer asking the port, and the
 * env placeholders resolved at runtime instead of cast at compile time (G3).
 */
final class RuntimeSettingsExtensionTest extends TestCase
{
    public function testDefaultSourceIsTheConfigurationWithTheRawValues(): void
    {
        $container = $this->load(['process_timeout' => 900, 'backup' => ['retention' => ['keep_last' => 3], 'drill' => ['record_table_stats' => true, 'stats_lock_wait_timeout' => 9]]]);

        self::assertSame(ConfiguredSiteBackupConfigProvider::class, (string) $container->getAlias(SiteBackupConfigProviderInterface::class));
        self::assertTrue($container->getAlias(SiteBackupConfigProviderInterface::class)->isPublic());
        self::assertSame(['$processTimeout' => 900, '$retentionKeepLast' => 3, '$retentionMaxAgeDays' => null, '$recordTableStats' => true, '$statsLockWaitTimeout' => 9, '$maxProcessTimeout' => null, '$allowStoreRetention' => false], $container->getDefinition(ConfiguredSiteBackupConfigProvider::class)->getArguments());
        self::assertFalse($container->hasDefinition(InstanceSettingsSiteBackupConfigProvider::class));
        self::assertFalse($container->hasDefinition(SiteBackupSettingsSection::class));
    }

    public function testEveryConsumerAsksThePort(): void
    {
        $container = $this->load(['bump_time_limit' => true, 'backup' => ['database' => ['dumper' => 'builtin', 'url' => 'mysql://app:test-only@db/app']]]);
        $port      = new Reference(SiteBackupConfigProviderInterface::class);

        foreach ([
            MysqlClientSchemaInspector::class, DumpImporter::class, BuiltinMysqlDumper::class, AgeBinaryEncryptor::class,
            TableStatsCollector::class, MysqlClientBinlogServer::class, MysqlBinlogTool::class, BinlogReplayer::class,
            'nowo_site_backup.chain.importer', BackupArchiver::class, SiteBackupManager::class, ConsoleProcessRunner::class,
            DatabaseDumpCommand::class, LongRequestTimeLimitSubscriber::class,
        ] as $id) {
            self::assertEquals($port, $container->getDefinition($id)->getArgument('$settings'), $id);
        }
        // The drill factories pass the port to the dedicated clients they build.
        self::assertEquals($port, $container->getDefinition('nowo_site_backup.drill.importer')->getArgument(6));
        self::assertEquals($port, $container->getDefinition('nowo_site_backup.drill.stats')->getArgument(7));
    }

    public function testFixedTimeLimitSecondsDoNotFollowThePort(): void
    {
        $container = $this->load(['bump_time_limit' => true, 'bump_time_limit_seconds' => 0]);

        self::assertArrayNotHasKey('$settings', $container->getDefinition(LongRequestTimeLimitSubscriber::class)->getArguments());
        self::assertSame(0, $container->getDefinition(LongRequestTimeLimitSubscriber::class)->getArgument('$seconds'));
    }

    public function testLiteralTimeoutKeepsTheCompileTimeDerivedValues(): void
    {
        $container = $this->load(['process_timeout' => 900]);

        self::assertSame(3900.0, $container->getDefinition(BackupOperationLock::class)->getArgument('$ttlSeconds'));
        self::assertSame(3900.0, $container->getDefinition(SiteBackupExtension::SETUP_LOCK_ID)->getArgument('$ttlSeconds'));
        self::assertSame(1800, $container->getDefinition(RestoreOrchestrator::class)->getArgument('$staleAfterSeconds'));

        // ZFL-M1: the locks also ask the port at runtime; the stale window never does (ZFL-v-L2).
        $port = new Reference(SiteBackupConfigProviderInterface::class);
        self::assertEquals($port, $container->getDefinition(BackupOperationLock::class)->getArgument('$settings'));
        self::assertEquals($port, $container->getDefinition(SiteBackupExtension::SETUP_LOCK_ID)->getArgument('$settings'));
        self::assertArrayNotHasKey('$settings', $container->getDefinition(RestoreOrchestrator::class)->getArguments());

        // ZFL-v-I3: every provider behind the port is capped at the ceiling.
        $bounded = $container->getDefinition(BoundedSiteBackupConfigProvider::class);
        self::assertSame([SiteBackupConfigProviderInterface::class, null, 0], $bounded->getDecoratedService());
        self::assertEquals(new Reference(ConfiguredSiteBackupConfigProvider::class), $bounded->getArgument(1));
        self::assertTrue($bounded->isPublic());
    }

    public function testCeilingRaisesTheDerivedTtlAndAnExplicitStaleWindowIsKept(): void
    {
        $container = $this->load(['process_timeout' => 900, 'runtime_settings' => ['max_process_timeout' => 7200], 'restore' => ['stale_after_seconds' => 50]]);

        self::assertSame(29100.0, $container->getDefinition(BackupOperationLock::class)->getArgument('$ttlSeconds'));
        self::assertSame(7200, $container->getDefinition(ConfiguredSiteBackupConfigProvider::class)->getArgument('$maxProcessTimeout'));
        self::assertSame(14400, $container->getDefinition(RestoreOrchestrator::class)->getArgument('$staleAfterSeconds'), 'ZFL-v-I2: an explicit smaller window is raised');
        self::assertSame(20000, $this->load(['restore' => ['stale_after_seconds' => 20000]])->getDefinition(RestoreOrchestrator::class)->getArgument('$staleAfterSeconds'));
        self::assertSame(0, $this->load(['restore' => ['stale_after_seconds' => 0]])->getDefinition(RestoreOrchestrator::class)->getArgument('$staleAfterSeconds'));
        self::assertTrue($this->load(['runtime_settings' => ['allow_store_retention' => true]])->getDefinition(ConfiguredSiteBackupConfigProvider::class)->getArgument('$allowStoreRetention'));
        self::assertSame(14400, $this->load(['process_timeout' => 900, 'runtime_settings' => ['max_process_timeout' => 7200]])->getDefinition(RestoreOrchestrator::class)->getArgument('$staleAfterSeconds'));
    }

    public function testInstanceSettingsSourceRegistersTheProviderAndItsSection(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', sys_get_temp_dir());
        $container->setParameter('kernel.bundles', ['NowoInstanceSettingsBundle' => 'Nowo\\InstanceSettingsBundle\\NowoInstanceSettingsBundle']);
        (new SiteBackupExtension())->load([['security' => ['allow_unauthenticated' => true], 'runtime_settings' => ['source' => 'instance_settings']]], $container);

        self::assertSame(InstanceSettingsSiteBackupConfigProvider::class, (string) $container->getAlias(SiteBackupConfigProviderInterface::class));
        $provider = $container->getDefinition(InstanceSettingsSiteBackupConfigProvider::class);
        self::assertEquals(new Reference('Nowo\\InstanceSettingsBundle\\Settings\\InstanceSettingsInterface'), $provider->getArgument(0));
        self::assertEquals(new Reference(ConfiguredSiteBackupConfigProvider::class), $provider->getArgument(1));
        self::assertSame([['channel' => 'site_backup']], $provider->getTag('monolog.logger'));
        self::assertTrue($container->getDefinition(SiteBackupSettingsSection::class)->hasTag('nowo_instance_settings.section'));
    }

    public function testInstanceSettingsSourceNeedsTheBundle(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('NowoInstanceSettingsBundle is not registered');
        $this->load(['runtime_settings' => ['source' => 'instance_settings']]);
    }

    public function testInvalidSourceIsRefused(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->load(['runtime_settings' => ['source' => 'database']]);
    }

    public function testAccountSourcesAndChannelLogger(): void
    {
        $container = $this->load(['backup' => ['database' => ['url' => 'mysql://app:test-only@db/app', 'restore_url' => 'mysql://restore:test-only@db/app', 'binlog_url' => ' ', 'binlog_fallback_to_database_url' => true]]]);

        $check = $container->getDefinition(BinlogCheckCommand::class);
        self::assertSame(AccountFallback::SOURCE_FALLBACK, $check->getArgument('$binlogAccountSource'));
        self::assertSame(AccountFallback::SOURCE_DEDICATED, $check->getArgument('$restoreAccountSource'));
        self::assertSame(AccountFallback::SOURCE_DEDICATED, $container->getDefinition(ChainRestorer::class)->getArgument('$accountSource'));
        self::assertSame(AccountFallback::SOURCE_FALLBACK, $container->getDefinition(BinlogCapture::class)->getArgument('$accountSource'));
        foreach ([ChainRestorer::class, BinlogCapture::class] as $id) {
            self::assertSame([['channel' => 'site_backup']], $container->getDefinition($id)->getTag('monolog.logger'));
        }

        // ZFJ-I3: the fallback notice logger is the site_backup channel.
        $logger = $container->getDefinition(SiteBackupExtension::CHANNEL_LOGGER_ID);
        self::assertSame([AccountFallback::class, 'channelLogger'], $logger->getFactory());
        self::assertSame([['channel' => 'site_backup']], $logger->getTag('monolog.logger'));
        $binlogUrl = $container->getDefinition(MysqlClientBinlogServer::class)->getArgument('$databaseUrl');
        self::assertInstanceOf(Definition::class, $binlogUrl);
        self::assertEquals(new Reference(SiteBackupExtension::CHANNEL_LOGGER_ID), $binlogUrl->getArgument(4));

        $defaults = $this->load([]);
        self::assertSame(AccountFallback::SOURCE_UNSET, $defaults->getDefinition(BinlogCheckCommand::class)->getArgument('$binlogAccountSource'));
        self::assertSame(AccountFallback::SOURCE_UNSET, $defaults->getDefinition(ChainRestorer::class)->getArgument('$accountSource'));

        $env = new ContainerBuilder();
        $env->setParameter('kernel.project_dir', sys_get_temp_dir());
        (new SiteBackupExtension())->load([['security' => ['allow_unauthenticated' => true], 'backup' => ['database' => ['restore_url' => $env->getParameterBag()->resolveValue('%env(default::RESTORE_URL)%')]]]], $env);
        $source = $env->getDefinition(ChainRestorer::class)->getArgument('$accountSource');
        self::assertInstanceOf(Definition::class, $source);
        self::assertSame([AccountFallback::class, 'source'], $source->getFactory());
    }

    /**
     * @param array<string, mixed> $config
     */
    private function load(array $config): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', sys_get_temp_dir());
        (new SiteBackupExtension())->load([array_replace_recursive(['security' => ['allow_unauthenticated' => true]], $config)], $container);

        return $container;
    }
}
