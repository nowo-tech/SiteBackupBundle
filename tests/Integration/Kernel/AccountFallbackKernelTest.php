<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Integration\Kernel;

use Nowo\SiteBackupBundle\Command\BinlogCheckCommand;
use Nowo\SiteBackupBundle\Database\AccountFallback;
use Nowo\SiteBackupBundle\Database\BuiltinMysqlDumper;
use Nowo\SiteBackupBundle\Database\DumpImporter;
use Nowo\SiteBackupBundle\Exception\BinlogUnavailableException;
use Nowo\SiteBackupBundle\Exception\DumpFailedException;
use Nowo\SiteBackupBundle\Incremental\BinlogCapture;
use Nowo\SiteBackupBundle\Incremental\MysqlClientBinlogServer;
use Nowo\SiteBackupBundle\Tests\Unit\Engine\EngineFixtures;
use Nowo\SiteBackupBundle\Tests\Unit\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Filesystem\Filesystem;

use function array_filter;
use function array_values;
use function implode;
use function str_contains;
use function sys_get_temp_dir;
use function uniqid;

/**
 * 1.39.1 (Beacon 2026-11-30): binlog_url / restore_url that resolve empty, blank or unset at runtime fail closed (as
 * in 1.38) unless backup.database.{binlog,restore}_fallback_to_database_url is on; a literal null or '' stays
 * backup.database.url (1.36–1.38); the drill keeps its 1.39.0 rule (DrillUrlKernelTest).
 */
final class AccountFallbackKernelTest extends TestCase
{
    private const DEDICATED = 'dedicated';

    private const LIVE = 'live';

    private const FALLBACK = 'fallback';

    private const REFUSED = 'refused';

    private string $baseDir;

    protected function setUp(): void
    {
        AccountFallback::resetNotices();
        $this->baseDir = sys_get_temp_dir() . '/sb_account_fallback_kernel_' . uniqid('', true);
        (new Filesystem())->mkdir($this->baseDir . '/tools');
    }

    protected function tearDown(): void
    {
        AccountFallback::resetNotices();
        (new Filesystem())->remove($this->baseDir);
    }

    /**
     * @return iterable<string, array{string|null, array<string, mixed>, string}>
     */
    public static function provideAccounts(): iterable
    {
        $runtimeUnset = [
            'env unset'     => '%env(default::' . DrillUrlEnvVarLoader::UNSET . ')%',
            'env empty'     => '%env(default::' . DrillUrlEnvVarLoader::EMPTY . ')%',
            'env blank'     => '%env(default::' . DrillUrlEnvVarLoader::BLANK . ')%',
            'literal blank' => " \t",
        ];
        $on = ['binlog_fallback_to_database_url' => true, 'restore_fallback_to_database_url' => true];
        foreach ($runtimeUnset as $name => $value) {
            yield $name . ', flag off' => [$value, [], self::REFUSED];
            yield $name . ', flag on' => [$value, $on, self::FALLBACK];
        }
        $envOn  = '%env(bool:' . DrillUrlEnvVarLoader::FLAG_ON . ')%';
        $envOff = '%env(bool:' . DrillUrlEnvVarLoader::FLAG_OFF . ')%';
        yield 'env empty, flag env on' => [$runtimeUnset['env empty'], ['binlog_fallback_to_database_url' => $envOn, 'restore_fallback_to_database_url' => $envOn], self::FALLBACK];
        yield 'env empty, flag env off' => [$runtimeUnset['env empty'], ['binlog_fallback_to_database_url' => $envOff, 'restore_fallback_to_database_url' => $envOff], self::REFUSED];
        yield 'env empty, flag literal false' => [$runtimeUnset['env empty'], ['binlog_fallback_to_database_url' => false, 'restore_fallback_to_database_url' => false], self::REFUSED];

        // 1.36–1.38: a literal null or '' names no dedicated account, so it is backup.database.url (no notice).
        foreach (['literal empty' => '', 'null' => null] as $name => $value) {
            yield $name . ', flag off' => [$value, [], self::LIVE];
            yield $name . ', flag on' => [$value, $on, self::LIVE];
        }
        foreach (['env set' => '%env(default::' . DrillUrlEnvVarLoader::SET . ')%', 'literal URL' => DrillUrlEnvVarLoader::DRILL_URL] as $name => $value) {
            yield $name . ', flag off' => [$value, [], self::DEDICATED];
            yield $name . ', flag on' => [$value, $on, self::DEDICATED];
        }
    }

