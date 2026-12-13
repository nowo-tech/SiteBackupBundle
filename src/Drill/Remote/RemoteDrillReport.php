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
     * @param bool $signatureVerified true only when the archive's signature was verified with a configured key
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

    /**
     * The local drill's JSON report plus the remote fields (owner decision 2026-12-01: additive, no secrets).
     *
     * @return array{passed: bool, tables_checked: int, mismatches: list<array{table: string, expected_rows: ?int, actual_rows: ?int, expected_checksum: ?string, actual_checksum: ?string}>, duration_seconds: float, tolerated: list<array{table: string, expected_rows: ?int, actual_rows: ?int, expected_checksum: ?string, actual_checksum: ?string}>, written_during_backup: list<string>, stats_in_snapshot: bool, drill_id: string, remote_key: string, signature_verified: bool, escrow_used: bool}
     */
    public function toArray(): array
    {
        return $this->report->toArray() + [
            'drill_id'           => $this->drillId,
            'remote_key'         => $this->remoteKey,
            'signature_verified' => $this->signatureVerified,
            'escrow_used'        => $this->escrowUsed,
        ];
    }
}
