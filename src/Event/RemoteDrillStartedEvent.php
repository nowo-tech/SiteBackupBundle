<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Event;

use Nowo\SiteBackupBundle\Drill\Remote\RemoteDrillRequest;

/**
 * A remote restore drill is authorised and holds its lock (1.41+): the archive is downloaded next.
 */
final class RemoteDrillStartedEvent extends AbstractRemoteDrillEvent
{
    public function __construct(
        string $drillId,
        RemoteDrillRequest $request,
        private readonly string $remoteKey,
        private readonly bool $escrowUsed,
    ) {
        parent::__construct($drillId, $request);
    }

    public function getRemoteKey(): string
    {
        return $this->remoteKey;
    }

    public function isEscrowUsed(): bool
    {
        return $this->escrowUsed;
    }
}
