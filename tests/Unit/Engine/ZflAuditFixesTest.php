<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Unit\Engine;

use Nowo\SiteBackupBundle\Backup\BackupArchiver;
use Nowo\SiteBackupBundle\Database\DedicatedAccountUrl;
use Nowo\SiteBackupBundle\Lock\BackupOperationLock;
use Nowo\SiteBackupBundle\Restore\RestoreOrchestrator;
use Nowo\SiteBackupBundle\Settings\ConfiguredSiteBackupConfigProvider;
use Nowo\SiteBackupBundle\Settings\InstanceSettingsSiteBackupConfigProvider;
use Nowo\SiteBackupBundle\Settings\SiteBackupConfig;
use Nowo\SiteBackupBundle\Tests\Support\Lock\TtlRecordingStore;
use Nowo\SiteBackupBundle\Tests\Support\Settings\InMemoryInstanceSettings;
use Nowo\SiteBackupBundle\Tests\Support\Settings\MutableConfigProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;

/**
 * Pre-tag audit ZFL of 1.40.0: the lock TTL and the stale-restore window cover the runtime process_timeout (M1), and
 * the describe / loopback residuals (I1, I2). The store bounds (M1 ceiling, L1, L2) are in SiteBackupConfigTest.
 */
final class ZflAuditFixesTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = EngineFixtures::tempDir('sbb-zfl-');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    public function testM1LockTtlCoversAStoredTimeoutAboveTheConfiguredOne(): void
    {
        // Configured 600 s (TTL 2700 s), ceiling 7200 s; the store sets 3600 s.
        $store         = new InMemoryInstanceSettings();
        $store->values = ['site_backup.process_timeout' => 3600];
        $settings      = new InstanceSettingsSiteBackupConfigProvider($store, new ConfiguredSiteBackupConfigProvider(600, maxProcessTimeout: 7200));
        self::assertSame(3600, $settings->current()->processTimeout());

        $recorder = new TtlRecordingStore();
        $lock     = new BackupOperationLock($this->root, new LockFactory($recorder), ttlSeconds: 2700.0, settings: $settings);
        self::assertGreaterThanOrEqual(4 * 3600 + 300, $lock->ttlSeconds());

        $handle = $lock->acquire();
        $handle->refresh();
        $handle->release();
        self::assertNotSame([], $recorder->ttls);
        foreach ($recorder->ttls as $ttl) {
            self::assertGreaterThanOrEqual(4 * 3600 + 300, $ttl, 'the key outlives every subprocess');
        }

        // Without a ceiling the stored value is capped at the configured one, and the TTL is the 1.39 one.
        $capped = new InstanceSettingsSiteBackupConfigProvider($store, new ConfiguredSiteBackupConfigProvider(600));
        self::assertSame(600, $capped->current()->processTimeout());
        self::assertSame(2700.0, (new BackupOperationLock($this->root, ttlSeconds: 2700.0, settings: $capped))->ttlSeconds());

        // A host provider that is not bounded by with(): the TTL still follows it, and is never below the configured.
        $host         = new MutableConfigProvider();
        $host->config = new SiteBackupConfig(86400);
        self::assertSame(4.0 * 86400 + 300, (new BackupOperationLock($this->root, ttlSeconds: 2700.0, settings: $host))->ttlSeconds());
        $host->config = new SiteBackupConfig(30);
        self::assertSame(2700.0, (new BackupOperationLock($this->root, ttlSeconds: 2700.0, settings: $host))->ttlSeconds());
        self::assertSame(2700.0, (new BackupOperationLock($this->root, ttlSeconds: 2700.0))->ttlSeconds());
    }

    public function testM1StaleWindowCoversTheRuntimeTimeout(): void
    {
        $project    = $this->root . '/project';
        $archiver   = new BackupArchiver($project, $this->root . '/storage', [], [], null, 60);
        $host       = new MutableConfigProvider();
        $staleAfter = new ReflectionMethod(RestoreOrchestrator::class, 'staleAfter');

        $host->config = new SiteBackupConfig(3600);
        self::assertSame(7200, $staleAfter->invoke(new RestoreOrchestrator($project, $archiver, new MemoryRestoreProgressStorage(), [], staleAfterSeconds: 1200, settings: $host)));
        $host->config = new SiteBackupConfig(60);
        self::assertSame(1200, $staleAfter->invoke(new RestoreOrchestrator($project, $archiver, new MemoryRestoreProgressStorage(), [], staleAfterSeconds: 1200, settings: $host)), 'never below the configured window');
        self::assertSame(0, $staleAfter->invoke(new RestoreOrchestrator($project, $archiver, new MemoryRestoreProgressStorage(), [], staleAfterSeconds: 0, settings: $host)), '0 = never stale');
        self::assertNull($staleAfter->invoke(new RestoreOrchestrator($project, $archiver, new MemoryRestoreProgressStorage(), [], settings: $host)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideMalformedUrls(): iterable
    {
        // Digits after "app:" become the "port" when the user info holds an unencoded "/" (fixture digits only).
        $userInfo = 'app:12345';
        yield 'at sign in the path' => ['mysql://' . $userInfo . '/x@db/app'];
        yield 'at sign in the query' => ['mysql://' . $userInfo . '/x?@db/app'];
        yield 'at sign in the fragment' => ['mysql://' . $userInfo . '/x#@db/app'];
        yield 'query text, then an at sign' => ['mysql://' . $userInfo . '/x?y@db/app'];
    }

    #[DataProvider('provideMalformedUrls')]
    public function testI1DescribeNeverShowsTheDigitsAsAPort(string $url): void
    {
        self::assertSame('(not a valid MySQL / MariaDB URL)', DedicatedAccountUrl::describe($url));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideShorthandHosts(): iterable
    {
        yield '127.1' => ['127.1', false];
        yield '2130706433' => ['2130706433', false];
        yield '127.0.1' => ['127.0.1', false];
        yield 'hex 0x7f.1' => ['0x7f.1', false];
        yield 'octal 0177.0.0.1' => ['0177.0.0.1', false];
        yield 'zero' => ['0', false];
        yield '10.1 (not loopback)' => ['10.1', true];
        yield '167772161 (10.0.0.1)' => ['167772161', true];
        yield 'out of range' => ['4294967296', true];
        yield 'bad octal digit' => ['019.0.0.1', true];
        yield 'byte above 255' => ['300.1', true];
        yield 'host name' => ['db', true];
    }

    #[DataProvider('provideShorthandHosts')]
    public function testI2InetAtonShorthandsOfTheLoopbackAreLocal(string $host, bool $dedicated): void
    {
        self::assertSame($dedicated, DedicatedAccountUrl::isDedicated('mysql://app:pw@' . $host . '/x', 'mysql://app:pw@localhost/app'));
    }
}
