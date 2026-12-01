<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Support\Ports;

use Nowo\SiteBackupBundle\Drill\Remote\ArchivePasswordEscrowInterface;
use Nowo\SiteBackupBundle\Drill\Remote\DrillApproval;
use Nowo\SiteBackupBundle\Drill\Remote\RemoteDrillSource;
use Nowo\SiteBackupBundle\Exception\RemoteDrillDeniedException;
use Nowo\SiteBackupBundle\Model\ArchivePassword;

/**
 * DDD host adapter (1.41): the host's key escrow (empty in the wiring test).
 */
final class HostArchiveEscrow implements ArchivePasswordEscrowInterface
{
    public function release(RemoteDrillSource $source, DrillApproval $approval): ArchivePassword
    {
        throw new RemoteDrillDeniedException('No escrowed password for this run.');
    }
}
