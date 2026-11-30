<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Unit\Engine;

use Closure;
use Nowo\SiteBackupBundle\Backup\BackupArchiver;
use Nowo\SiteBackupBundle\Command\BinlogCheckCommand;
use Nowo\SiteBackupBundle\Database\AccountFallback;
use Nowo\SiteBackupBundle\Database\BuiltinMysqlDumper;
use Nowo\SiteBackupBundle\Database\DedicatedAccountUrl;
use Nowo\SiteBackupBundle\Database\DumpImporter;
use Nowo\SiteBackupBundle\Database\TableStatsCollector;
use Nowo\SiteBackupBundle\Drill\DrillAccount;
use Nowo\SiteBackupBundle\EventSubscriber\LongRequestTimeLimitSubscriber;
use Nowo\SiteBackupBundle\Exception\DumpFailedException;
use Nowo\SiteBackupBundle\Incremental\BinlogCapture;
use Nowo\SiteBackupBundle\Incremental\BinlogCoordinates;
use Nowo\SiteBackupBundle\Incremental\BinlogPrerequisitesInterface;
use Nowo\SiteBackupBundle\Incremental\Check;
use Nowo\SiteBackupBundle\Incremental\MysqlBinlogTool;
use Nowo\SiteBackupBundle\Model\BackupOptions;
use Nowo\SiteBackupBundle\Restore\ChainRestorer;
use Nowo\SiteBackupBundle\Restore\RestoreOrchestrator;
use Nowo\SiteBackupBundle\Restore\RestorePathGuard;
use Nowo\SiteBackupBundle\Service\SiteBackupManager;
use Nowo\SiteBackupBundle\Settings\SiteBackupConfig;
use Nowo\SiteBackupBundle\Tests\Support\Settings\MutableConfigProvider;
use Nowo\SiteBackupBundle\Tests\Unit\Incremental\BinlogFakes;
use Nowo\SiteBackupBundle\Tests\Unit\Incremental\FakeBinlog;
use Nowo\SiteBackupBundle\Tests\Unit\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionProperty;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Throwable;

use function array_filter;
use function array_values;
use function count;
use function file_get_contents;
use function file_put_contents;
use function rawurlencode;
use function str_contains;

/**
 * 1.40: the runtime settings in the consumers (REQ-RUNTIME-004) and the Info items of the 1.39 audits: ZFF-v-I1 (loopback
 * spellings), ZFF-v-I2 (describe of a malformed URL), ZFF-v-I4 (a statistics lock timeout keeps the dump), ZFJ-I1
 * (one-time "no dedicated account" info), ZFJ-I2 (three binlog-check labels) and ZFJ-I3 (site_backup channel).
 */
final class Runtime140FixesTest extends TestCase
{
    private const LIVE = 'mysql://app:test-only@db:3306/app';

    private string $root;

    protected function setUp(): void
    {
        AccountFallback::resetNotices();
        $this->root = EngineFixtures::tempDir('sbb-140-');
        (new Filesystem())->mkdir([$this->root . '/project/config', $this->root . '/bin']);
        file_put_contents($this->root . '/project/config/app.yaml', 'a: b');
    }

