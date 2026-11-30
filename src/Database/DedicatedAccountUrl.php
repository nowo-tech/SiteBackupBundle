<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Database;

use function is_string;
use function trim;

/**
 * Runtime choice between a dedicated account URL and the default one (1.39+).
 *
 * `backup.database.binlog_url`, `backup.database.restore_url` and `backup.drill.database_url` may be env placeholders
 * (`%env(default::BACKUP_DRILL_DATABASE_URL)%`): such a placeholder is a non-empty string when the container is
 * compiled, so "is a dedicated account configured?" can only be answered once the value is resolved. The container
 * passes the raw values to these factories; empty, blank or unset means "use the default URL".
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
     * True when a dedicated URL is set and differs from the default one (the same URL is the same account).
     */
    public static function isDedicated(mixed $dedicated, mixed $default): bool
    {
        $url = self::nonEmpty($dedicated);

        return $url !== null && $url !== self::nonEmpty($default);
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
