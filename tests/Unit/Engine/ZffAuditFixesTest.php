<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Unit\Engine;

use Nowo\SiteBackupBundle\Backup\BackupArchiver;
use Nowo\SiteBackupBundle\Command\BinlogCheckCommand;
use Nowo\SiteBackupBundle\Command\CreateBackupCommand;
use Nowo\SiteBackupBundle\Database\BuiltinMysqlDumper;
use Nowo\SiteBackupBundle\Database\DedicatedAccountUrl;
use Nowo\SiteBackupBundle\Database\DumpImporter;
use Nowo\SiteBackupBundle\Database\TableStatsCollector;
use Nowo\SiteBackupBundle\DependencyInjection\Configuration;
use Nowo\SiteBackupBundle\Drill\DrillAccount;
use Nowo\SiteBackupBundle\Exception\DumpFailedException;
use Nowo\SiteBackupBundle\Exception\InvalidBackupOptionsException;
use Nowo\SiteBackupBundle\Incremental\BinlogPrerequisitesInterface;
use Nowo\SiteBackupBundle\Incremental\Check;
use Nowo\SiteBackupBundle\Model\BackupOptions;
use Nowo\SiteBackupBundle\Restore\RestoreOrchestrator;
use Nowo\SiteBackupBundle\Service\SiteBackupManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

use function file_get_contents;
use function implode;
use function ini_get;
use function ini_set;
use function preg_replace;
use function substr_count;

/**
 * Pre-tag audit ZFF of 1.39.0: the drill account compared by connection (L1), the effective binlog / restore accounts
 * in binlog-check (L2), lock_wait_timeout on the table statistics (L3), the narrowed masking warning (I1), a PCRE
 * failure in the error scan (I2) and the missing cases (I3).
 */
final class ZffAuditFixesTest extends TestCase
{
    private const LIVE = 'mysql://app:pw@db:3306/app?serverVersion=8.0.32&charset=utf8mb4';

    private string $root;