    protected function tearDown(): void
    {
        AccountFallback::resetNotices();
        (new Filesystem())->remove($this->root);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideLoopbackSpellings(): iterable
    {
        yield '0.0.0.0' => ['mysql://app:pw@0.0.0.0/x', 'mysql://app:pw@localhost/app'];
        yield 'compressed ::1' => ['mysql://app:pw@[0::1]/x', 'mysql://app:pw@127.0.0.1/app'];
        yield 'IPv4-mapped loopback' => ['mysql://app:pw@[::ffff:127.0.0.1]/x', 'mysql://app:pw@localhost/app'];
        yield 'IPv4-mapped, hex' => ['mysql://app:pw@[::ffff:7f00:2]/x', 'mysql://app:pw@[::1]/app'];
        yield 'IPv4-compatible loopback' => ['mysql://app:pw@[::127.0.0.1]/x', 'mysql://app:pw@localhost/app'];
        yield 'unspecified IPv6' => ['mysql://app:pw@[::]/x', 'mysql://app:pw@localhost/app'];
    }

    #[DataProvider('provideLoopbackSpellings')]
    public function testZffvI1LoopbackSpellingsAreTheSameLocalServer(string $drill, string $live): void
    {
        self::assertFalse(DedicatedAccountUrl::isDedicated($drill, $live));
    }

    public function testZffvI1OtherIpv6HostsStayDedicated(): void
    {
        self::assertTrue(DedicatedAccountUrl::isDedicated('mysql://app:pw@[::ffff:10.0.0.1]/x', 'mysql://app:pw@localhost/app'));
        self::assertTrue(DedicatedAccountUrl::isDedicated('mysql://app:pw@[2001:db8::1]/x', 'mysql://app:pw@[::1]/app'));
        self::assertTrue(DedicatedAccountUrl::isDedicated('mysql://app:pw@[fe80::1]/x', 'mysql://app:pw@localhost/app'));
    }

    public function testZffvI2MalformedUrlIsNotDescribed(): void
    {
        // An unencoded "/" after a numeric start in the user info: parse_url sees host "app" and a port made of
        // those digits. The URL is assembled from parts (fixture digits only).
        $digits   = '12345';
        $userInfo = 'app:' . $digits;
        self::assertSame('(not a valid MySQL / MariaDB URL)', DedicatedAccountUrl::describe('mysql://' . $userInfo . '/x@db/app'));
        self::assertSame('app@db:3306', DedicatedAccountUrl::describe('mysql://' . $userInfo . rawurlencode('/') . 'x@db/app'));
    }

    public function testZffvI4StatisticsLockTimeoutKeepsTheDumpWithAWarning(): void
    {
        $locked = EngineFixtures::client($this->root . '/bin', 'locked-mysql', <<<'SH'
            echo "ERROR 1205 (HY000) at line 1: Lock wait timeout exceeded; try restarting transaction" >&2
            exit 1
            SH);
        $archiver = new BackupArchiver($this->root . '/project', $this->root . '/storage', ['config'], [], 'echo "-- dump"', 60, workDir: $this->root . '/work', statsCollector: new TableStatsCollector(self::LIVE, $locked));

        $artifact = $archiver->create(new BackupOptions(includeFiles: false, recordTableStats: true));

        self::assertArrayNotHasKey('table_stats', $artifact->getMeta());
        self::assertContains('Table statistics: a table stayed locked for more than 5 seconds (a long transaction or a schema change on it). Retry later or raise backup.drill.stats_lock_wait_timeout. The backup was kept without table statistics (the restore drill cannot check it).', $artifact->getMeta()['warnings']);

        // Any other statistics failure still fails the backup.
        $broken = EngineFixtures::client($this->root . '/bin', 'broken-mysql', "echo 'ERROR 1045 (28000): Access denied' >&2\nexit 1");
        $this->expectException(DumpFailedException::class);
        $this->expectExceptionMessage('Table statistics failed');
        (new BackupArchiver($this->root . '/project', $this->root . '/storage2', ['config'], [], 'echo "-- dump"', 60, workDir: $this->root . '/work', statsCollector: new TableStatsCollector(self::LIVE, $broken)))->create(new BackupOptions(includeFiles: false, recordTableStats: true));
    }

    public function testStatsLockWaitAndDrillClientsFollowThePort(): void
    {
        $log    = $this->root . '/args';
        $client = EngineFixtures::client($this->root . '/bin', 'fake-mysql', 'for a in "$@"; do echo "$a" >> "' . $log . '"; done');
        $host   = new MutableConfigProvider();

        $host->config = new SiteBackupConfig(statsLockWaitTimeout: 12);
        (new TableStatsCollector(self::LIVE, $client, false, 60, 5, $host))->collect();
        self::assertStringContainsString("--init-command=SET SESSION lock_wait_timeout=12\n", (string) file_get_contents($log));

        $drillStats = DrillAccount::collector('mysql://drill:pw@db/x', self::LIVE, new TableStatsCollector(self::LIVE), 'mysql', false, 60, 7, $host);
        self::assertSame($host, (new ReflectionProperty(TableStatsCollector::class, 'settings'))->getValue($drillStats));
        $drillImporter = DrillAccount::importer('mysql://drill:pw@db/x', self::LIVE, new DumpImporter(self::LIVE), 'mysql', false, 60, $host);
        self::assertSame($host, (new ReflectionProperty(DumpImporter::class, 'settings'))->getValue($drillImporter));
    }

    public function testRetentionAndTableStatsDefaultFollowThePortAndInvalidRetentionDeletesNothing(): void
    {
        $clock    = new MockClock('2026-11-30 10:00:00');
        $archiver = new BackupArchiver($this->root . '/project', $this->root . '/storage', ['config'], [], null, 60, clock: $clock);
        $logger   = new RecordingLogger();
        $host     = new MutableConfigProvider();
        $manager  = new SiteBackupManager($archiver, new RestoreOrchestrator($this->root . '/project', $archiver, new MemoryRestoreProgressStorage(), []), new MemoryHistoryStorage(), clock: $clock, logger: $logger, settings: $host);

        for ($i = 0; $i < 3; ++$i) {
            $manager->createBackup();
            $clock->modify('+1 minute');
        }
        self::assertCount(3, $archiver->listArtifacts(), 'no retention by default');

        // An invalid value from the port: fail closed, nothing deleted, the setting named (not its value).
        $host->config = new SiteBackupConfig(retentionKeepLast: -1);
        $manager->createBackup();
        $clock->modify('+1 minute');
        self::assertCount(4, $archiver->listArtifacts());
        self::assertContains('warning SiteBackup: backup.retention is invalid (keep_last / max_age_days must be integers >= 0); nothing was deleted.', $logger->lines());

        // Changed at runtime: the next backup applies it.
        $host->config = new SiteBackupConfig(retentionKeepLast: 2, recordTableStats: true);
        self::assertTrue($manager->defaultOptions()->recordTableStats);
        $manager->createBackup(new BackupOptions());
        self::assertCount(2, $archiver->listArtifacts(), 'keep_last 2: the new backup and the newest previous one');
    }

    public function testTimeLimitFollowsTheRuntimeTimeout(): void
    {
        $limits = [];
        $host   = new MutableConfigProvider();
        $set    = static function (int $seconds) use (&$limits): bool {
            $limits[] = $seconds;

            return true;
        };
        $subscriber = new LongRequestTimeLimitSubscriber(['/_site_backup'], 600, Closure::fromCallable($set), $host);
        $event      = new RequestEvent($this->createMock(HttpKernelInterface::class), Request::create('/_site_backup/create'), HttpKernelInterface::MAIN_REQUEST);

        $subscriber->onKernelRequest($event);
        $host->config = new SiteBackupConfig(processTimeout: 3600);
        $subscriber->onKernelRequest($event);
        (new LongRequestTimeLimitSubscriber(['/_site_backup'], 600, Closure::fromCallable($set)))->onKernelRequest($event);

        self::assertSame([600, 3600, 600], $limits);
    }

    public function testZfjI2BinlogCheckLabelsSayWhyTheAppAccountIsUsed(): void
    {
        $checks = $this->createMock(BinlogPrerequisitesInterface::class);
        $checks->method('check')->willReturn([Check::ok('log_bin', 'on')]);
        $same = 'mysql://app:test-only@db/other_schema';

        $cases = [
            [AccountFallback::SOURCE_UNSET, self::LIVE, 'app account, no dedicated URL: backup.database.binlog_url is not set (app@db:3306)'],
            [AccountFallback::SOURCE_FALLBACK, self::LIVE, 'fallback: app account, backup.database.binlog_fallback_to_database_url is on (app@db:3306)'],
            [AccountFallback::SOURCE_DEDICATED, $same, 'same account as backup.database.url: backup.database.binlog_url names the app account (app@db:3306)'],
            [null, self::LIVE, 'fallback: app account (app@db:3306)'],
        ];
        foreach ($cases as [$source, $url, $label]) {
            $tester = new CommandTester(new BinlogCheckCommand($checks, $url, 'mysql://restore:r3st0re@db/app', self::LIVE, $source, AccountFallback::SOURCE_DEDICATED));
            $tester->execute([]);
            self::assertStringContainsString($label, $tester->getDisplay());
            self::assertStringContainsString('restore@db:3306 (backup.database.restore_url)', $tester->getDisplay());
            self::assertStringNotContainsString('test-only', $tester->getDisplay());
            self::assertStringNotContainsString('r3st0re', $tester->getDisplay());
        }
    }

    public function testZfjI1NoDedicatedAccountIsLoggedOncePerProcess(): void
    {
        $tools  = $this->root . '/tools';
        $logger = new RecordingLogger();
        (new Filesystem())->mkdir($tools . '/server');
        $server  = BinlogFakes::server([['name' => 'binlog.000002', 'size' => 2000]]);
        $capture = new BinlogCapture($server, self::LIVE, new MysqlBinlogTool(BinlogFakes::mysqlbinlog($tools)), $this->root . '/work', accountSource: AccountFallback::SOURCE_UNSET, logger: $logger);
        for ($i = 0; $i < 3; ++$i) {
            try {
                $capture->capture(new BinlogCoordinates('binlog.000002', 4, '00000000-0000-0000-0000-000000000001'), 'app');
            } catch (Throwable) {
                // The fake server is not the one of the coordinates: only the notice matters here.
            }
        }
        $dedicated = new BinlogCapture($server, self::LIVE, new MysqlBinlogTool(BinlogFakes::mysqlbinlog($tools)), $this->root . '/work', accountSource: AccountFallback::SOURCE_DEDICATED, logger: $logger);
        try {
            $dedicated->capture(new BinlogCoordinates('binlog.000002', 4, '00000000-0000-0000-0000-000000000001'), 'app');
        } catch (Throwable) {
        }

        $dump = EngineFixtures::script($tools, 'fake-dump', <<<'SH'
            if [ "$1" = "--version" ]; then echo "mysqldump  Ver 9.7.2 for Linux on x86_64 (MySQL Community Server - GPL)"; exit 0; fi
            for a in "$@"; do case "$a" in --result-file=*) out="${a#--result-file=}";; esac; done
            printf -- "-- CHANGE REPLICATION SOURCE TO SOURCE_LOG_FILE='binlog.000002', SOURCE_LOG_POS=1480;\nCREATE TABLE t (id INT);\n-- Dump completed\n" > "$out"
            SH);
        FakeBinlog::write($tools . '/server/binlog.000002', [127, 1480, 2000]);
        $clock        = new MockClock('2026-11-01 00:00:00 UTC');
        $tool         = new MysqlBinlogTool(BinlogFakes::mysqlbinlog($tools));
        $chainCapture = new BinlogCapture($server, self::LIVE, $tool, $this->root . '/work', $clock);
        $archiver     = new BackupArchiver($this->root . '/project', $this->root . '/storage', ['config'], [], null, 60, clock: $clock, builtinDumper: new BuiltinMysqlDumper(self::LIVE, $dump), workDir: $this->root . '/work', binlogCapture: $chainCapture, binlogServer: $server);
        $restorer     = new ChainRestorer($archiver, RestorePathGuard::fromArchiver($this->root . '/project', [], $archiver), $this->root . '/project', new DumpImporter(self::LIVE, BinlogFakes::mysqlClient($tools)), accountSource: AccountFallback::SOURCE_UNSET, logger: $logger);
        $manager      = new SiteBackupManager($archiver, new RestoreOrchestrator($this->root . '/project', $archiver, new MemoryRestoreProgressStorage(), []), new MemoryHistoryStorage(), clock: $clock, chainRestorer: $restorer);
        $full         = $manager->createBackup(new BackupOptions(includeFiles: false, recordBinlogCoordinates: true));
        $chain        = $manager->resolveChain($full->getId());
        for ($i = 0; $i < 2; ++$i) {
            try {
                $restorer->restore($chain);
            } catch (Throwable) {
                // Stand-in clients: only the notice matters here.
            }
        }

        $notices = array_values(array_filter($logger->lines(), static fn (string $l): bool => str_contains($l, 'is not set:')));
        self::assertSame([
            'info SiteBackup: backup.database.binlog_url is not set: binlog captures use the account of backup.database.url. Set binlog_url to a dedicated account with only the needed grants.',
            'info SiteBackup: backup.database.restore_url is not set: chain restores use the account of backup.database.url. Set restore_url to a dedicated account with only the needed grants.',
        ], $notices);

        // Without a logger there is nothing to say, and nothing is remembered.
        $records = count($logger->records);
        AccountFallback::resetNotices();
        AccountFallback::noticeUnset(AccountFallback::RESTORE, null);
        self::assertCount($records, $logger->records);
        AccountFallback::noticeUnset(AccountFallback::RESTORE, $logger);
        self::assertCount($records + 1, $logger->records);
    }

    public function testZfjI3ChannelLoggerFactory(): void
    {
        $logger = new RecordingLogger();
        self::assertSame($logger, AccountFallback::channelLogger($logger));
        self::assertInstanceOf(NullLogger::class, AccountFallback::channelLogger());
        self::assertSame(AccountFallback::SOURCE_DEDICATED, AccountFallback::source(self::LIVE, false));
        self::assertSame(AccountFallback::SOURCE_FALLBACK, AccountFallback::source(' ', 'true'));
        self::assertSame(AccountFallback::SOURCE_REFUSED, AccountFallback::source(null, false));
    }
}
