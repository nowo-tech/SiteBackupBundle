<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Drill\Remote;

use Nowo\SiteBackupBundle\Drill\DrillReport;

/**
 * Result of a remote restore drill (1.41+): the same {@see DrillReport} as the local drill (its `toArray()` is the
 * JSON report of `nowo:site-backup:drill --json`) plus how it ran. No secrets.
 */
final readonly class RemoteDrillReport
{
    /**
     * @param string $drillId correlates the audit events of this drill
     * @param bool $signatureVerified the archive's signature was verified against a configured key
     * @param bool $escrowUsed the archive password came from the escrow (after an approval)
     */
    public function __construct(
        public string $drillId,
        public DrillReport $report,
        public string $remoteKey,
        public bool $signatureVerified,
        public bool $escrowUsed,
    ) {
    }
}
