<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Drill\Remote;

use Nowo\SiteBackupBundle\Exception\RemoteDrillDeniedException;
use Nowo\SiteBackupBundle\Model\ArchivePassword;

/**
 * Port (1.41+): the host's key escrow, asked for the archive password of a drilled run ONLY after an approval was
 * consumed ({@see DrillApprovalGateInterface}). The default ({@see NoArchivePasswordEscrow}) refuses.
 *
 * Host obligations: check the approval against the source again if it wants to, return a fresh
 * {@see ArchivePassword} (the drill wipes it after use), audit the read, never log the password nor put it in an
 * exception message; keep no per-request state on the service (worker mode).
 */
interface ArchivePasswordEscrowInterface
{
    /**
     * @throws RemoteDrillDeniedException
     */
    public function release(RemoteDrillSource $source, DrillApproval $approval): ArchivePassword;
}
