<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Exception;

use RuntimeException;
use Throwable;

/**
 * A manual backup delete was refused because the host suspended the retention (1.44+, LH-PURGE-HOOKS).
 *
 * The message is neutral on purpose (it never says why): the host maps the exception to its own wording
 * (e.g. `deletion_refused`). Nothing was deleted.
 */
final class BackupDeletionRefusedException extends RuntimeException implements SiteBackupException
{
    public function __construct(string $message = 'The backup cannot be deleted right now; nothing was deleted.', ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
