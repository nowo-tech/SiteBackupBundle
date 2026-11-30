<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Unit\Settings;

use Nowo\SiteBackupBundle\Retention\RetentionPolicy;
use Nowo\SiteBackupBundle\Settings\SiteBackupConfig;
use Nowo\SiteBackupBundle\Settings\SiteBackupSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * REQ-RUNTIME-004 rule 9 (1.40): the bundle validates and clamps every value a provider gives; the retention fails
 * closed.
 */
final class SiteBackupConfigTest extends TestCase
{
    public function testDefaultsAreThe139Defaults(): void
    {
        $config = new SiteBackupConfig();

        self::assertSame(600, $config->processTimeout());
        self::assertNull($config->retentionPolicy());
        self::assertNull($config->retentionKeepLast());
        self::assertNull($config->retentionMaxAgeDays());
        self::assertFalse($config->retentionInvalid());
        self::assertFalse($config->recordTableStats());
        self::assertSame(5, $config->statsLockWaitTimeout());
        self::assertSame([], $config->invalidSettings());
    }

    public function testValuesAndResolvedEnvStrings(): void
    {
        $config = new SiteBackupConfig(' 900 ', '3', 7, 'true', '9');

        self::assertSame(900, $config->processTimeout());
        self::assertSame(3, $config->retentionKeepLast());
        self::assertSame(7, $config->retentionMaxAgeDays());
        self::assertEquals(new RetentionPolicy(keepLast: 3, maxAgeDays: 7), $config->retentionPolicy());
        self::assertTrue($config->recordTableStats());
        self::assertSame(9, $config->statsLockWaitTimeout());
        self::assertSame([], $config->invalidSettings());

        self::assertTrue((new SiteBackupConfig(recordTableStats: 1))->recordTableStats());
        self::assertFalse((new SiteBackupConfig(recordTableStats: 'off'))->recordTableStats());
        self::assertFalse((new SiteBackupConfig(recordTableStats: ' '))->recordTableStats());
        self::assertSame(600, (new SiteBackupConfig(processTimeout: ''))->processTimeout());
    }

    /**
     * @return iterable<string, array{mixed, int, bool}>
     */
    public static function provideTimeouts(): iterable
    {
        yield 'below the minimum' => [5, 30, true];
        yield 'zero (a compile-time cast of a placeholder)' => [0, 30, true];
        yield 'negative' => [-1, 30, true];
        yield 'above the maximum' => [10_000_000, SiteBackupConfig::MAX_PROCESS_TIMEOUT, true];
        yield 'not a number' => ['ten minutes', 600, true];
        yield 'float' => [1.5, 600, true];
        yield 'array' => [[600], 600, true];
        yield 'bool' => [true, 600, true];
        yield 'too many digits' => ['9999999999999999999', 600, true];
        yield 'in range' => [3600, 3600, false];
    }

    #[DataProvider('provideTimeouts')]
    public function testProcessTimeoutIsClampedOrDefaulted(mixed $value, int $expected, bool $reported): void
    {
        $config = new SiteBackupConfig(processTimeout: $value);

        self::assertSame($expected, $config->processTimeout());
        self::assertSame($reported ? [SiteBackupSettings::PROCESS_TIMEOUT] : [], $config->invalidSettings());
    }

    public function testStatsLockWaitIsClamped(): void
    {
        self::assertSame(1, (new SiteBackupConfig(statsLockWaitTimeout: 0))->statsLockWaitTimeout());
        self::assertSame(SiteBackupConfig::MAX_STATS_LOCK_WAIT_TIMEOUT, (new SiteBackupConfig(statsLockWaitTimeout: SiteBackupConfig::MAX_STATS_LOCK_WAIT_TIMEOUT + 1))->statsLockWaitTimeout());
        self::assertSame(5, (new SiteBackupConfig(statsLockWaitTimeout: new stdClass()))->statsLockWaitTimeout());
        self::assertSame(600, (new SiteBackupConfig(recordTableStats: 'maybe'))->processTimeout());
        self::assertSame([SiteBackupSettings::DRILL_RECORD_TABLE_STATS], (new SiteBackupConfig(recordTableStats: 'maybe'))->invalidSettings());
        self::assertSame([SiteBackupSettings::DRILL_RECORD_TABLE_STATS], (new SiteBackupConfig(recordTableStats: 2.0))->invalidSettings());
    }

    /**
     * @return iterable<string, array{mixed, mixed}>
     */
    public static function provideInvalidRetention(): iterable
    {
        yield 'negative keep_last' => [-1, null];
        yield 'negative max_age_days' => [null, -3];
        yield 'keep_last not a number' => ['all', 30];
        yield 'max_age_days a float' => [5, 1.5];
        yield 'keep_last bool' => [true, null];
    }

