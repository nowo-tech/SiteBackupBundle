<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Unit\Database;

use InvalidArgumentException;
use Nowo\SiteBackupBundle\Command\BinlogCheckCommand;
use Nowo\SiteBackupBundle\Database\AccountFallback;
use Nowo\SiteBackupBundle\Database\BuiltinMysqlDumper;
use Nowo\SiteBackupBundle\Database\DedicatedAccountUrl;
use Nowo\SiteBackupBundle\Database\DumpImporter;
use Nowo\SiteBackupBundle\Database\DumpReport;
use Nowo\SiteBackupBundle\Database\MysqlDumpCommandFactory;
use Nowo\SiteBackupBundle\Exception\BinlogUnavailableException;
use Nowo\SiteBackupBundle\Exception\DumpFailedException;
use Nowo\SiteBackupBundle\Incremental\BinlogCapture;
use Nowo\SiteBackupBundle\Incremental\BinlogCoordinates;
use Nowo\SiteBackupBundle\Incremental\BinlogPrerequisitesInterface;
use Nowo\SiteBackupBundle\Incremental\BinlogReplayer;
use Nowo\SiteBackupBundle\Incremental\Check;
use Nowo\SiteBackupBundle\Incremental\IncrementalArtifact;
use Nowo\SiteBackupBundle\Incremental\MysqlBinlogTool;
use Nowo\SiteBackupBundle\Incremental\MysqlClientBinlogServer;
use Nowo\SiteBackupBundle\Tests\Unit\Engine\EngineFixtures;
use Nowo\SiteBackupBundle\Tests\Unit\Incremental\ChainFixtures;
use Nowo\SiteBackupBundle\Tests\Unit\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Throwable;

use function file_put_contents;
use function implode;

/**
 * 1.39.1 (Beacon 2026-11-30): an unconfigured capture / restore account fails closed again (as in 1.38); the fallback
 * to backup.database.url is opt-in, logged once per process, and never shows the password.
 */
final class AccountFallbackTest extends TestCase
{
    private const LIVE = 'mysql://app:L1ve-Secret@db/app';

    private const RESTORE = 'mysql://restore:R3store-Secret@db/app';

    private string $root;

    protected function setUp(): void
    {
        AccountFallback::resetNotices();
        $this->root = EngineFixtures::tempDir('sbb-1391-');
    }

    protected function tearDown(): void
    {
        AccountFallback::resetNotices();
        (new Filesystem())->remove($this->root);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function provideUnset(): iterable
    {
        yield 'null' => [null];
        yield 'empty' => [''];
        yield 'blank' => [" \t\n"];
        yield 'false (bool env)' => [false];
    }

    #[DataProvider('provideUnset')]
    public function testUnsetAccountIsRefusedWithoutTheFlag(mixed $dedicated): void
    {
        $logger = new RecordingLogger();
        foreach ([AccountFallback::BINLOG, AccountFallback::RESTORE] as $account) {
            $url = AccountFallback::resolve($dedicated, self::LIVE, false, $account, $logger);
            self::assertNotSame(self::LIVE, $url);
            self::assertSame(
                $account . ' account not configured: set backup.database.' . $account . '_url or enable backup.database.' . $account . '_fallback_to_database_url',
                AccountFallback::refusal($url),
            );
            self::assertSame('(not configured)', DedicatedAccountUrl::describe($url));
            self::assertFalse(DedicatedAccountUrl::isDedicated($url, self::LIVE));
        }
        self::assertSame([], $logger->records);
    }

    #[DataProvider('provideUnset')]
    public function testUnsetAccountFallsBackWithTheFlagAndLogsOnce(mixed $dedicated): void
    {
        $logger = new RecordingLogger();
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame(self::LIVE, AccountFallback::resolve($dedicated, self::LIVE, true, AccountFallback::RESTORE, $logger));
            self::assertSame(self::LIVE, AccountFallback::resolve($dedicated, self::LIVE, 'true', AccountFallback::BINLOG, $logger));
        }

        self::assertSame([
            'notice SiteBackup: backup.database.restore_url is empty or unset and backup.database.restore_fallback_to_database_url is on: chain restores use the account of backup.database.url (app@db:3306).',
            'notice SiteBackup: backup.database.binlog_url is empty or unset and backup.database.binlog_fallback_to_database_url is on: binlog captures use the account of backup.database.url (app@db:3306).',
        ], $logger->lines());
        self::assertStringNotContainsString('L1ve-Secret', implode("\n", $logger->lines()));
    }

    public function testDedicatedAccountWinsWhateverTheFlag(): void
    {
        $logger = new RecordingLogger();
        self::assertSame(self::RESTORE, AccountFallback::resolve(' ' . self::RESTORE . ' ', self::LIVE, false, AccountFallback::RESTORE, $logger));
        self::assertSame(self::RESTORE, AccountFallback::resolve(self::RESTORE, self::LIVE, true, AccountFallback::RESTORE, $logger));
        self::assertNull(AccountFallback::refusal(self::RESTORE));
        self::assertNull(AccountFallback::refusal(null));
        self::assertSame([], $logger->records);
        // Without a logger the fallback still works (no notice to log).
        self::assertSame(self::LIVE, AccountFallback::resolve(null, self::LIVE, true, AccountFallback::RESTORE));
    }

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function provideFlags(): iterable
    {
        yield 'true' => [true, true];
        yield 'false' => [false, false];
        yield '"1"' => ['1', true];
        yield '"on"' => ['on', true];
        yield '"yes"' => ['yes', true];
        yield 'int 1' => [1, true];
        yield 'int 0' => [0, false];
        yield '"0"' => ['0', false];
        yield '"false"' => ['false', false];
        yield 'empty' => ['', false];
        yield 'garbage' => ['maybe', false];
        yield 'null' => [null, false];
        yield 'array' => [[true], false];
    }