    /**
     * @param array<string, mixed> $flags
     */
    #[DataProvider('provideAccounts')]
    public function testAccountsAreDecidedAtRuntime(?string $accountUrl, array $flags, string $expected): void
    {
        $ran    = $this->baseDir . '/tools/ran';
        $binary = EngineFixtures::script($this->baseDir . '/tools', 'recording-binary', 'echo "$*" >> ' . $ran . "\nexit 1");
        $dump   = $this->baseDir . '/dump.sql';
        (new Filesystem())->dumpFile($dump, "CREATE TABLE t (id INT);\n");
        $kernel = new DrillUrlTestKernel($this->baseDir, $accountUrl, DrillUrlEnvVarLoader::LIVE_URL, $flags + ['client_binary' => $binary, 'binary' => $binary, 'mysqlbinlog_binary' => $binary]);
        $kernel->boot();

        try {
            $container = $kernel->getContainer()->get('test.service_container');
            self::assertInstanceOf(ContainerInterface::class, $container);

            $server  = $container->get(MysqlClientBinlogServer::class);
            $capture = $container->get(BinlogCapture::class);
            $dumper  = $container->get(BuiltinMysqlDumper::class);
            $import  = $container->get('nowo_site_backup.chain.importer');
            $check   = $container->get(BinlogCheckCommand::class);
            self::assertInstanceOf(MysqlClientBinlogServer::class, $server);
            self::assertInstanceOf(DumpImporter::class, $import);
            self::assertInstanceOf(BinlogCheckCommand::class, $check);

            $binlogUrls = [
                (new ReflectionProperty(MysqlClientBinlogServer::class, 'databaseUrl'))->getValue($server),
                (new ReflectionProperty(BinlogCapture::class, 'databaseUrl'))->getValue($capture),
                (new ReflectionProperty(BuiltinMysqlDumper::class, 'binlogDatabaseUrl'))->getValue($dumper),
                (new ReflectionProperty(BinlogCheckCommand::class, 'binlogAccountUrl'))->getValue($check),
            ];
            $restoreUrls = [
                (new ReflectionProperty(DumpImporter::class, 'databaseUrl'))->getValue($import),
                (new ReflectionProperty(BinlogCheckCommand::class, 'restoreAccountUrl'))->getValue($check),
            ];
            $this->assertAccount($expected, AccountFallback::BINLOG, $binlogUrls);
            $this->assertAccount($expected, AccountFallback::RESTORE, $restoreUrls);

            $logger = $container->get('logger');
            self::assertInstanceOf(RecordingLogger::class, $logger);
            $notices = array_values(array_filter($logger->lines(), static fn (string $l): bool => str_contains($l, '_fallback_to_database_url is on')));
            if ($expected === self::FALLBACK) {
                // Once per process and account, however many services resolved the account.
                self::assertSame([
                    'notice SiteBackup: backup.database.binlog_url is empty or unset and backup.database.binlog_fallback_to_database_url is on: binlog captures use the account of backup.database.url (app@db:3306).',
                    'notice SiteBackup: backup.database.restore_url is empty or unset and backup.database.restore_fallback_to_database_url is on: chain restores use the account of backup.database.url (app@db:3306).',
                ], $notices);
            } else {
                self::assertSame([], $notices);
            }

            if ($expected === self::REFUSED) {
                try {
                    $import->import($dump);
                    self::fail('the chain importer ran without a restore account');
                } catch (DumpFailedException $e) {
                    self::assertStringContainsString('restore account not configured: set backup.database.restore_url or enable backup.database.restore_fallback_to_database_url', $e->getMessage());
                }
                try {
                    $server->version();
                    self::fail('the binlog client ran without a binlog account');
                } catch (BinlogUnavailableException $e) {
                    self::assertStringContainsString('binlog account not configured: set backup.database.binlog_url or enable backup.database.binlog_fallback_to_database_url', $e->getMessage());
                }
                self::assertFileDoesNotExist($ran, 'no process was started');
            }

            // binlog-check: the account rows (its prerequisite checks fail here: the binaries are stand-ins).
            $tester = new CommandTester($check);
            $tester->execute([]);
            $display = $tester->getDisplay();
            $rows    = [
                self::REFUSED => ['refused: not configured (set backup.database.binlog_url', 'refused: not configured (set backup.database.restore_url'],
                // 1.40 (ZFJ-I2): the opt-in fallback and "no dedicated URL" have their own labels.
                self::FALLBACK  => ['fallback: app account, backup.database.binlog_fallback_to_database_url is on (app@db:3306)', 'fallback: app account, backup.database.restore_fallback_to_database_url is on (app@db:3306)'],
                self::LIVE      => ['app account, no dedicated URL: backup.database.binlog_url is not set (app@db:3306)', 'app account, no dedicated URL: backup.database.restore_url is not set (app@db:3306)'],
                self::DEDICATED => ['drill@db:3306 (backup.database.binlog_url)', 'drill@db:3306 (backup.database.restore_url)'],
            ][$expected];
            foreach ($rows as $row) {
                self::assertStringContainsString($row, $display);
            }

            // No password anywhere: logs, binlog-check output.
            self::assertStringNotContainsString('test-only', $display . implode("\n", $logger->lines()));
        } finally {
            $kernel->shutdown();
        }
    }

    /**
     * @param list<mixed> $urls
     */
    private function assertAccount(string $expected, string $account, array $urls): void
    {
        foreach ($urls as $i => $url) {
            match ($expected) {
                self::DEDICATED            => self::assertSame(DrillUrlEnvVarLoader::DRILL_URL, $url, $account . ' #' . $i),
                self::LIVE, self::FALLBACK => self::assertSame(DrillUrlEnvVarLoader::LIVE_URL, $url, $account . ' #' . $i),
                default                    => self::assertSame(
                    $account . ' account not configured: set backup.database.' . $account . '_url or enable backup.database.' . $account . '_fallback_to_database_url',
                    AccountFallback::refusal($url),
                    $account . ' #' . $i,
                ),
            };
        }
    }
}
