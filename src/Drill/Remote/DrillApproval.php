<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Drill\Remote;

use DateTimeImmutable;

/**
 * An approval to read the escrowed archive password of one drill (1.41+), returned by
 * {@see DrillApprovalGateInterface::consume()} once the token was validated and consumed. The drill refuses an
 * approval bound to another subject or operator, expired, issued in the future or living longer than
 * `backup.drill.remote.approval_max_ttl`.
 */
final readonly class DrillApproval
{
    /**
     * @param string $subject {@see RemoteDrillRequest::subject()} the token was issued for
     * @param string $operator the operator the token was issued to
     * @param string $approvedBy who approved it (the owner step), for the audit events
     */
    public function __construct(
        public string $subject,
        public string $operator,
        public string $approvedBy,
        public DateTimeImmutable $issuedAt,
        public DateTimeImmutable $expiresAt,
    ) {
    }
}
