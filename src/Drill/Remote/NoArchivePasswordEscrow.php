<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Drill\Remote;

use Nowo\SiteBackupBundle\Exception\RemoteDrillDeniedException;
use Nowo\SiteBackupBundle\Model\ArchivePassword;

/**
 * Default {@see ArchivePasswordEscrowInterface} (1.41+): the bundle keeps no archive password, so it refuses.
 */
final class NoArchivePasswordEscrow implements ArchivePasswordEscrowInterface
{
    public function release(RemoteDrillSource $source, DrillApproval $approval): ArchivePassword
    {
        throw new RemoteDrillDeniedException('No archive password escrow is configured: alias ArchivePasswordEscrowInterface to the host\'s key escrow, or pass the password (--password-stdin).');
    }
}
