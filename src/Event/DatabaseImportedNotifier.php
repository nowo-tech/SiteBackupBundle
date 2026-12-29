<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Event;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Dispatches {@see DatabaseImportedEvent} (1.44+) without letting a listener change the import: the database is
 * already written, so a listener that throws must not hide the original error, the history row or the clean-up of the
 * plaintext copies. The failure is logged with the exception class only (its message may quote credentials).
 *
 * @internal
 */
final class DatabaseImportedNotifier
{
    public static function notify(?EventDispatcherInterface $dispatcher, ?LoggerInterface $logger, DatabaseImportedEvent $event): void
    {
        try {
            $dispatcher?->dispatch($event);
        } catch (Throwable $e) {
            $logger?->error('SiteBackup: a DatabaseImportedEvent listener failed; the result of the import is unchanged.', ['bundle' => 'site_backup', 'action' => $event->getSource(), 'exception' => $e::class]);
        }
    }
}
