<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Unit\Settings;

use Nowo\SiteBackupBundle\Settings\ConfiguredSiteBackupConfigProvider;
use Nowo\SiteBackupBundle\Settings\InstanceSettingsSiteBackupConfigProvider;
use Nowo\SiteBackupBundle\Settings\SiteBackupConfig;
use Nowo\SiteBackupBundle\Settings\SiteBackupSettings;
use Nowo\SiteBackupBundle\Tests\Support\Settings\InMemoryInstanceSettings;
use Nowo\SiteBackupBundle\Tests\Unit\RecordingLogger;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function array_map;
use function array_unique;
use function array_values;
use function gc_collect_cycles;
use function json_encode;
use function memory_get_usage;
use function ob_get_clean;
use function ob_start;
use function print_r;
use function serialize;
use function sort;
use function var_dump;
use function var_export;

use const JSON_THROW_ON_ERROR;

/**
 * REQ-RUNTIME-004 (1.40): the default provider keeps the 1.39 values; the Instance Settings provider reads the
 * `site_backup` section on every use over the configuration, validates it, never reads an env-only key and never logs
 * a value.
 */
final class ConfigProvidersTest extends TestCase
{
    private const SECRET_DSN = 'mysql://app:fixture-dsn-password@db/app';

    public function testConfiguredProviderKeepsTheConfiguration(): void
    {
        $provider = new ConfiguredSiteBackupConfigProvider();
        self::assertEquals(new SiteBackupConfig(), $provider->current());
        self::assertSame($provider->current(), $provider->current(), 'built once: env and YAML are fixed for the process');

        $config = (new ConfiguredSiteBackupConfigProvider('900', 4, null, true, 9))->current();
        self::assertSame(900, $config->processTimeout());
        self::assertSame(4, $config->retentionKeepLast());
        self::assertTrue($config->recordTableStats());
        self::assertSame(9, $config->statsLockWaitTimeout());
    }

    public function testStoredValuesOverTheConfigurationAndEmptyFieldsFallBack(): void
    {
        $store    = new InMemoryInstanceSettings();
        $provider = new InstanceSettingsSiteBackupConfigProvider($store, new ConfiguredSiteBackupConfigProvider(900, 2, null, false, 30, 3600));

        $config = $provider->current();
        self::assertSame(900, $config->processTimeout());
        self::assertSame(2, $config->retentionKeepLast());
        self::assertFalse($config->recordTableStats());
        self::assertSame(3600, $config->processTimeoutCeiling());

        $store->values = [
            'site_backup.process_timeout'               => 1800,
            'site_backup.retention_keep_last'           => 3,
            'site_backup.retention_max_age_days'        => 14,
            'site_backup.drill_record_table_stats'      => 'true',
            'site_backup.drill_stats_lock_wait_timeout' => 20,
        ];
        $config = $provider->current();
        self::assertSame(1800, $config->processTimeout());
        self::assertSame(3, $config->retentionKeepLast());
        self::assertSame(14, $config->retentionMaxAgeDays());
        self::assertTrue($config->recordTableStats());
        self::assertSame(20, $config->statsLockWaitTimeout());
    }

    public function testRuntimeChangeAppliesToTheNextUseWithoutRebuild(): void
    {
        $store    = new InMemoryInstanceSettings();
        $provider = new InstanceSettingsSiteBackupConfigProvider($store, new ConfiguredSiteBackupConfigProvider());

        self::assertSame(600, $provider->current()->processTimeout());
        $store->values['site_backup.process_timeout'] = 300;
        self::assertSame(300, $provider->current()->processTimeout());
        $store->values['site_backup.process_timeout'] = 1200;
        self::assertSame(600, $provider->current()->processTimeout(), 'ZFL-M1: capped at the configured ceiling');
        unset($store->values['site_backup.process_timeout']);
        self::assertSame(600, $provider->current()->processTimeout(), 'a cleared field falls back to the configuration');
        self::assertSame(20, $store->reads, 'five keys read on every call, nothing memoized');
    }

    public function testOnlyRuntimeKeysAreReadEnvOnlyValuesInTheStoreAreIgnored(): void
    {
        $store         = new InMemoryInstanceSettings();
        $store->values = [
            // An admin who can edit settings stores values for env-only keys: never read.
            'site_backup.database_url'             => self::SECRET_DSN,
            'site_backup.restore_url'              => self::SECRET_DSN,
            'site_backup.password_hash'            => '$2y$13$fixture',
            'site_backup.password_protection'      => false,
            'site_backup.signing_secret_key'       => 'fixture-signing-key',
            'site_backup.setup_token'              => 'fixture-token',
            'site_backup.login_throttle_limit'     => 100000,
            'site_backup.extract_limits_max_bytes' => 1,
        ];
        $provider = new InstanceSettingsSiteBackupConfigProvider($store, new ConfiguredSiteBackupConfigProvider());
        $provider->current();

        $keys = array_values(array_unique($store->keysRead));
        sort($keys);
        $expected = array_map(static fn (string $k): string => SiteBackupSettings::SECTION . '.' . $k, SiteBackupSettings::runtimeKeys());
        sort($expected);
        self::assertSame($expected, $keys);
    }

