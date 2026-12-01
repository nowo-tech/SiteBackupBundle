<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Support\Ports;

use Nowo\SiteBackupBundle\Drill\Remote\DrillApproval;
use Nowo\SiteBackupBundle\Drill\Remote\DrillApprovalGateInterface;
use Nowo\SiteBackupBundle\Drill\Remote\RemoteDrillRequest;
use Nowo\SiteBackupBundle\Exception\RemoteDrillDeniedException;

/**
 * DDD host adapter (1.41): refuses every token (the host's owner step is not part of the wiring test).
 */
final class HostDrillApprovalGate implements DrillApprovalGateInterface
{
    public function consume(string $token, RemoteDrillRequest $request): DrillApproval
    {
        throw new RemoteDrillDeniedException('Unknown token.');
    }
}
