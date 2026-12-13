<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Drill;

use Nowo\SiteBackupBundle\Database\DedicatedAccountUrl;
use Nowo\SiteBackupBundle\Database\DumpImporter;
use Nowo\SiteBackupBundle\Database\TableStatsCollector;
use Nowo\SiteBackupBundle\Settings\SiteBackupConfigProviderInterface;

/**
 * Service factories of the restore drill's account (1.39+), resolved at runtime.
 *
 * `backup.drill.database_url` may be an env placeholder. Until 1.38 the container decided at compile time whether it
 * was set, and a placeholder always counted as set: with the variable unset the drill clients got an empty URL and
 * the drill was marked as running on a restricted account. Now the resolved value decides: set, and another account
 * than `backup.database.url` (user, host, port and socket, ZFF-L1) = the dedicated clients and the restricted flag;
 * empty, unset or the same account = the live clients, exactly as without the setting.
 */
final class DrillAccount
{
    /**
     * @param bool $skipBinlog 1.42.1: `backup.drill.skip_binlog` ({@see DumpImporter::__construct()}); the live
     *                         importer, used when the drill has no account of its own, carries it already
     */
    public static function importer(mixed $drillUrl, mixed $liveUrl, DumpImporter $live, string $clientBinary, bool $skipSslVerifyServerCert, int $timeoutSeconds, ?SiteBackupConfigProviderInterface $settings = null, bool $skipBinlog = false): DumpImporter
    {
        if (!DedicatedAccountUrl::isDedicated($drillUrl, $liveUrl)) {
            return $live;
        }

        return new DumpImporter(DedicatedAccountUrl::resolve($drillUrl, $liveUrl), $clientBinary, $skipSslVerifyServerCert, $timeoutSeconds, settings: $settings, drillSkipBinlog: $skipBinlog);
    }

    public static function collector(mixed $drillUrl, mixed $liveUrl, TableStatsCollector $live, string $clientBinary, bool $skipSslVerifyServerCert, int $timeoutSeconds, int $lockWaitTimeoutSeconds = TableStatsCollector::DEFAULT_LOCK_WAIT_TIMEOUT, ?SiteBackupConfigProviderInterface $settings = null): TableStatsCollector
    {
        if (!DedicatedAccountUrl::isDedicated($drillUrl, $liveUrl)) {
            return $live;
        }

        return new TableStatsCollector(DedicatedAccountUrl::resolve($drillUrl, $liveUrl), $clientBinary, $skipSslVerifyServerCert, $timeoutSeconds, $lockWaitTimeoutSeconds, $settings);
    }

    /**
     * Whether the drill runs on its own account (required to drill imported archives, EO-R1).
     */
    public static function isRestricted(mixed $drillUrl, mixed $liveUrl): bool
    {
        return DedicatedAccountUrl::isDedicated($drillUrl, $liveUrl);
    }
}
