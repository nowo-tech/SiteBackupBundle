<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Settings;

use JsonSerializable;
use Nowo\SiteBackupBundle\Retention\RetentionPolicy;

use function array_unique;
use function array_values;
use function filter_var;
use function in_array;
use function is_bool;
use function is_int;
use function is_string;
use function max;
use function min;
use function preg_match;
use function trim;

use const FILTER_NULL_ON_FAILURE;
use const FILTER_VALIDATE_BOOL;

/**
 * Effective runtime settings returned by {@see SiteBackupConfigProviderInterface} (1.40, REQ-RUNTIME-004).
 *
 * The bundle validates and clamps here every value it receives from a provider (rule 9, a provider is never trusted):
 *
 * - an integer may be an int or a string of digits (a resolved `%env()%` value); anything else is invalid;
 * - `process_timeout` is clamped to [{@see self::MIN_PROCESS_TIMEOUT}, {@see self::MAX_PROCESS_TIMEOUT}] and
 *   `stats_lock_wait_timeout` to [{@see self::MIN_STATS_LOCK_WAIT_TIMEOUT}, {@see self::MAX_STATS_LOCK_WAIT_TIMEOUT}];
 *   an invalid value keeps the default (or, through {@see self::with()}, the value underneath);
 * - the retention deletes backups, so it **fails closed**: a negative or unreadable `keep_last` / `max_age_days`
 *   turns the whole local retention off ({@see self::retentionPolicy()} is null, nothing is deleted) and
 *   {@see self::retentionInvalid()} is true. Large values are clamped to {@see self::MAX_RETENTION} (keeps more).
 *
 * {@see self::invalidSettings()} names the settings that were rejected (never their values), for a warning.
 *
 * No secret is held here: the connection URLs, keys, hashes and tokens of the bundle are env-only. Immutable and
 * stateless: worker-safe.
 */
