<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Event;

use Nowo\SiteBackupBundle\Drill\Remote\RemoteDrillRequest;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Common part of the remote restore drill audit events (1.41+): identifiers only, never a password, a token, an
 * escrow reference or a DSN. `drillId` correlates the events of one drill.
 */
abstract class AbstractRemoteDrillEvent extends Event
{
    public function __construct(
        private readonly string $drillId,
        private readonly RemoteDrillRequest $request,
    ) {
    }

    public function getDrillId(): string
    {
        return $this->drillId;
    }

    public function getOperator(): string
    {
        return $this->request->operator;
    }

    public function getRunId(): ?string
    {
        return $this->request->runId;
    }

    public function getBackupId(): ?string
    {
        return $this->request->backupId;
    }

    public function getTenantId(): ?string
    {
        return $this->request->tenantId;
    }

    public function getSchema(): string
    {
        return $this->request->schema;
    }
}
