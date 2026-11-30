<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Database;

use InvalidArgumentException;
use Psr\Log\LoggerInterface;

use function filter_var;
use function is_bool;
use function is_int;
use function is_string;
use function sprintf;
use function str_starts_with;
use function strlen;
use function substr;

use const FILTER_NULL_ON_FAILURE;
use const FILTER_VALIDATE_BOOL;

/**
 * Runtime choice of the capture (`backup.database.binlog_url`) and chain restore (`backup.database.restore_url`)
 * accounts when the setting is an env placeholder or blank (1.39.1, fail closed).
 *
 * 1.39.0 turned an env variable that resolves empty, blank or unset into the account of `backup.database.url`. Hosts
 * that ship `BACKUP_RESTORE_DATABASE_URL=` empty in `.env.dist` (and deliberately never created the restricted
 * account) then restored with the live app account's privileges, where 1.38 refused. 1.39.1 refuses again, unless the
 * host opts in with `backup.database.binlog_fallback_to_database_url` / `restore_fallback_to_database_url`.
 *
 * A refusal is a marker URL: every consumer parses its URL (MysqlDumpCommandFactory / MysqlOptionFile) before it
 * writes an option file or builds a Process, and the parser turns the marker into the "not configured" error. Building
 * the services never fails, so a host without chain restores keeps its plain backups.
 *
 * The fallback notice is logged once per process and account, and names the account without its password.
 */
final class AccountFallback
{
    public const BINLOG = 'binlog';

    public const RESTORE = 'restore';

    private const MARKER = 'nowo-site-backup-account-not-configured:';

    /**
     * Accounts whose fallback notice this process already logged. Process-wide on purpose ("once per process", also in
     * a FrankenPHP worker): at most two keys, no request or user data.
     *
     * @var array<string, true>
     */
    private static array $noticed = []; // @phpstan-ignore-line (once-per-process notice flag, see above)

    /**
     * The dedicated URL when one is set; else the default URL when the fallback is enabled; else the refusal marker.
     *
     * @param self::BINLOG|self::RESTORE $account
     */
    public static function resolve(mixed $dedicated, mixed $default, mixed $fallback, string $account, ?LoggerInterface $logger = null): string
    {
        self::assertAccount($account);
        $url = DedicatedAccountUrl::resolve($dedicated, null);
        if ($url !== '') {
            return $url;
        }
        if (!self::enabled($fallback)) {
            return self::MARKER . $account;
        }
        $default = DedicatedAccountUrl::resolve($default, null);
        if ($logger instanceof LoggerInterface && !isset(self::$noticed[$account])) {
            // @phpstan-ignore-next-line (once-per-process notice flag, see the property)
            self::$noticed[$account] = true; // @igor-ignore - Once-per-process notice flag by design (bounded: two keys), not request data.
            $logger->notice(sprintf(
                'SiteBackup: backup.database.%1$s_url is empty or unset and backup.database.%1$s_fallback_to_database_url is on: %2$s use the account of backup.database.url (%3$s).',
                $account,
                $account === self::RESTORE ? 'chain restores' : 'binlog captures',
                DedicatedAccountUrl::describe($default),
            ));
        }

        return $default;
    }

    /**
     * The "not configured" error when $url is a refusal marker, else null.
     */
    public static function refusal(mixed $url): ?string
    {
        if (!is_string($url) || !str_starts_with($url, self::MARKER)) {
            return null;
        }

        return sprintf('%1$s account not configured: set backup.database.%1$s_url or enable backup.database.%1$s_fallback_to_database_url', substr($url, strlen(self::MARKER)));
    }

    /**
     * Whether a fallback flag (bool, or the string / int of a resolved env variable) is on.
     */
    public static function enabled(mixed $fallback): bool
    {
        if (is_bool($fallback)) {
            return $fallback;
        }
        if (!is_string($fallback) && !is_int($fallback)) {
            return false;
        }

        return filter_var($fallback, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) === true;
    }

    /**
     * Forgets the notices logged so far (tests only: a real process logs each notice once).
     *
     * @internal
     */
    public static function resetNotices(): void
    {
        // @phpstan-ignore-next-line (test-only reset of the once-per-process notice flag)
        self::$noticed = []; // @igor-ignore - Test-only reset of the once-per-process notice flag.
    }

    private static function assertAccount(string $account): void
    {
        if ($account !== self::BINLOG && $account !== self::RESTORE) {
            throw new InvalidArgumentException('The account is "binlog" or "restore".');
        }
    }
}
