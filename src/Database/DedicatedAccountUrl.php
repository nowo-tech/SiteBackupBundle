<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Database;

use InvalidArgumentException;

use function array_pop;
use function base_convert;
use function count;
use function explode;
use function filter_var;
use function in_array;
use function inet_pton;
use function is_array;
use function is_string;
use function ltrim;
use function parse_url;
use function preg_match;
use function rtrim;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function str_repeat;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;
use function trim;

use const FILTER_FLAG_IPV6;
use const FILTER_VALIDATE_IP;

/**
 * Runtime choice between a dedicated account URL and the default one (1.39+).
 *
 * `backup.database.binlog_url`, `backup.database.restore_url` and `backup.drill.database_url` may be env placeholders
 * (`%env(default::BACKUP_DRILL_DATABASE_URL)%`): such a placeholder is a non-empty string when the container is
 * compiled, so "is a dedicated account configured?" can only be answered once the value is resolved. The container
 * passes the raw values to these factories; empty, blank or unset means "use the default URL".
 *
 * "Dedicated" compares the account, not the URL text (ZFF-L1): the same user on the same endpoint is the same account,
 * whatever the database, query parameters, percent-encoding or default port. Loopback aliases (`localhost`,
 * `127.0.0.0/8`, `::1`) and a Unix socket are one local endpoint: a pair of them counts as the same server. Different
 * names of one remote server (a service name and its IP) cannot be told apart: give the dedicated account its own user.
 * 1.40 (ZFF-v-I1): `0.0.0.0` and every IPv6 spelling of the loopback (`0::1`, `::ffff:127.0.0.1`, …, compared as
 * binary addresses) are local too.
 *
 * Pure: no I/O, no state.
 */
final class DedicatedAccountUrl
{
    /**
     * The dedicated URL when one is set, else the default one ('' when neither is).
     */
    public static function resolve(mixed $dedicated, mixed $default): string
    {
        $url = self::nonEmpty($dedicated);

        return $url ?? (self::nonEmpty($default) ?? '');
    }

