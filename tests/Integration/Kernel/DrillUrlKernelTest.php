<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Integration\Kernel;

use Nowo\SiteBackupBundle\Command\BinlogCheckCommand;
use Nowo\SiteBackupBundle\Database\BuiltinMysqlDumper;
use Nowo\SiteBackupBundle\Database\DumpImporter;
use Nowo\SiteBackupBundle\Database\TableStatsCollector;
use Nowo\SiteBackupBundle\Drill\RestoreDrill;
use Nowo\SiteBackupBundle\Incremental\MysqlClientBinlogServer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Filesystem\Filesystem;

use function sys_get_temp_dir;
use function uniqid;

/**
 * 1.39+ (Beacon 2026-11-30): backup.drill.database_url, binlog_url and restore_url are resolved at runtime. An env
 * placeholder is non-empty at compile time; with the variable unset or empty the drill must keep the live clients and
 * stay unrestricted (imported archives refused), exactly as without the setting.
 */
final class DrillUrlKernelTest extends TestCase
{
    private string $baseDir;

    protected function setUp(): void
    {
        $this->baseDir = sys_get_temp_dir() . '/sb_drill_url_kernel_' . uniqid('', true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->baseDir);
    }

    /**
     * @return iterable<string, array{string|null, bool}>
     */
    public static function provideAccountUrls(): iterable
    {
        yield 'env unset' => ['%env(default::' . DrillUrlEnvVarLoader::UNSET . ')%', false];
        yield 'env set' => ['%env(default::' . DrillUrlEnvVarLoader::SET . ')%', true];
        yield 'env empty' => ['%env(default::' . DrillUrlEnvVarLoader::EMPTY . ')%', false];
        yield 'literal empty' => ['', false];
        yield 'null' => [null, false];
        yield 'literal URL' => [DrillUrlEnvVarLoader::DRILL_URL, true];
    }

    #[DataProvider('provideAccountUrls')]
    public function testDrillAccountIsResolvedAtRuntime(?string $accountUrl, bool $dedicated): void
    {
        $kernel = new DrillUrlTestKernel($this->baseDir, $accountUrl);
        $kernel->boot();

        try {
            $container = $kernel->getContainer()->get('test.service_container');
            self::assertInstanceOf(ContainerInterface::class, $container);

            $drill = $container->get(RestoreDrill::class);
            self::assertInstanceOf(RestoreDrill::class, $drill);
            $live     = $container->get(DumpImporter::class);
            $importer = (new ReflectionProperty(RestoreDrill::class, 'importer'))->getValue($drill);
            $stats    = (new ReflectionProperty(RestoreDrill::class, 'collector'))->getValue($drill);
            self::assertInstanceOf(DumpImporter::class, $importer);
            self::assertInstanceOf(TableStatsCollector::class, $stats);

            self::assertSame($dedicated, (new ReflectionProperty(RestoreDrill::class, 'restrictedAccount'))->getValue($drill));
            self::assertSame($live, (new ReflectionProperty(RestoreDrill::class, 'liveImporter'))->getValue($drill));
            $expected = $dedicated ? DrillUrlEnvVarLoader::DRILL_URL : DrillUrlEnvVarLoader::LIVE_URL;
            self::assertSame($expected, (new ReflectionProperty(DumpImporter::class, 'databaseUrl'))->getValue($importer));
            self::assertSame($expected, (new ReflectionProperty(TableStatsCollector::class, 'databaseUrl'))->getValue($stats));
            if (!$dedicated) {
                // The live services themselves, as before 1.39 without the setting (operation lock included).
                self::assertSame($live, $importer);
                self::assertSame($container->get(TableStatsCollector::class), $stats);
            }

            // binlog_url / restore_url: same rule (empty or unset = backup.database.url).
            $binlog = $container->get(MysqlClientBinlogServer::class);
            self::assertSame($expected, (new ReflectionProperty(MysqlClientBinlogServer::class, 'databaseUrl'))->getValue($binlog));
            $chainImporter = $container->get('nowo_site_backup.chain.importer');
            self::assertSame($expected, (new ReflectionProperty(DumpImporter::class, 'databaseUrl'))->getValue($chainImporter));

            // ZFF-L2: binlog-check gets the effective accounts; ZFF-I4: the builtin dumper's binlog account too.
            $check = $container->get(BinlogCheckCommand::class);
            self::assertSame($expected, (new ReflectionProperty(BinlogCheckCommand::class, 'binlogAccountUrl'))->getValue($check));
            self::assertSame($expected, (new ReflectionProperty(BinlogCheckCommand::class, 'restoreAccountUrl'))->getValue($check));
            self::assertSame(DrillUrlEnvVarLoader::LIVE_URL, (new ReflectionProperty(BinlogCheckCommand::class, 'liveUrl'))->getValue($check));
            $dumper = $container->get(BuiltinMysqlDumper::class);
            $binlog = (new ReflectionProperty(BuiltinMysqlDumper::class, 'binlogDatabaseUrl'))->getValue($dumper);
            self::assertSame($dedicated ? DrillUrlEnvVarLoader::DRILL_URL : '', (string) $binlog);
        } finally {
            $kernel->shutdown();
        }
    }

    /**
     * @return iterable<string, array{string|null, string}>
     */
    public static function provideLiveAccountDrillUrls(): iterable
    {
        // ZFF-I3: the drill URL equal to the live one, literal and through env vars.
        yield 'literal equal to the literal live URL' => [DrillUrlEnvVarLoader::LIVE_URL, DrillUrlEnvVarLoader::LIVE_URL];
        yield 'env equal to the env live URL' => ['%env(default::' . DrillUrlEnvVarLoader::LIVE . ')%', '%env(' . DrillUrlEnvVarLoader::LIVE . ')%'];
        yield 'literal equal to the env live URL' => [DrillUrlEnvVarLoader::LIVE_URL, '%env(' . DrillUrlEnvVarLoader::LIVE . ')%'];
        // ZFF-L1: the same account with other text (another database, :3306, query parameters).
        yield 'same account, other text' => ['%env(default::' . DrillUrlEnvVarLoader::SAME_ACCOUNT . ')%', '%env(' . DrillUrlEnvVarLoader::LIVE . ')%'];
        yield 'same account, other text, literal' => [DrillUrlEnvVarLoader::SAME_ACCOUNT_URL, DrillUrlEnvVarLoader::LIVE_URL];
    }

    #[DataProvider('provideLiveAccountDrillUrls')]
    public function testDrillOnTheLiveAccountIsNotRestricted(string $drillUrl, string $liveUrl): void
    {
        $kernel = new DrillUrlTestKernel($this->baseDir, $drillUrl, $liveUrl);
        $kernel->boot();

        try {
            $container = $kernel->getContainer()->get('test.service_container');
            self::assertInstanceOf(ContainerInterface::class, $container);

            $drill = $container->get(RestoreDrill::class);
            self::assertInstanceOf(RestoreDrill::class, $drill);
            self::assertFalse((new ReflectionProperty(RestoreDrill::class, 'restrictedAccount'))->getValue($drill), 'imported archives stay refused');
            self::assertSame($container->get(DumpImporter::class), (new ReflectionProperty(RestoreDrill::class, 'importer'))->getValue($drill));
            self::assertSame($container->get(TableStatsCollector::class), (new ReflectionProperty(RestoreDrill::class, 'collector'))->getValue($drill));
        } finally {
            $kernel->shutdown();
        }
    }
}
