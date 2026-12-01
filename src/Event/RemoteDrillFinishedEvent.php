<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Event;

use Nowo\SiteBackupBundle\Drill\DrillReport;
use Nowo\SiteBackupBundle\Drill\Remote\RemoteDrillRequest;

/**
 * A remote restore drill ran to the end (1.41+): {@see DrillReport::$passed} tells whether the tables matched. The
 * throwaway schema and the temporary files are already gone.
 */
final class RemoteDrillFinishedEvent extends AbstractRemoteDrillEvent
{
    public function __construct(
        string $drillId,
        RemoteDrillRequest $request,
        private readonly DrillReport $report,
    ) {
        parent::__construct($drillId, $request);
    }

    public function getReport(): DrillReport
    {
        return $this->report;
    }
}