    public function testInvalidStoredValuesAreRejectedAndOnlyTheirKeysLogged(): void
    {
        $store         = new InMemoryInstanceSettings();
        $logger        = new RecordingLogger();
        $provider      = new InstanceSettingsSiteBackupConfigProvider($store, new ConfiguredSiteBackupConfigProvider(900, 10), $logger);
        $store->values = [
            'site_backup.process_timeout'     => 'fixture-not-a-number',
            'site_backup.retention_keep_last' => -1,
        ];

        $config = $provider->current();
        self::assertSame(900, $config->processTimeout(), 'an invalid timeout keeps the configured one');
        self::assertTrue($config->retentionInvalid(), 'an invalid retention turns the retention off');
        self::assertNull($config->retentionPolicy());
        self::assertSame(['warning SiteBackup: invalid site_backup instance settings ignored or clamped: {keys}.'], $logger->lines());
        self::assertSame(['keys' => 'process_timeout, retention_keep_last'], $logger->records[0]['context']);
        self::assertStringNotContainsString('fixture-not-a-number', json_encode($logger->records, JSON_THROW_ON_ERROR));

        $logger->records = [];
        $store->values   = ['site_backup.process_timeout' => 600];
        $provider->current();
        self::assertSame([], $logger->records, 'valid values log nothing');
    }

    public function testUnreadableStoreFallsBackWithoutLoggingTheMessage(): void
    {
        $store          = new InMemoryInstanceSettings();
        $store->failing = true;
        $logger         = new RecordingLogger();
        $fallback       = new ConfiguredSiteBackupConfigProvider(900);
        $provider       = new InstanceSettingsSiteBackupConfigProvider($store, $fallback, $logger);

        self::assertSame($fallback->current(), $provider->current());
        self::assertSame(['warning SiteBackup settings could not be read from the instance settings ({exception_class}); using the bundle configuration.'], $logger->lines());
        self::assertSame(['exception_class' => RuntimeException::class], $logger->records[0]['context']);
        self::assertStringNotContainsString(InMemoryInstanceSettings::FAILURE_SECRET, json_encode($logger->records, JSON_THROW_ON_ERROR));

        // Without a logger the fallback still applies.
        self::assertSame($fallback->current(), (new InstanceSettingsSiteBackupConfigProvider($store, $fallback))->current());
    }

    public function testNoSecretInDumpsOfTheProvidersOrTheSettings(): void
    {
        $store         = new InMemoryInstanceSettings();
        $store->values = ['site_backup.database_url' => self::SECRET_DSN, 'site_backup.process_timeout' => 321];
        $provider      = new InstanceSettingsSiteBackupConfigProvider($store, new ConfiguredSiteBackupConfigProvider());
        $config        = $provider->current();

        ob_start();
        var_dump($config);
        $dump = (string) ob_get_clean();
        $dump .= print_r($config, true) . var_export($config, true) . serialize($config) . json_encode($config, JSON_THROW_ON_ERROR);

        self::assertStringContainsString('321', $dump);
        self::assertStringNotContainsString('fixture-dsn-password', $dump);
    }

    public function testWorkerLoopServesEachRequestItsValueAndKeepsNoState(): void
    {
        $store    = new InMemoryInstanceSettings();
        $provider = new InstanceSettingsSiteBackupConfigProvider($store, new ConfiguredSiteBackupConfigProvider(maxProcessTimeout: SiteBackupConfig::MAX_PROCESS_TIMEOUT));

        // Warm up, then 2000 "requests" of one long-lived worker, each with another stored value.
        for ($i = 0; $i < 50; ++$i) {
            $store->values['site_backup.process_timeout'] = 30 + $i;
            $provider->current();
        }
        gc_collect_cycles();
        $before = memory_get_usage();
        for ($i = 0; $i < 2000; ++$i) {
            $store->values['site_backup.process_timeout']          = 30 + $i;
            $store->values['site_backup.drill_record_table_stats'] = $i % 2 === 0 ? 'true' : 'false';
            $config                                                = $provider->current();
            self::assertSame(30 + $i, $config->processTimeout());
            self::assertSame($i % 2 === 0, $config->recordTableStats());
            $store->keysRead = [];
        }
        gc_collect_cycles();

        self::assertLessThan(256 * 1024, memory_get_usage() - $before, 'no per-request state kept by the provider');
    }
}
