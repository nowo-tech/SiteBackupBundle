<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Unit\Incremental;

use Nowo\SiteBackupBundle\Incremental\BinlogPrerequisites;
use Nowo\SiteBackupBundle\Incremental\Check;
use Nowo\SiteBackupBundle\Incremental\MysqlClientBinlogServer;
use Nowo\SiteBackupBundle\Tests\Unit\Engine\EngineFixtures;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

use function array_map;
use function file_put_contents;
use function fileperms;
use function glob;
use function mkdir;
use function sprintf;

/**
 * 1.38.2: on a fresh volume (only var/site-backup exists) the binlog-check server probe stages its option file in a
 * work_dir it creates, and an unusable work_dir is reported by name and path.
 */
final class WorkDirProbeTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = EngineFixtures::tempDir('sbb-workdir-probe-');
        mkdir($this->dir . '/var/site-backup', 0o755, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    public function testTheServerProbeCreatesAMissingWorkDir(): void
    {
        $work   = $this->dir . '/var/site-backup/work';
        $server = new MysqlClientBinlogServer('mysql://bk:secret-REDACTED-TEST@127.0.0.1:3306/app', BinlogFakes::mysqlClient($this->dir), 30, $work);

        self::assertSame('9.7.2', $server->version());
        self::assertSame(0o700, fileperms($work) & 0o777);
        self::assertSame([], glob($work . '/*') ?: [], 'the option file directory outlived the call');
    }

    public function testBinlogCheckReportsAWritableWorkDir(): void
    {
        $work   = $this->dir . '/var/site-backup/work';
        $checks = (new BinlogPrerequisites(BinlogFakes::server([]), [], workDir: $work))->check();

        self::assertSame('work_dir', $checks[1]->name);
        self::assertSame(Check::OK, $checks[1]->status);
        self::assertStringContainsString($work, $checks[1]->detail);
        self::assertSame('server', $checks[2]->name);
        self::assertDirectoryExists($work);
    }

    public function testBinlogCheckNamesAnUnusableWorkDirAndStops(): void
    {
        file_put_contents($this->dir . '/var/site-backup/work', 'not a directory');
        $work   = $this->dir . '/var/site-backup/work/nested';
        $checks = (new BinlogPrerequisites(BinlogFakes::server([]), [], workDir: $work))->check();

        self::assertSame(['binaries', 'work_dir'], array_map(static fn (Check $c): string => $c->name, $checks));
        self::assertTrue($checks[1]->isFailure());
        self::assertSame(sprintf('backup.work_dir missing / not writable: "%s" (unable to create a private temporary directory for the backup staging tree).', $work), $checks[1]->detail);
        self::assertFalse(Check::allPass($checks));
    }

    public function testWithoutAWorkDirTheProbeStartsAtTheServer(): void
    {
        $checks = (new BinlogPrerequisites(BinlogFakes::server([]), [], workDir: ''))->check();

        self::assertSame('server', $checks[1]->name);
    }
}