    #[DataProvider('provideFlags')]
    public function testFlagValues(mixed $flag, bool $enabled): void
    {
        self::assertSame($enabled, AccountFallback::enabled($flag));
    }

    public function testUnknownAccountIsALogicError(): void
    {
        $this->expectException(InvalidArgumentException::class);
        AccountFallback::resolve(null, self::LIVE, true, 'drill'); // @phpstan-ignore argument.type (the runtime guard is under test)
    }

    public function testTheParserRefusesTheMarker(): void
    {
        $marker = AccountFallback::resolve(null, self::LIVE, false, AccountFallback::RESTORE);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('restore account not configured: set backup.database.restore_url or enable backup.database.restore_fallback_to_database_url');
        MysqlDumpCommandFactory::connection($marker);
    }

    /**
     * Every consumer refuses before it builds a Process: the recording binary never runs.
     */
    public function testConsumersRefuseBeforeAnyProcess(): void
    {
        $ran     = $this->root . '/ran';
        $binary  = EngineFixtures::script($this->root, 'recording-binary', 'echo "$*" >> ' . $ran . "\nexit 1");
        $binlog  = AccountFallback::resolve('', self::LIVE, false, AccountFallback::BINLOG);
        $restore = AccountFallback::resolve('', self::LIVE, false, AccountFallback::RESTORE);
        $dump    = $this->root . '/dump.sql';
        file_put_contents($dump, "CREATE TABLE t (id INT);\n");

        $server  = new MysqlClientBinlogServer($binlog, $binary, 5, $this->root);
        $capture = new BinlogCapture($server, $binlog, new MysqlBinlogTool($binary), $this->root);
        $replay  = new BinlogReplayer($restore, new MysqlBinlogTool($binary), $binary, 5, $this->root);
        $import  = new DumpImporter($restore, $binary);
        $dumper  = new BuiltinMysqlDumper(self::LIVE, $binary, binlogDatabaseUrl: $binlog);

        $calls = [
            'binlog server'         => [static fn (): string => $server->version(), BinlogUnavailableException::class, 'binlog'],
            'binlog capture'        => [static fn (): IncrementalArtifact => $capture->capture(new BinlogCoordinates('binlog.000001', 4, ChainFixtures::UUID), 'app'), BinlogUnavailableException::class, 'binlog'],
            'coordinates dump'      => [static fn (): DumpReport => $dumper->dump($dump . '.out', recordBinlogCoordinates: true), DumpFailedException::class, 'binlog'],
            'replay apply'          => [static fn () => $replay->apply($dump), BinlogUnavailableException::class, 'restore'],
            'replay pre-flight'     => [static fn (): ?array => $replay->schemaObjects(), BinlogUnavailableException::class, 'restore'],
            'replay stored progs'   => [static fn (): ?string => $replay->storedProgramsRefusal(), BinlogUnavailableException::class, 'restore'],
            'chain import'          => [static fn () => $import->import($dump), DumpFailedException::class, 'restore'],
            'chain create schema'   => [static fn () => $import->createSchema('app'), DumpFailedException::class, 'restore'],
            'chain target database' => [static fn (): string => $import->databaseName(), DumpFailedException::class, 'restore'],
        ];
        foreach ($calls as $name => [$call, $class, $account]) {
            $caught = null;
            try {
                $call();
            } catch (Throwable $e) {
                $caught = $e;
            }
            self::assertInstanceOf($class, $caught, $name . ' must refuse');
            $message = $caught->getMessage();
            self::assertStringContainsString($account . ' account not configured: set backup.database.' . $account . '_url or enable backup.database.' . $account . '_fallback_to_database_url', $message, $name);
            self::assertStringNotContainsString('L1ve-Secret', $message, $name);
        }
        self::assertFileDoesNotExist($ran, 'no process was started');

        self::assertSame(AccountFallback::refusal($restore), $replay->accountRefusal());
        self::assertSame(AccountFallback::refusal($restore), $import->accountRefusal());
        self::assertNull((new DumpImporter(self::LIVE))->accountRefusal());
    }

    public function testBinlogCheckShowsRefusedAndFallbackRows(): void
    {
        $checks = $this->createMock(BinlogPrerequisitesInterface::class);
        $checks->method('check')->willReturn([Check::ok('log_bin', 'on')]);
        $binlog  = AccountFallback::resolve(null, self::LIVE, false, AccountFallback::BINLOG);
        $restore = AccountFallback::resolve(null, self::LIVE, false, AccountFallback::RESTORE);

        // Both refused (flags off).
        $tester = new CommandTester(new BinlogCheckCommand($checks, $binlog, $restore, self::LIVE));
        self::assertSame(Command::SUCCESS, $tester->execute([]));
        $display = $tester->getDisplay();
        self::assertStringContainsString('refused: not configured (set backup.database.binlog_url or enable', $display);
        self::assertStringContainsString('refused: not configured (set backup.database.restore_url or enable', $display);
        self::assertStringContainsString('WARN', $display);
        self::assertStringNotContainsString('L1ve-Secret', $display);

        // Fallback (flag on) and dedicated.
        $fallback = AccountFallback::resolve(null, self::LIVE, true, AccountFallback::BINLOG);
        $tester   = new CommandTester(new BinlogCheckCommand($checks, $fallback, self::RESTORE, self::LIVE));
        $tester->execute([]);
        $display = $tester->getDisplay();
        self::assertStringContainsString('fallback: app account (app@db:3306)', $display);
        self::assertStringContainsString('restore@db:3306 (backup.database.restore_url)', $display);
        self::assertStringNotContainsString('L1ve-Secret', $display);
        self::assertStringNotContainsString('R3store-Secret', $display);
    }
}
