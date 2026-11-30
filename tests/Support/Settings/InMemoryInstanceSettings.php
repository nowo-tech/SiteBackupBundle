<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Support\Settings;

use LogicException;
use Nowo\InstanceSettingsBundle\File\StoredSettingFile;
use Nowo\InstanceSettingsBundle\Settings\InstanceSettingsInterface;
use RuntimeException;

use function array_key_exists;
use function is_float;
use function is_int;
use function is_string;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * Fake Instance Settings store (REQ-RUNTIME-004 tests): values in memory, changed by the test between calls (a value
 * saved from another request or process). `$failing` makes every read throw with a message that quotes a fixture
 * secret (it must never reach a log). `$keysRead` lists every key the bundle asked for.
 */
final class InMemoryInstanceSettings implements InstanceSettingsInterface
{
    /** A fixture value only (never a real secret). */
    public const FAILURE_SECRET = 'fixture-store-secret';

    /** @var array<string, bool|float|int|string|null> */
    public array $values = [];

    public bool $failing = false;

    public int $reads = 0;

    /** @var list<string> */
    public array $keysRead = [];

    public function get(string $key): bool|float|int|string|null
    {
        $this->read($key);

        return $this->values[$key] ?? null;
    }

    public function getString(string $key): ?string
    {
        $value = $this->get($key);

        return is_string($value) ? $value : null;
    }

    public function getInt(string $key): ?int
    {
        $value = $this->get($key);

        return is_int($value) ? $value : null;
    }

    public function getFloat(string $key): ?float
    {
        $value = $this->get($key);

        return is_float($value) || is_int($value) ? (float) $value : null;
    }

    public function getBool(string $key): bool
    {
        return $this->get($key) === true;
    }

    public function getSecret(string $key): ?string
    {
        throw new LogicException('SiteBackup has no secret in the database: ' . $key);
    }

    public function hasSecret(string $key): bool
    {
        return false;
    }

    public function getFile(string $key): ?StoredSettingFile
    {
        throw new LogicException('No image fields.');
    }

    public function isOverridden(string $key): bool
    {
        return array_key_exists($key, $this->values);
    }

    public function getSection(string $section): array
    {
        $out = [];
        foreach ($this->values as $key => $value) {
            if (str_starts_with($key, $section . '.')) {
                $out[substr($key, strlen($section) + 1)] = $value;
            }
        }

        return $out;
    }

    public function save(string $section, array $values, string $origin = 'api'): array
    {
        throw new LogicException('Read-only fake.');
    }

    private function read(string $key): void
    {
        ++$this->reads;
        $this->keysRead[] = $key;
        if ($this->failing) {
            throw new RuntimeException('store down: mysql://app:' . self::FAILURE_SECRET . '@db/app');
        }
    }
}