    #[DataProvider('provideInvalidRetention')]
    public function testInvalidRetentionFailsClosed(mixed $keepLast, mixed $maxAge): void
    {
        $config = new SiteBackupConfig(retentionKeepLast: $keepLast, retentionMaxAgeDays: $maxAge);

        // A retention deletes backups: one unusable rule turns the whole retention off.
        self::assertTrue($config->retentionInvalid());
        self::assertNull($config->retentionPolicy());
        self::assertNull($config->retentionKeepLast());
        self::assertNull($config->retentionMaxAgeDays());
        self::assertNotSame([], $config->invalidSettings());
    }

    public function testLargeRetentionIsClampedAndKeepsMore(): void
    {
        $config = new SiteBackupConfig(retentionKeepLast: 5_000_000, retentionMaxAgeDays: 0);

        self::assertSame(SiteBackupConfig::MAX_RETENTION, $config->retentionKeepLast());
        self::assertSame(0, $config->retentionMaxAgeDays());
        self::assertFalse($config->retentionInvalid());
    }

    public function testWithLayersValidValuesAndKeepsTheBaseOnInvalidOnes(): void
    {
        $base = new SiteBackupConfig(900, 10, null, true, 7);

        $same = $base->with();
        self::assertSame(900, $same->processTimeout());
        self::assertSame(10, $same->retentionKeepLast());
        self::assertTrue($same->recordTableStats());
        self::assertSame(7, $same->statsLockWaitTimeout());

        $over = $base->with(600, 20, 30, 'false', 3);
        self::assertSame(600, $over->processTimeout());
        self::assertSame(20, $over->retentionKeepLast());
        self::assertSame(30, $over->retentionMaxAgeDays());
        self::assertFalse($over->recordTableStats());
        self::assertSame(3, $over->statsLockWaitTimeout());
        self::assertSame([], $over->invalidSettings());

        // An invalid timeout / flag keeps the value underneath (reported).
        $bad = $base->with('soon', null, null, 'perhaps', 'x');
        self::assertSame(900, $bad->processTimeout());
        self::assertTrue($bad->recordTableStats());
        self::assertSame(7, $bad->statsLockWaitTimeout());
        self::assertSame([SiteBackupSettings::PROCESS_TIMEOUT, SiteBackupSettings::DRILL_RECORD_TABLE_STATS, SiteBackupSettings::DRILL_STATS_LOCK_WAIT_TIMEOUT], $bad->invalidSettings());

        // A clamped overlay is clamped, not ignored.
        self::assertSame(30, $base->with(processTimeout: 1)->processTimeout());

        // A blank retention overlay keeps the base rule; an invalid one turns the retention off (fail closed).
        self::assertSame(10, $base->with(retentionKeepLast: '  ')->retentionKeepLast());
        $off = $base->with(retentionKeepLast: -5);
        self::assertTrue($off->retentionInvalid());
        self::assertNull($off->retentionPolicy());
        self::assertTrue($off->with(processTimeout: 60)->retentionInvalid(), 'stays off when layered again');
    }

    public function testZflStoreValuesCannotWeakenTheConfiguration(): void
    {
        $base = new SiteBackupConfig(900, 10, 14, true, 7);

        // ZFL-M1: the timeout is capped at the ceiling (default: the configured value).
        self::assertSame(900, $base->processTimeoutCeiling());
        $capped = $base->with(processTimeout: 86400);
        self::assertSame(900, $capped->processTimeout());
        self::assertSame([SiteBackupSettings::PROCESS_TIMEOUT], $capped->invalidSettings());
        self::assertSame(3900.0, $capped->operationLockTtl());

        $raised = new SiteBackupConfig(900, processTimeoutCeiling: 7200);
        self::assertSame(7200, $raised->processTimeoutCeiling());
        self::assertSame(3600, $raised->with(processTimeout: 3600)->processTimeout());
        self::assertSame(7200, $raised->with(processTimeout: 86400)->processTimeout());
        self::assertSame(4 * 7200 + 300.0, $raised->with(processTimeout: 3600)->operationLockTtl(), 'the TTL covers the ceiling');
        self::assertSame(900, (new SiteBackupConfig(900, processTimeoutCeiling: 60))->processTimeoutCeiling(), 'a ceiling below the configured value is the configured value');
        self::assertSame(SiteBackupConfig::MAX_PROCESS_TIMEOUT, (new SiteBackupConfig(900, processTimeoutCeiling: '9999999'))->processTimeoutCeiling());

        // ZFL-L1: a stored retention keeps at least the configured rule, and at least 1.
        $kept = $base->with(retentionKeepLast: 0, retentionMaxAgeDays: 3);
        self::assertSame(10, $kept->retentionKeepLast());
        self::assertSame(14, $kept->retentionMaxAgeDays());
        self::assertFalse($kept->retentionInvalid());
        self::assertSame([SiteBackupSettings::RETENTION_KEEP_LAST . ':raised', SiteBackupSettings::RETENTION_MAX_AGE_DAYS . ':raised'], $kept->invalidSettings());
        self::assertSame(25, $base->with(retentionMaxAgeDays: 25)->retentionMaxAgeDays());
        self::assertSame(25, $base->with(retentionKeepLast: 25)->retentionKeepLast(), 'keeping more is allowed');

        // ZFL-L2: a stored statistics lock wait can only be shorter.
        $wait = $base->with(statsLockWaitTimeout: 31_536_000);
        self::assertSame(7, $wait->statsLockWaitTimeout());
        self::assertSame([SiteBackupSettings::DRILL_STATS_LOCK_WAIT_TIMEOUT], $wait->invalidSettings());
        self::assertSame(2, $base->with(statsLockWaitTimeout: 2)->statsLockWaitTimeout());
    }