final readonly class SiteBackupConfig implements JsonSerializable
{
    public const DEFAULT_PROCESS_TIMEOUT = 600;
    public const MIN_PROCESS_TIMEOUT     = 30;
    public const MAX_PROCESS_TIMEOUT     = 604_800;

    public const DEFAULT_STATS_LOCK_WAIT_TIMEOUT = 5;
    public const MIN_STATS_LOCK_WAIT_TIMEOUT     = 1;
    public const MAX_STATS_LOCK_WAIT_TIMEOUT     = 31_536_000;

    public const MAX_RETENTION = 1_000_000;

    private const INT_PATTERN = '/^-?\d{1,18}$/D';

    private int $processTimeout;

    private ?int $retentionKeepLast;

    private ?int $retentionMaxAgeDays;

    private bool $retentionInvalid;

    private bool $recordTableStats;

    private int $statsLockWaitTimeout;

    private int $processTimeoutCeiling;

    private bool $allowStoreRetention;

    /** @var list<string> */
    private array $invalidSettings;

    /**
     * Null means "not set": the documented default applies.
     *
     * @param list<string> $invalidSettings settings a layering provider already rejected ({@see self::with()})
     * @param mixed $processTimeoutCeiling 1.40 (ZFL-M1): env-only `runtime_settings.max_process_timeout`, the highest
     *                                     `process_timeout` {@see self::with()} accepts from a store; null (or lower
     *                                     than `process_timeout`) = `process_timeout` itself
     * @param mixed $allowStoreRetention 1.40 (ZFL-v-L1): env-only `runtime_settings.allow_store_retention`; without
     *                                   it {@see self::with()} ignores a stored retention when no rule is configured
     */
    public function __construct(
        mixed $processTimeout = null,
        mixed $retentionKeepLast = null,
        mixed $retentionMaxAgeDays = null,
        mixed $recordTableStats = null,
        mixed $statsLockWaitTimeout = null,
        array $invalidSettings = [],
        mixed $processTimeoutCeiling = null,
        mixed $allowStoreRetention = false,
    ) {
        $invalid = $invalidSettings;

        $this->processTimeout        = $this->clamp(self::int($processTimeout, SiteBackupSettings::PROCESS_TIMEOUT, $invalid), self::DEFAULT_PROCESS_TIMEOUT, self::MIN_PROCESS_TIMEOUT, self::MAX_PROCESS_TIMEOUT, SiteBackupSettings::PROCESS_TIMEOUT, $invalid);
        $this->statsLockWaitTimeout  = $this->clamp(self::int($statsLockWaitTimeout, SiteBackupSettings::DRILL_STATS_LOCK_WAIT_TIMEOUT, $invalid), self::DEFAULT_STATS_LOCK_WAIT_TIMEOUT, self::MIN_STATS_LOCK_WAIT_TIMEOUT, self::MAX_STATS_LOCK_WAIT_TIMEOUT, SiteBackupSettings::DRILL_STATS_LOCK_WAIT_TIMEOUT, $invalid);
        $ignored                     = [];
        $ceiling                     = self::int($processTimeoutCeiling, 'runtime_settings.max_process_timeout', $ignored);
        $this->processTimeoutCeiling = $ceiling === null ? $this->processTimeout : min(self::MAX_PROCESS_TIMEOUT, max($this->processTimeout, $ceiling));
        $this->allowStoreRetention   = $this->bool($allowStoreRetention, 'runtime_settings.allow_store_retention', $ignored) ?? false;
        $this->recordTableStats      = $this->bool($recordTableStats, SiteBackupSettings::DRILL_RECORD_TABLE_STATS, $invalid) ?? false;

        $keepLast = $this->retention($retentionKeepLast, SiteBackupSettings::RETENTION_KEEP_LAST, $invalid);
        $maxAge   = $this->retention($retentionMaxAgeDays, SiteBackupSettings::RETENTION_MAX_AGE_DAYS, $invalid);
        // Fail closed: one unusable retention rule turns the whole retention off (a dropped "keep" rule deletes more).
        $this->retentionInvalid = $keepLast === false || $maxAge === false
            || in_array(SiteBackupSettings::RETENTION_KEEP_LAST, $invalid, true)
            || in_array(SiteBackupSettings::RETENTION_MAX_AGE_DAYS, $invalid, true);
        $this->retentionKeepLast   = $this->retentionInvalid || $keepLast === false ? null : $keepLast;
        $this->retentionMaxAgeDays = $this->retentionInvalid || $maxAge === false ? null : $maxAge;

        $this->invalidSettings = array_values(array_unique($invalid));
    }

    /**
     * A copy where every non-null argument replaces the current value; null keeps the current one. Used by a provider
     * that layers a store over the bundle configuration.
     *
     * An invalid timeout or flag keeps the current value (and is reported). An invalid retention value turns the
     * retention off: a store must not make the bundle delete by a rule it could not read.
     *
     * 1.40 (audit ZFL) bounds what a store can change, so a settings admin cannot weaken the configuration:
     * - `process_timeout` is capped at {@see self::processTimeoutCeiling()} (env-only, default the configured value),
     *   so the operation lock TTL and the stale-restore window always cover it (ZFL-M1);
     * - `retention_keep_last` / `retention_max_age_days`: when a rule is configured, a stored rule is raised to at least
     *   that rule (and at least 1), so the store can only keep more (ZFL-L1). When no rule is configured (nothing is
     *   deleted), a stored rule is ignored (reported as `<key>:ignored`) unless the env-only
     *   `runtime_settings.allow_store_retention` is true; then a stored rule of at least 1 applies (ZFL-v-L1);
     * - `drill_stats_lock_wait_timeout` is capped at the current value: a store can shorten the lock wait, never
     *   lengthen the write stall of `CHECKSUM TABLE` (ZFL-L2).
     * A capped value is reported in {@see self::invalidSettings()} by its key, a raised retention as `<key>:raised`.
     */
    public function with(
        mixed $processTimeout = null,
        mixed $retentionKeepLast = null,
        mixed $retentionMaxAgeDays = null,
        mixed $recordTableStats = null,
        mixed $statsLockWaitTimeout = null,
    ): self {
        $invalid = $this->invalidSettings;
        // ZFL-v-L1: no configured rule means "keep everything"; a store may enable one only with the env-only opt-in.
        if ($this->retentionKeepLast === null && $this->retentionMaxAgeDays === null && !$this->retentionInvalid && !$this->allowStoreRetention) {
            foreach ([SiteBackupSettings::RETENTION_KEEP_LAST => $retentionKeepLast, SiteBackupSettings::RETENTION_MAX_AGE_DAYS => $retentionMaxAgeDays] as $key => $stored) {
                if ($this->blankToNull($stored) !== null) {
                    $invalid[] = $key . ':ignored';
                }
            }
            $retentionKeepLast = $retentionMaxAgeDays = null;
        }

        return new self(
            $this->cap($this->overlayInt($processTimeout, $this->processTimeout, SiteBackupSettings::PROCESS_TIMEOUT, $invalid), $this->processTimeoutCeiling, SiteBackupSettings::PROCESS_TIMEOUT, $invalid),
            $this->retentionOverlay($retentionKeepLast, $this->retentionKeepLast, SiteBackupSettings::RETENTION_KEEP_LAST, $invalid),
            $this->retentionOverlay($retentionMaxAgeDays, $this->retentionMaxAgeDays, SiteBackupSettings::RETENTION_MAX_AGE_DAYS, $invalid),
            $this->overlayBool($recordTableStats, $this->recordTableStats, $invalid),
            $this->cap($this->overlayInt($statsLockWaitTimeout, $this->statsLockWaitTimeout, SiteBackupSettings::DRILL_STATS_LOCK_WAIT_TIMEOUT, $invalid), $this->statsLockWaitTimeout, SiteBackupSettings::DRILL_STATS_LOCK_WAIT_TIMEOUT, $invalid),
            $invalid,
            $this->processTimeoutCeiling,
            $this->allowStoreRetention,
        );
    }

    /**
     * 1.40 (ZFL-v-I3): this value with `process_timeout` capped at the ceiling of $limits (the bundle configuration).
     * Applied by {@see BoundedSiteBackupConfigProvider} to every provider, host aliases included.
     */
    public function boundedBy(self $limits): self
    {
        $ceiling = $limits->processTimeoutCeiling;
        if ($this->processTimeout <= $ceiling && $this->processTimeoutCeiling === $ceiling) {
            return $this;
        }
        $invalid = $this->invalidSettings;

        return new self(
            $this->cap($this->processTimeout, $ceiling, SiteBackupSettings::PROCESS_TIMEOUT, $invalid),
            $this->retentionKeepLast,
            $this->retentionMaxAgeDays,
            $this->recordTableStats,
            $this->statsLockWaitTimeout,
            $invalid,
            $ceiling,
            $this->allowStoreRetention,
        );
    }

    /**
     * Hard and idle timeout of every subprocess, in seconds, clamped to [30, 604800].
     */
    public function processTimeout(): int
    {
        return $this->processTimeout;
    }

    /**
     * 1.40 (ZFL-M1): the highest `process_timeout` a layered store may set (env-only
     * `runtime_settings.max_process_timeout`, default the configured `process_timeout`). The lock TTL and the
     * stale-restore window are derived from it and from the runtime value, whichever is higher.
     */
    public function processTimeoutCeiling(): int
    {
        return $this->processTimeoutCeiling;
    }

    /**
     * Operation / setup lock TTL for this value: 4 × max(`process_timeout`, ceiling) + 300 s (ZFL-M1).
     */
    public function operationLockTtl(): float
    {
        return (float) (4 * max($this->processTimeout, $this->processTimeoutCeiling) + 300);
    }

    /**
     * The local retention of `storage_dir`; null = keep everything (not set, or invalid: fail closed).
     */
    public function retentionPolicy(): ?RetentionPolicy
    {
        if ($this->retentionKeepLast === null && $this->retentionMaxAgeDays === null) {
            return null;
        }

        return new RetentionPolicy(keepLast: $this->retentionKeepLast, maxAgeDays: $this->retentionMaxAgeDays);
    }

    /**
     * `backup.retention.keep_last` (null = not set or retention invalid).
     */
    public function retentionKeepLast(): ?int
    {
        return $this->retentionKeepLast;
    }

    /**
     * `backup.retention.max_age_days` (null = not set or retention invalid).
     */
    public function retentionMaxAgeDays(): ?int
    {
        return $this->retentionMaxAgeDays;
    }

    /**
     * Whether a retention value was unusable, so the retention is off (nothing is deleted).
     */
    public function retentionInvalid(): bool
    {
        return $this->retentionInvalid;
    }

    /**
     * Record table statistics on the backups built from the defaults.
     */
    public function recordTableStats(): bool
    {
        return $this->recordTableStats;
    }

    /**
     * Seconds each table statistics query waits for a table lock, clamped to [1, 31536000].
     */
    public function statsLockWaitTimeout(): int
    {
        return $this->statsLockWaitTimeout;
    }

    /**
     * Keys of {@see SiteBackupSettings::SETTINGS} whose value was rejected or clamped (never the values).
     *
     * @return list<string>
     */
    public function invalidSettings(): array
    {
        return $this->invalidSettings;
    }

    /**
     * `restore.stale_after_seconds` (env-only), computed from the configuration only, never from a store (the restore
     * gate runs on every request while the database is replaced, ZFL-v-L2): max(configured window,
     * 2 × max(`process_timeout`, `runtime_settings.max_process_timeout`)). Every provider value is capped at that
     * ceiling ({@see BoundedSiteBackupConfigProvider}), so the window covers the timeout in use. 0 = never stale (kept);
     * an explicit smaller window is raised (ZFL-v-I2). Also used as a service factory so an env placeholder is resolved
     * at runtime.
     */
    public static function staleAfterSeconds(mixed $staleAfterSeconds, mixed $processTimeout, mixed $processTimeoutCeiling = null): int
    {
        $ignored    = [];
        $configured = self::int($staleAfterSeconds, 'restore.stale_after_seconds', $ignored);
        if ($configured === 0) {
            return 0;
        }
        $derived = 2 * (new self($processTimeout, processTimeoutCeiling: $processTimeoutCeiling))->processTimeoutCeiling();

        return $configured !== null && $configured > 0 ? max($configured, $derived) : $derived;
    }

    /**
     * TTL of the operation and setup locks (env-only): 4 × max(`process_timeout`, `runtime_settings.max_process_timeout`)
     * + 300 s, resolved at runtime. The lock also takes the runtime value of the settings port (ZFL-M1).
     */
    public static function lockTtl(mixed $processTimeout, mixed $processTimeoutCeiling = null): float
    {
        return (new self($processTimeout, processTimeoutCeiling: $processTimeoutCeiling))->operationLockTtl();
    }

    /**
     * Log / dump view: the effective values and the rejected keys.
     *
     * @return array<string, bool|int|list<string>|null>
     */
    public function jsonSerialize(): array
    {
        return [
            SiteBackupSettings::PROCESS_TIMEOUT               => $this->processTimeout,
            SiteBackupSettings::RETENTION_KEEP_LAST           => $this->retentionKeepLast,
            SiteBackupSettings::RETENTION_MAX_AGE_DAYS        => $this->retentionMaxAgeDays,
            SiteBackupSettings::DRILL_RECORD_TABLE_STATS      => $this->recordTableStats,
            SiteBackupSettings::DRILL_STATS_LOCK_WAIT_TIMEOUT => $this->statsLockWaitTimeout,
            'invalid'                                         => $this->invalidSettings,
        ];
    }

    /**
     * @param list<string> $invalid
     */
    private static function int(mixed $value, string $key, array &$invalid): ?int
    {
        if ($value === null) {
            return null;
        }
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '') {
                return null;
            }
            if (preg_match(self::INT_PATTERN, $trimmed) === 1) {
                return (int) $trimmed;
            }
        }
        $invalid[] = $key;

        return null;
    }

    /**
     * @param list<string> $invalid
     */
    private function bool(mixed $value, string $key, array &$invalid): ?bool
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }
        if (is_bool($value)) {
            return $value;
        }
        if (is_string($value) || is_int($value)) {
            $parsed = filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
            if ($parsed !== null) {
                return $parsed;
            }
        }
        $invalid[] = $key;

        return null;
    }

    /**
     * @param list<string> $invalid
     *
     * @return false|int|null false = invalid (negative or not an integer)
     */
    private function retention(mixed $value, string $key, array &$invalid): int|false|null
    {
        $before = $invalid;
        $int    = self::int($value, $key, $invalid);
        if ($invalid !== $before) {
            return false;
        }
        if ($int === null) {
            return null;
        }
        if ($int < 0) {
            $invalid[] = $key;

            return false;
        }

        return min(self::MAX_RETENTION, $int);
    }

    /**
     * @param list<string> $invalid
     */
    private function clamp(?int $value, int $default, int $min, int $max, string $key, array &$invalid): int
    {
        if ($value === null) {
            return $default;
        }
        if ($value < $min || $value > $max) {
            $invalid[] = $key;
        }

        return min($max, max($min, $value));
    }

    /**
     * @param list<string> $invalid
     */
    private function overlayInt(mixed $overlay, int $current, string $key, array &$invalid): int
    {
        $before = $invalid;
        $value  = self::int($overlay, $key, $invalid);
        if ($value === null || $invalid !== $before) {
            return $current;
        }

        return $value;
    }

    /**
     * ZFL-M1 / ZFL-L2: a layered value above $max is lowered to $max (and reported).
     *
     * @param list<string> $invalid
     */
    private function cap(int $value, int $max, string $key, array &$invalid): int
    {
        if ($value <= $max) {
            return $value;
        }
        $invalid[] = $key;

        return $max;
    }

    /**
     * ZFL-L1: a layered retention rule keeps at least as much as the current one, and at least 1. An unusable value
     * (negative, not an integer) is passed on, so the retention fails closed.
     *
     * @param list<string> $invalid
     */
    private function retentionOverlay(mixed $overlay, ?int $current, string $key, array &$invalid): mixed
    {
        $overlay = $this->blankToNull($overlay);
        if ($overlay === null) {
            return $current;
        }
        $ignored = [];
        $value   = self::int($overlay, $key, $ignored);
        if ($value === null || $value < 0) {
            return $overlay;
        }
        $floor = max(1, $current ?? 1);
        if ($value < $floor) {
            // Reported as "<key>:raised": the plain key would mean "unusable" and turn the retention off.
            $invalid[] = $key . ':raised';

            return $floor;
        }

        return $value;
    }

    private function blankToNull(mixed $value): mixed
    {
        return is_string($value) && trim($value) === '' ? null : $value;
    }

    /**
     * @param list<string> $invalid
     */
    private function overlayBool(mixed $overlay, bool $current, array &$invalid): bool
    {
        return $this->bool($overlay, SiteBackupSettings::DRILL_RECORD_TABLE_STATS, $invalid) ?? $current;
    }
}
