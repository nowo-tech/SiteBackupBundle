<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Event;

use DateTimeImmutable;
use Nowo\SiteBackupBundle\Drill\Remote\RemoteDrillRequest;

/**
 * The approval token of a remote drill was consumed and accepted (1.41+): the escrowed archive password is read next.
 */
final class RemoteDrillApprovedEvent extends AbstractRemoteDrillEvent
{
    public function __construct(
        string $drillId,
        RemoteDrillRequest $request,
        private readonly string $approvedBy,
        private readonly DateTimeImmutable $expiresAt,
    ) {
        parent::__construct($drillId, $request);
    }

    public function getApprovedBy(): string
    {
        return $this->approvedBy;
    }

    public function getExpiresAt(): DateTimeImmutable
    {
        return $this->expiresAt;
    }
}