    protected function setUp(): void
    {
        $this->root = EngineFixtures::tempDir('sbb-zff-');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function provideAccounts(): iterable
    {
        // Same account, other text: the live account (not dedicated).
        yield 'other database, no port, no query' => ['mysql://app:pw@db/nowo_drill', self::LIVE, false];
        yield 'same URL' => [self::LIVE, self::LIVE, false];
        yield 'query parameters' => ['mysql://app:pw@db/app?charset=utf8', 'mysql://app:pw@db/app', false];
        yield 'explicit default port' => ['mysql://app:pw@db:3306/x', 'mysql://app:pw@db/app', false];
        yield 'host case' => ['mysql://app:pw@DB.Example.COM/x', 'mysql://app:pw@db.example.com/app', false];
        yield 'percent-encoded user' => ['mysql://%61pp:pw@db/x', 'mysql://app:pw@db/app', false];
        yield 'other password' => ['mysql://app:other@db/x', 'mysql://app:pw@db/app', false];
        yield 'other scheme' => ['mariadb://app:pw@db/x', 'mysql://app:pw@db/app', false];
        yield 'localhost vs 127.0.0.1' => ['mysql://app:pw@localhost/x', 'mysql://app:pw@127.0.0.1/app', false];
        yield '127.0.0.1 vs ::1' => ['mysql://app:pw@127.0.0.1/x', 'mysql://app:pw@[::1]/app', false];
        yield 'loopback 127.0.0.2' => ['mysql://app:pw@127.0.0.2/x', 'mysql://app:pw@localhost/app', false];
        yield 'same socket' => ['mysql://app:pw@localhost/x?unix_socket=/run/mysqld/mysqld.sock', 'mysql://app:pw@localhost/app?unix_socket=/run/mysqld/mysqld.sock', false];
        yield 'socket vs localhost' => ['mysql://app:pw@localhost/x?unix_socket=/run/mysqld/mysqld.sock', 'mysql://app:pw@127.0.0.1/app', false];
        yield 'localhost vs socket' => ['mysql://app:pw@localhost/x', 'mysql://app:pw@localhost/app?unix_socket=/run/mysqld/mysqld.sock', false];
        yield 'drill URL does not parse' => ['not a url', self::LIVE, false];
        yield 'live URL does not parse' => ['mysql://drill:pw@db/x', 'postgres://app@db/app', false];

        // Another account: dedicated.
        yield 'other user' => ['mysql://drill:pw@db/x', self::LIVE, true];
        yield 'user case' => ['mysql://App:pw@db/x', 'mysql://app:pw@db/app', true];
        yield 'other host' => ['mysql://app:pw@db2/x', 'mysql://app:pw@db/app', true];
        yield 'other port' => ['mysql://app:pw@db:3307/x', 'mysql://app:pw@db/app', true];
        yield 'loopback, other port' => ['mysql://app:pw@localhost:3307/x', 'mysql://app:pw@127.0.0.1/app', true];
        yield 'other socket' => ['mysql://app:pw@localhost/x?unix_socket=/run/a.sock', 'mysql://app:pw@localhost/app?unix_socket=/run/b.sock', true];
        yield 'socket vs remote host' => ['mysql://app:pw@localhost/x?unix_socket=/run/a.sock', 'mysql://app:pw@db/app', true];
        yield 'remote host vs socket' => ['mysql://app:pw@db/x', 'mysql://app:pw@localhost/app?unix_socket=/run/a.sock', true];
    }

    #[DataProvider('provideAccounts')]
    public function testL1DedicatedComparesTheAccountNotTheText(string $drill, string $live, bool $dedicated): void
    {
        self::assertSame($dedicated, DedicatedAccountUrl::isDedicated($drill, $live));
        self::assertSame($dedicated, DrillAccount::isRestricted($drill, $live));

        $liveImporter = new DumpImporter($live);
        if (!$dedicated) {
            self::assertSame($liveImporter, DrillAccount::importer($drill, $live, $liveImporter, 'mysql', false, 60));
        }
    }

    public function testL1DescribeNeverShowsThePassword(): void
    {
        self::assertSame('app@db:3306', DedicatedAccountUrl::describe(self::LIVE));
        self::assertSame('bk@localhost (socket /run/mysqld.sock)', DedicatedAccountUrl::describe('mysql://bk:s3cret@localhost/app?unix_socket=/run/mysqld.sock'));
        self::assertSame('(no user)@db:3307', DedicatedAccountUrl::describe('mysql://db:3307/app'));
        self::assertSame('(not set)', DedicatedAccountUrl::describe('  '));
        self::assertSame('(not set)', DedicatedAccountUrl::describe(null));
        self::assertSame('(not a valid MySQL / MariaDB URL)', DedicatedAccountUrl::describe('nope'));
    }

    public function testL2BinlogCheckShowsTheEffectiveAccounts(): void
    {
        $checks = $this->createMock(BinlogPrerequisitesInterface::class);
        $checks->method('check')->willReturn([Check::ok('log_bin', 'on')]);

        // binlog_url unset (resolved to the live URL), restore_url dedicated.
        $tester = new CommandTester(new BinlogCheckCommand($checks, self::LIVE, 'mysql://restore:r3st0re@db/app', self::LIVE));
        self::assertSame(Command::SUCCESS, $tester->execute([]));
        $display = $tester->getDisplay();
        self::assertStringContainsString('account (captures)', $display);
        self::assertStringContainsString('app@db:3306 (the account of backup.database.url', $display);
        self::assertStringContainsString('account (chain restores)', $display);
        self::assertStringContainsString('restore@db:3306 (backup.database.restore_url)', $display);
        self::assertStringNotContainsString('r3st0re', $display);
        self::assertStringNotContainsString(':pw@', $display);

        // An empty resolved value is the live account too.
        $tester = new CommandTester(new BinlogCheckCommand($checks, '', null, self::LIVE));
        $tester->execute([]);
        self::assertStringContainsString('backup.database.binlog_url is empty, unset or the same account', $tester->getDisplay());
        self::assertStringContainsString('backup.database.restore_url is empty, unset or the same account', $tester->getDisplay());

        // Without the live URL (a host that builds the command itself): no account rows.
        $tester = new CommandTester(new BinlogCheckCommand($checks));
        $tester->execute([]);
        self::assertStringNotContainsString('account (captures)', $tester->getDisplay());
    }

    public function testL3StatisticsQueriesSetLockWaitTimeout(): void
    {
        $log    = $this->root . '/args';
        $client = EngineFixtures::client($this->root, 'fake-mysql', <<<SH
            for a in "\$@"; do echo "\$a" >> "{$log}"; done
            for a in "\$@"; do case "\$a" in --execute=*) sql="\${a#--execute=}";; esac; done
            case "\$sql" in
              *information_schema*) echo t;;
              "CHECKSUM TABLE"*) printf 'app.t\\t42\\n';;
              *) printf 't\\t3\\n';;
            esac
            SH);

        $stats = (new TableStatsCollector(self::LIVE, $client))->collect();
        self::assertSame(['t' => ['rows' => 3, 'checksum' => '42']], $stats);
        self::assertSame(3, substr_count((string) file_get_contents($log), "--init-command=SET SESSION lock_wait_timeout=5\n"));

        (new Filesystem())->remove($log);
        (new TableStatsCollector(self::LIVE, $client, false, 60, 9))->collect();
        self::assertStringContainsString("--init-command=SET SESSION lock_wait_timeout=9\n", (string) file_get_contents($log));

        // The drill's dedicated collector keeps the configured wait.
        $drill = DrillAccount::collector('mysql://drill:pw@db/x', self::LIVE, new TableStatsCollector(self::LIVE), 'mysql', false, 60, 7);
        self::assertSame(7, (new ReflectionProperty(TableStatsCollector::class, 'lockWaitTimeoutSeconds'))->getValue($drill));
    }

    public function testL3LockWaitTimeoutFailsWithAClearMessage(): void
    {
        $client = EngineFixtures::client($this->root, 'locked-mysql', <<<'SH'
            echo "ERROR 1205 (HY000) at line 1: Lock wait timeout exceeded; try restarting transaction" >&2
            exit 1
            SH);

        $this->expectException(DumpFailedException::class);
        $this->expectExceptionMessage('a table stayed locked for more than 5 seconds');
        (new TableStatsCollector(self::LIVE, $client))->collect();
    }

    public function testL3ConfigurationDefaultAndBounds(): void
    {
        $processor = new Processor();
        $config    = $processor->processConfiguration(new Configuration(), [[]]);
        self::assertSame(TableStatsCollector::DEFAULT_LOCK_WAIT_TIMEOUT, $config['backup']['drill']['stats_lock_wait_timeout']);
        self::assertSame(30, $processor->processConfiguration(new Configuration(), [['backup' => ['drill' => ['stats_lock_wait_timeout' => 30]]]])['backup']['drill']['stats_lock_wait_timeout']);

        $this->expectException(InvalidConfigurationException::class);
        $processor->processConfiguration(new Configuration(), [['backup' => ['drill' => ['stats_lock_wait_timeout' => 0]]]]);
    }

    /**
     * @return iterable<string, array{string, int, bool, string}>
     */
    public static function provideMaskingFailures(): iterable
    {
        $denied = "mysqldump: Error: 'SELECT command denied to user 'bk'@'h' for table 'column_masking_policy'' when trying to dump masking policies";

        yield 'masking line with a non-zero exit' => [$denied, 2, true, 'Database dump failed'];
        yield 'masking line plus another error' => [$denied . "\nmysqldump: Error: 'Lost connection to MySQL server during query' when trying to dump tablespaces", 0, true, 'Lost connection'];
        yield 'other error in the masking step' => ["mysqldump: Error: 'Lost connection to MySQL server during query' when trying to dump masking policies", 0, true, 'Lost connection'];
        yield 'other error in the masking details step (sic)' => ["mysqldump: Error: 'Out of memory' when trying to dump masking polciies", 0, true, 'Out of memory'];
        yield 'masking line without the trailer' => [$denied, 0, false, 'no "-- Dump completed" trailer'];
    }

    #[DataProvider('provideMaskingFailures')]
    public function testI1MaskingWarningOnlyForThePermissionErrorOnAWholeDump(string $stderr, int $exit, bool $trailer, string $message): void
    {
        $dump = $this->maskingDump($stderr, $exit, $trailer);

        $this->expectException(DumpFailedException::class);
        $this->expectExceptionMessage($message);
        (new BuiltinMysqlDumper('mysql://bk@db/app', $dump))->dump($this->root . '/dump.sql');
    }

    public function testI1PermissionErrorWithASchemaPrefixIsAWarning(): void
    {
        $dump   = $this->maskingDump("mysqldump: Error: 'SELECT command denied to user 'bk'@'%' for table 'performance_schema.column_masking_policy'' when trying to dump masking polciies", 0, true);
        $report = (new BuiltinMysqlDumper('mysql://bk@db/app', $dump))->dump($this->root . '/dump.sql');

        self::assertSame([BuiltinMysqlDumper::MASKING_WARNING], $report->warnings);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function providePcreFailures(): iterable
    {
        $lost = "mysqldump: Error: 'Lost connection to MySQL server during query' when trying to dump tablespaces";

        // The masking filter itself fails (null): before ZFF-I2 it became '' and the scan saw nothing.
        yield 'masking filter fails' => ["mysqldump: Error: 'SELECT command denied to user 'bk'@'h' for table 'column_masking_policy'' when trying to dump masking policies\n" . $lost, true];
        // The filter works but the error scan fails (false): it counted as "no error line".
        yield 'error scan fails' => [$lost, false];
    }

    #[DataProvider('providePcreFailures')]
    public function testI2PcreFailureInTheErrorScanFailsTheDump(string $stderr, bool $filterFails): void
    {
        // A real error with exit 0, scanned with PCRE limits low enough to make the scan fail.
        $dump = $this->maskingDump($stderr, 0, true);
        $jit  = (string) ini_get('pcre.jit');
        $max  = (string) ini_get('pcre.backtrack_limit');
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '1');

        try {
            self::assertSame($filterFails, @preg_replace(BuiltinMysqlDumper::MASKING_ERROR, '', $stderr) === null, 'precondition: the filter result');
            (new BuiltinMysqlDumper('mysql://bk@db/app', $dump))->dump($this->root . '/dump.sql');
            self::fail('a dump whose error output could not be scanned was accepted');
        } catch (DumpFailedException $e) {
            self::assertStringContainsString('Database dump failed', $e->getMessage());
        } finally {
            ini_set('pcre.jit', $jit);
            ini_set('pcre.backtrack_limit', $max);
        }
    }

    public function testI3FilesOnlyBackupRefusesExplicitTableStats(): void
    {
        $project = $this->root . '/project';
        (new Filesystem())->mkdir($project . '/config');
        $archiver = new BackupArchiver($project, $this->root . '/storage', ['config'], [], null, 60, statsCollector: new TableStatsCollector('mysql://app@db/app'));

        try {
            $archiver->create(new BackupOptions(includeDatabase: false, recordTableStats: true));
            self::fail('a files-only backup with table statistics was accepted');
        } catch (InvalidBackupOptionsException $e) {
            self::assertStringContainsString('recordTableStats needs the database', $e->getMessage());
        }

        $manager = new SiteBackupManager($archiver, new RestoreOrchestrator($project, $archiver, new MemoryRestoreProgressStorage(), []), new MemoryHistoryStorage());
        $tester  = new CommandTester(new CreateBackupCommand($manager));
        self::assertSame(Command::INVALID, $tester->execute(['--no-database' => true, '--record-table-stats' => true]));
        self::assertStringContainsString('recordTableStats needs the database', implode(' ', [$tester->getDisplay()]));
    }

    private function maskingDump(string $stderr, int $exit, bool $trailer): string
    {
        $errFile = $this->root . '/stderr.txt';
        (new Filesystem())->dumpFile($errFile, $stderr . "\n");
        $tail = $trailer ? '\\n-- Dump completed\\n' : '\\n';

        return EngineFixtures::script($this->root, 'masking-dump', <<<SH
            if [ "\$1" = "--version" ]; then echo "mysqldump  Ver 9.7.2 for Linux on x86_64 (MySQL Community Server - GPL)"; exit 0; fi
            for a in "\$@"; do case "\$a" in --result-file=*) out="\${a#--result-file=}";; esac; done
            cat "{$errFile}" >&2
            printf -- "CREATE TABLE t (id INT);{$tail}" > "\$out"
            exit {$exit}
            SH);
    }
}
