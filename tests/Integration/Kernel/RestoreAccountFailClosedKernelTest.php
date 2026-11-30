<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Integration\Kernel;

use Nowo\SiteBackupBundle\Database\DumpImporter;
use Nowo\SiteBackupBundle\Exception\BinlogUnavailableException;
use Nowo\SiteBackupBundle\Exception\DumpFailedException;
use Nowo\SiteBackupBundle\Incremental\MysqlClientBinlogServer;
use Nowo\SiteBackupBundle\Tests\Unit\Engine\EngineFixtures;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Filesystem\Filesystem;

use function sys_get_temp_dir;
use function uniqid;

/**
 * Regression test of the 1.39.0 least-privilege bug (Beacon 2026-11-30), written against the 1.39.0 API only so it
 * runs (and fails) on 1.39.0: a host ships `BACKUP_RESTORE_DATABASE_URL=` / `BACKUP_BINLOG_DATABASE_URL=` empty and
 * never sets the new fallback flags. 1.39.0 restored and captured with the live app account; 1.38 and 1.39.1 refuse
 * before any client process starts.
 */
final class RestoreAccountFailClosedKernelTest extends TestCase
{
    private string $baseDir;

    protected function setUp(): void
    {
        $this->baseDir = sys_get_temp_dir() . '/sb_restore_fail_closed_' . uniqid('', true);
        (new Filesystem())->mkdir($this->baseDir . '/tools');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->baseDir);
    }

    public function testEmptyAccountEnvVarsAreRefusedByDefault(): void
    {
        $ran    = $this->baseDir . '/tools/ran';
        $binary = EngineFixtures::script($this->baseDir . '/tools', 'recording-binary', 'echo "$*" >> ' . $ran . "\nexit 1");
        $dump   = $this->baseDir . '/dump.sql';
        (new Filesystem())->dumpFile($dump, "CREATE TABLE t (id INT);\n");
        $kernel = new DrillUrlTestKernel($this->baseDir, '%env(' . DrillUrlEnvVarLoader::EMPTY . ')%', DrillUrlEnvVarLoader::LIVE_URL, ['client_binary' => $binary]);
        $kernel->boot();

        try {
            $container = $kernel->getContainer()->get('test.service_container');
            self::assertInstanceOf(ContainerInterface::class, $container);

            $import = $container->get('nowo_site_backup.chain.importer');
            self::assertInstanceOf(DumpImporter::class, $import);
            self::assertNotSame(DrillUrlEnvVarLoader::LIVE_URL, (new ReflectionProperty(DumpImporter::class, 'databaseUrl'))->getValue($import), 'chain restores must not use the app account');
            try {
                $import->import($dump);
                self::fail('the chain importer ran with the app account');
            } catch (DumpFailedException $e) {
                self::assertStringContainsString('restore account not configured', $e->getMessage());
            }

            $server = $container->get(MysqlClientBinlogServer::class);
            self::assertInstanceOf(MysqlClientBinlogServer::class, $server);
            self::assertNotSame(DrillUrlEnvVarLoader::LIVE_URL, (new ReflectionProperty(MysqlClientBinlogServer::class, 'databaseUrl'))->getValue($server), 'captures must not use the app account');
            try {
                $server->version();
                self::fail('the binlog client ran with the app account');
            } catch (BinlogUnavailableException $e) {
                self::assertStringContainsString('binlog account not configured', $e->getMessage());
            }

            self::assertFileDoesNotExist($ran, 'no client process was started');
        } finally {
            $kernel->shutdown();
        }
    }
}
