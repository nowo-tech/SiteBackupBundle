<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Backup;

use RuntimeException;

use function array_reverse;
use function bin2hex;
use function chmod;
use function dirname;
use function file_exists;
use function file_put_contents;
use function fileowner;
use function function_exists;
use function gethostname;
use function getmypid;
use function is_dir;
use function is_link;
use function is_writable;
use function mkdir;
use function posix_geteuid;
use function random_bytes;
use function rtrim;
use function sprintf;
use function sys_get_temp_dir;

/**
 * Owner-only staging directories for backup / verify / restore (1.27+, REQ-SEC-004 CG L1): the staging tree holds a
 * plaintext DB dump and .env files, so it is created 0700 under an unpredictable name (128-bit random suffix) with an
 * atomic mkdir that fails when the path already exists (no pre-planted directory or symlink is reused). The explicit
 * chmod covers a umask that strips owner bits; no process-wide umask() is touched (unsafe in threaded worker SAPIs).
 *
 * 1.38.2+: a configured base (`backup.work_dir`) that does not exist yet is created first (recursively, 0700), with
 * the same EN-I3 rules the archiver applies to work_dir: never a symbolic link, owned by the process user.
 */
final class PrivateTempDirectory
{
    private const ATTEMPTS = 5;

    public static function create(string $prefix, ?string $baseDir = null): string
    {
        $base = $baseDir === null || $baseDir === '' ? rtrim(sys_get_temp_dir(), '/\\') : self::ensureBase($baseDir);

        for ($i = 0; $i < self::ATTEMPTS; ++$i) {
            $path = $base . '/' . $prefix . bin2hex(random_bytes(16));
            if (@mkdir($path, 0o700)) {
                chmod($path, 0o700);

                return $path;
            }
        }

        throw new RuntimeException(sprintf('Unable to create a private temporary directory for the backup staging tree in "%s".', $base));
    }

    /**
     * {@see self::create()} plus the `.owner` tag (host + pid) that lets the next backup / cleanup remove the directory
     * at once when this process died (1.36+, PP-L5: option files of a killed worker do not wait for the age limit).
     */
    public static function createOwned(string $prefix, ?string $baseDir = null): string
    {
        $path = self::create($prefix, $baseDir);
        @file_put_contents($path . '/.owner', gethostname() . ' ' . getmypid());

        return $path;
    }

    /**
     * Makes sure the staging root exists and is usable (1.38.2+): missing directories are created 0700 (a concurrent
     * worker creating them at the same moment is fine), a symbolic link or a directory owned by another user is
     * refused (EN-I3, as {@see BackupArchiver} does for work_dir), and an existing directory keeps its mode.
     *
     * @throws RuntimeException "work_dir missing / not writable" with the path, or the EN-I3 refusal
     *
     * @return string the base without its trailing separator
     */
    public static function ensureBase(string $baseDir): string
    {
        $base = rtrim($baseDir, '/\\');
        if (is_link($base)) {
            throw new RuntimeException(sprintf('backup.work_dir "%s" must not be a symbolic link.', $base));
        }

        if (!is_dir($base)) {
            $missing = [];
            for ($dir = $base, $previous = null; $dir !== $previous && !file_exists($dir) && !is_link($dir); $previous = $dir, $dir = dirname($dir)) {
                $missing[] = $dir;
            }
            // A failed mkdir is fine when another worker created the tree meanwhile: is_dir() below decides.
            if (@mkdir($base, 0o700, true)) {
                foreach (array_reverse($missing) as $created) {
                    @chmod($created, 0o700);
                }
            }
        }

        if (!is_dir($base) || !is_writable($base)) {
            throw new RuntimeException(sprintf('backup.work_dir missing / not writable: "%s" (unable to create a private temporary directory for the backup staging tree).', $base));
        }
        if (function_exists('posix_geteuid') && @fileowner($base) !== posix_geteuid()) {
            throw new RuntimeException(sprintf('backup.work_dir "%s" must be owned by the user running the backup.', $base));
        }

        return $base;
    }
}