    /**
     * True when a dedicated URL is set and names another account than the default one.
     *
     * A URL that does not parse is never dedicated (fail closed: the caller treats it as the default account).
     */
    public static function isDedicated(mixed $dedicated, mixed $default): bool
    {
        $url = self::nonEmpty($dedicated);
        if ($url === null) {
            return false;
        }
        $defaultUrl = self::nonEmpty($default);
        if ($defaultUrl === null) {
            return true;
        }
        if ($url === $defaultUrl) {
            return false;
        }

        try {
            return !self::sameAccount(MysqlDumpCommandFactory::connection($url), MysqlDumpCommandFactory::connection($defaultUrl));
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /**
     * The account of a URL without its password ("user@host:port", "user@localhost (socket /path)"), for diagnostics.
     */
    public static function describe(mixed $url): string
    {
        $value = self::nonEmpty($url);
        if ($value === null) {
            return '(not set)';
        }
        if (AccountFallback::refusal($value) !== null) {
            return '(not configured)';
        }
        // ZFF-v-I2: an unencoded "/" in the password moves the rest of the user info into the path ("mysql://app:12345/x@db/app"
        // parses as host "app", port 12345): never describe such a URL, the "port" would be part of the password.
        // ZFL-I1: the same "@" in the query or the fragment ("…/x?@db", "…/x#@db", "…/x?y@db").
        $parts = parse_url($value);
        foreach (['path', 'query', 'fragment'] as $part) {
            if (is_array($parts) && is_string($parts[$part] ?? null) && str_contains($parts[$part], '@')) {
                return '(not a valid MySQL / MariaDB URL)';
            }
        }

        try {
            $connection = MysqlDumpCommandFactory::connection($value);
        } catch (InvalidArgumentException) {
            return '(not a valid MySQL / MariaDB URL)';
        }
        $user = $connection['user'] !== '' ? $connection['user'] : '(no user)';
        if ($connection['socket'] !== null) {
            return sprintf('%s@localhost (socket %s)', $user, $connection['socket']);
        }

        return sprintf('%s@%s:%d', $user, (string) $connection['host'], $connection['port']);
    }

    /**
     * @param array{host: ?string, port: int, socket: ?string, user: string} $a
     * @param array{host: ?string, port: int, socket: ?string, user: string} $b
     */
    private static function sameAccount(array $a, array $b): bool
    {
        if ($a['user'] !== $b['user']) {
            return false;
        }
        if ($a['socket'] !== null && $b['socket'] !== null) {
            return $a['socket'] === $b['socket'];
        }
        $hostA = self::host($a['host']);
        $hostB = self::host($b['host']);
        // A socket and a loopback host may be the same local server: ambiguous, so the same account.
        if ($a['socket'] !== null) {
            return self::isLoopback($hostB);
        }
        if ($b['socket'] !== null) {
            return self::isLoopback($hostA);
        }
        if ($a['port'] !== $b['port']) {
            return false;
        }

        return $hostA === $hostB || (self::isLoopback($hostA) && self::isLoopback($hostB));
    }

    private static function host(?string $host): string
    {
        $host = strtolower(trim((string) $host));
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $host = substr($host, 1, -1);
        }

        return rtrim($host, '.');
    }

    private static function isLoopback(string $host): bool
    {
        if (in_array($host, ['localhost', '0.0.0.0'], true) || preg_match('/^127\.\d{1,3}\.\d{1,3}\.\d{1,3}$/', $host) === 1) {
            return true;
        }
        // ZFL-I2: the inet_aton shorthands the client resolver accepts ("127.1", "2130706433", "0x7f.1", "0177.0.0.1").
        $ipv4 = self::inetAton($host);
        if ($ipv4 !== null) {
            return $ipv4 >> 24 === 127 || $ipv4 === 0;
        }
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return false;
        }
        $binary = (string) inet_pton($host);
        // ::1, or an IPv4-mapped (::ffff:127.x.x.x) / IPv4-compatible (::127.x.x.x, ::0.0.0.0) local address.
        if ($binary === (string) inet_pton('::1')) {
            return true;
        }
        $prefix = substr($binary, 0, 12);
        if ($prefix !== str_repeat("\0", 10) . "\xff\xff" && $prefix !== str_repeat("\0", 12)) {
            return false;
        }
        $ipv4 = substr($binary, 12);

        return $ipv4[0] === "\x7f" || $ipv4 === "\0\0\0\0";
    }

    /**
     * The 32-bit value of an IPv4 address in any inet_aton form (1 to 4 parts, decimal, octal "0…" or hex "0x…"; the
     * last part fills the remaining bytes), or null when $host is not one.
     */
    private static function inetAton(string $host): ?int
    {
        if (preg_match('/^(?:0x[0-9a-f]+|[0-9]+)(?:\.(?:0x[0-9a-f]+|[0-9]+)){0,3}$/', $host) !== 1) {
            return null;
        }
        $values = [];
        foreach (explode('.', $host) as $part) {
            $base   = str_starts_with($part, '0x') ? 16 : (strlen($part) > 1 && $part[0] === '0' ? 8 : 10);
            $digits = $base === 16 ? substr($part, 2) : $part;
            // Bounded by length per base (8 hex, 10 decimal, 11 octal digits, ZFL-v-I4), then by value below.
            if (strlen(ltrim($digits, '0')) > [16 => 8, 10 => 10, 8 => 11][$base] || ($base === 8 && preg_match('/[89]/', $digits) === 1)) {
                return null;
            }
            $values[] = (int) base_convert($digits === '' ? '0' : $digits, $base, 10);
        }
        $last  = array_pop($values);
        $bytes = count($values);
        if ($last > (0xFFFFFFFF >> (8 * $bytes))) {
            return null;
        }
        $address = 0;
        foreach ($values as $i => $byte) {
            if ($byte > 255) {
                return null;
            }
            $address |= $byte << (24 - 8 * $i);
        }

        return $address | $last;
    }

    private static function nonEmpty(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
