<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Unit\Incremental;

use Nowo\SiteBackupBundle\Backup\BackupArchiver;
use Nowo\SiteBackupBundle\Database\AccountFallback;
use Nowo\SiteBackupBundle\Database\BuiltinMysqlDumper;
use Nowo\SiteBackupBundle\Database\DumpImporter;
use Nowo\SiteBackupBundle\Exception\ChainBrokenException;
use Nowo\SiteBackupBundle\Incremental\BinlogCapture;
use Nowo\SiteBackupBundle\Incremental\BinlogReplayer;
use Nowo\SiteBackupBundle\Incremental\MysqlBinlogTool;
use Nowo\SiteBackupBundle\Model\BackupOptions;
use Nowo\SiteBackupBundle\Restore\ChainRestorer;
use Nowo\SiteBackupBundle\Restore\RestoreOrchestrator;
use Nowo\SiteBackupBundle\Restore\RestorePathGuard;
use Nowo\SiteBackupBundle\Service\SiteBackupManager;
use Nowo\SiteBackupBundle\Tests\Unit\Engine\EngineFixtures;
use Nowo\SiteBackupBundle\Tests\Unit\Engine\MemoryHistoryStorage;
use Nowo\SiteBackupBundle\Tests\Unit\Engine\MemoryRestoreProgressStorage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

use function file_put_contents;

/**
 * 1.39.1: a chain restore with an unconfigured restore account (restore_url empty, fallback flag off) is refused before
 * any archive check, extraction or client process; nothing is applied.
 */
final class ChainRestoreAccountTest extends TestCase
{
    private const URL = 'mysql://bk@127.0.0.1:3306/app';

    private string $root;

    private string $project;

    private string $tools;

    private MockClock $clock;

    protected function setUp(): void
    {
        $this->root    = EngineFixtures::tempDir('sbb-chain-account-');
        $this->project = $this->root . '/project';
        $this->tools   = $this->root . '/tools';
        (new Filesystem())->mkdir([$this->project . '/config', $this->root . '/work', $this->tools . '/server']);
        file_put_contents($this->project . '/config/app.yaml', 'a');
        $this->clock = new MockClock('2026-11-01 00:00:00 UTC');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    public function testUnconfiguredRestoreAccountRefusesBeforeAnyProcess(): void
    {
        $dump = EngineFixtures::script($this->tools, 'fake-dump', <<<'SH'
            if [ "$1" = "--version" ]; then echo "mysqldump  Ver 9.7.2 for Linux on x86_64 (MySQL Community Server - GPL)"; exit 0; fi
            for a in "$@"; do case "$a" in --result-file=*) out="${a#--result-file=}";; esac; done
            printf -- "-- CHANGE REPLICATION SOURCE TO SOURCE_LOG_FILE='binlog.000002', SOURCE_LOG_POS=1480;\nCREATE TABLE t (id INT);\n-- Dump completed\n" > "$out"
            SH);
        $server = BinlogFakes::server([['name' => 'binlog.000002', 'size' => 2000]]);
        FakeBinlog::write($this->tools . '/server/binlog.000002', [127, 1480, 2000]);
        $tool     = new MysqlBinlogTool(BinlogFakes::mysqlbinlog($this->tools));
        $capture  = new BinlogCapture($server, self::URL, $tool, $this->root . '/work', $this->clock);
        $archiver = new BackupArchiver($this->project, $this->root . '/storage', ['config'], [], null, 60, clock: $this->clock, builtinDumper: new BuiltinMysqlDumper(self::URL, $dump), workDir: $this->root . '/work', binlogCapture: $capture, binlogServer: $server);

        $refused  = AccountFallback::resolve('', self::URL, false, AccountFallback::RESTORE);
        $client   = BinlogFakes::mysqlClient($this->tools);
        $restorer = new ChainRestorer($archiver, RestorePathGuard::fromArchiver($this->project, [], $archiver), $this->project, new DumpImporter($refused, $client), new BinlogReplayer($refused, $tool, $client, 30, $this->root . '/work'));
        $manager  = new SiteBackupManager(
            archiver: $archiver,
            restoreOrchestrator: new RestoreOrchestrator($this->project, $archiver, new MemoryRestoreProgressStorage(), []),
            historyStorage: new MemoryHistoryStorage(),
            clock: $this->clock,
            chainRestorer: $restorer,
        );
        $full = $manager->createBackup(new BackupOptions(includeFiles: false, recordBinlogCoordinates: true));
        (new Filesystem())->remove([$this->tools . '/args', $this->tools . '/binlog-args']);

        try {
            $manager->restoreChain($full->getId());
            self::fail('a chain was restored without a restore account');
        } catch (ChainBrokenException $e) {
            self::assertStringContainsString('restore account not configured: set backup.database.restore_url or enable backup.database.restore_fallback_to_database_url', $e->getMessage());
        }
        self::assertFileDoesNotExist($this->tools . '/args', 'no mysql client ran');
        self::assertFileDoesNotExist($this->tools . '/binlog-args', 'no mysqlbinlog ran');

        // Only the importer refused (no replayer configured): the same refusal.
        $importerOnly = new ChainRestorer($archiver, RestorePathGuard::fromArchiver($this->project, [], $archiver), $this->project, new DumpImporter($refused, $client));
        try {
            $importerOnly->restore($manager->resolveChain($full->getId()));
            self::fail('a chain was restored without a restore account');
        } catch (ChainBrokenException $e) {
            self::assertStringContainsString('restore account not configured', $e->getMessage());
        }
    }
}
