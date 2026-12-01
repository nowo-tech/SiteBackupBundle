<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Event;

use Nowo\SiteBackupBundle\Drill\Remote\RemoteDrillRequest;
use Nowo\SiteBackupBundle\Log\SecretRedactor;

/**
 * A remote restore drill was refused or failed (1.41+); the original exception is rethrown to the caller. The schema
 * it created and its temporary files are already gone.
 *
 * {@see self::getError()} is the redacted, capped message ({@see SecretRedactor::fromThrowable()}); the exception
 * itself is not carried.
 */
final class RemoteDrillFailedEvent extends AbstractRemoteDrillEvent
{
    public function __construct(
        string $drillId,
        RemoteDrillRequest $request,
        private readonly string $error,
        private readonly string $exceptionClass,
    ) {
        parent::__construct($drillId, $request);
    }

    public function getError(): string
    {
        return $this->error;
    }

    public function getExceptionClass(): string
    {
        return $this->exceptionClass;
    }
}