    public function testZflvL1NoConfiguredRuleIgnoresAStoredOneUnlessOptedIn(): void
    {
        // Default: no rule configured, nothing is deleted; a stored rule is ignored (reported) and stays off.
        $ignored = (new SiteBackupConfig())->with(retentionKeepLast: 1, retentionMaxAgeDays: '3');
        self::assertNull($ignored->retentionPolicy());
        self::assertFalse($ignored->retentionInvalid());
        self::assertSame([SiteBackupSettings::RETENTION_KEEP_LAST . ':ignored', SiteBackupSettings::RETENTION_MAX_AGE_DAYS . ':ignored'], $ignored->invalidSettings());
        self::assertSame([], (new SiteBackupConfig())->with(processTimeout: 60, retentionKeepLast: ' ')->invalidSettings());

        // Env-only opt-in: a store may enable a rule, minimum 1.
        $optIn = new SiteBackupConfig(allowStoreRetention: true);
        self::assertSame(1, $optIn->with(retentionKeepLast: 0)->retentionKeepLast());
        self::assertSame(7, $optIn->with(retentionMaxAgeDays: 7)->retentionMaxAgeDays());
        self::assertSame(3, $optIn->with(retentionKeepLast: 3)->with(processTimeout: 60)->retentionKeepLast(), 'the opt-in is carried');
        self::assertSame(3, (new SiteBackupConfig(allowStoreRetention: 'true'))->with(retentionKeepLast: 3)->retentionKeepLast());
        self::assertNull((new SiteBackupConfig(allowStoreRetention: 'nope'))->with(retentionKeepLast: 3)->retentionKeepLast(), 'an unreadable opt-in is off');

        // An invalid stored rule still fails closed with the opt-in.
        self::assertTrue($optIn->with(retentionKeepLast: -1)->retentionInvalid());
    }

    public function testZflvI3BoundedByCapsEveryProviderValue(): void
    {
        $limits = new SiteBackupConfig(600, processTimeoutCeiling: 3600);
        $host   = new SiteBackupConfig(86400, 4, null, true, 9);

        $bounded = $host->boundedBy($limits);
        self::assertSame(3600, $bounded->processTimeout());
        self::assertSame(3600, $bounded->processTimeoutCeiling());
        self::assertSame(4, $bounded->retentionKeepLast());
        self::assertTrue($bounded->recordTableStats());
        self::assertSame(9, $bounded->statsLockWaitTimeout());
        self::assertSame([SiteBackupSettings::PROCESS_TIMEOUT], $bounded->invalidSettings());

        $within = new SiteBackupConfig(1200, processTimeoutCeiling: 3600);
        self::assertSame($within, $within->boundedBy($limits), 'nothing to cap: the same object');
        self::assertSame(1200, (new SiteBackupConfig(1200))->boundedBy($limits)->processTimeout());
    }

    public function testStaleAfterAndLockTtlFactories(): void
    {
        self::assertSame(14400, SiteBackupConfig::staleAfterSeconds(null, 600, 7200));
        self::assertSame(29100.0, SiteBackupConfig::lockTtl(600, '7200'));
        self::assertSame(1200, SiteBackupConfig::staleAfterSeconds(null, 600));
        self::assertSame(1800, SiteBackupConfig::staleAfterSeconds(null, '900'));
        self::assertSame(0, SiteBackupConfig::staleAfterSeconds(0, 600));
        self::assertSame(1200, SiteBackupConfig::staleAfterSeconds('45', 600), 'ZFL-v-I2: an explicit smaller window is raised');
        self::assertSame(5000, SiteBackupConfig::staleAfterSeconds(5000, 600));
        self::assertSame(1200, SiteBackupConfig::staleAfterSeconds('-1', 600));
        self::assertSame(60, SiteBackupConfig::staleAfterSeconds(null, 0), 'a 0 timeout is clamped to 30 s');

        self::assertSame(2700.0, SiteBackupConfig::lockTtl(600));
        self::assertSame(3900.0, SiteBackupConfig::lockTtl('900'));
    }

    public function testJsonViewHasValuesAndRejectedKeysOnly(): void
    {
        $json = json_encode(new SiteBackupConfig(900, 'all', null, true, 5), JSON_THROW_ON_ERROR);

        self::assertSame('{"process_timeout":900,"retention_keep_last":null,"retention_max_age_days":null,"drill_record_table_stats":true,"drill_stats_lock_wait_timeout":5,"invalid":["retention_keep_last"]}', $json);
    }
}
