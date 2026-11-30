<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Support\Lock;

use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\PersistingStoreInterface;

/**
 * In-memory lock store that records every TTL the lock asks for (audit ZFL-M1 tests).
 */
final class TtlRecordingStore implements PersistingStoreInterface
{
    /** @var list<float> */
    public array $ttls = [];

    /** @var array<string, true> */
    private array $held = [];

    public function save(Key $key): void
    {
        $this->held[(string) $key] = true;
    }

    public function delete(Key $key): void
    {
        unset($this->held[(string) $key]);
    }

    public function exists(Key $key): bool
    {
        return isset($this->held[(string) $key]);
    }

    public function putOffExpiration(Key $key, float $ttl): void
    {
        $this->ttls[] = $ttl;
    }
}
