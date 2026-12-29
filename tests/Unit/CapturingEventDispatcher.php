<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Unit;

use Nowo\SiteBackupBundle\Event\DatabaseImportedEvent;
use Psr\EventDispatcher\EventDispatcherInterface;
use Throwable;

/**
 * Keeps every dispatched event object (1.44+ tests that look at the event's data). With $importListenerFailure, a
 * {@see DatabaseImportedEvent} listener that throws it (e.g. the cache backend is down).
 */
final class CapturingEventDispatcher implements EventDispatcherInterface
{
    /** @var list<object> */
    public array $events = [];

    public function __construct(private readonly ?Throwable $importListenerFailure = null)
    {
    }

    public function dispatch(object $event): object
    {
        $this->events[] = $event;
        if ($event instanceof DatabaseImportedEvent && $this->importListenerFailure instanceof Throwable) {
            throw $this->importListenerFailure;
        }

        return $event;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return list<T>
     */
    public function of(string $class): array
    {
        $found = [];
        foreach ($this->events as $event) {
            if ($event instanceof $class) {
                $found[] = $event;
            }
        }

        return $found;
    }
}
