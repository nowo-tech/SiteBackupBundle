<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Support\Ports;

use Nowo\SiteBackupBundle\Drill\Remote\RemoteDrillRequest;
use Nowo\SiteBackupBundle\Drill\Remote\RemoteDrillSource;
use Nowo\SiteBackupBundle\Drill\Remote\RemoteDrillSourceResolverInterface;
use Nowo\SiteBackupBundle\Exception\RemoteDrillDeniedException;
use Nowo\SiteBackupBundle\Remote\InMemoryRemoteTarget;

/**
 * DDD host adapter (1.41): plan runs of tenant `t1` live under `runs/<run id>.zip`; any other tenant is refused.
 */
final class HostDrillResolver implements RemoteDrillSourceResolverInterface
{
    public function resolve(RemoteDrillRequest $request): RemoteDrillSource
    {
        if ($request->tenantId !== 't1' || $request->runId === null) {
            throw new RemoteDrillDeniedException('Not a run of this tenant.');
        }

        return new RemoteDrillSource(new InMemoryRemoteTarget(), 'runs/' . $request->runId . '.zip', 'runs/', runId: $request->runId, tenantId: 't1');
    }
}
