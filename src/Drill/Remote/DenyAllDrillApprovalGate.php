<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Drill\Remote;

use Nowo\SiteBackupBundle\Exception\RemoteDrillDeniedException;
use SensitiveParameter;

/**
 * Default {@see DrillApprovalGateInterface} (1.41+): fails closed, no token is ever accepted.
 */
final class DenyAllDrillApprovalGate implements DrillApprovalGateInterface
{
    public function consume(#[SensitiveParameter] string $token, RemoteDrillRequest $request): DrillApproval
    {
        throw new RemoteDrillDeniedException('No drill approval gate is configured: alias DrillApprovalGateInterface to the host\'s approval service to drill with the escrowed password.');
    }
}
