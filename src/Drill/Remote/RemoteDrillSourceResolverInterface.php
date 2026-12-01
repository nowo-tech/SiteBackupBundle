<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Drill\Remote;

use Nowo\SiteBackupBundle\Exception\RemoteDrillDeniedException;
use Nowo\SiteBackupBundle\Exception\RemoteTargetException;

/**
 * Port (1.41+): finds the remote archive of a drill request. Plan runs, targets and tenants are host data, so a host
 * that drills runs implements it (alias it to this interface). The default
 * ({@see ConfiguredRemoteDrillSourceResolver}) serves bundle backup ids on the configured remote target only.
 *
 * Host obligations:
 * - authorise: refuse ({@see RemoteDrillDeniedException}) a run the operator may not drill, or a run of another
 *   tenant than `$request->tenantId`;
 * - return the run's own target and key, and the same run / backup / tenant ids as the request (the drill refuses a
 *   mismatch);
 * - keep no per-request state on the service (worker mode).
 */
interface RemoteDrillSourceResolverInterface
{
    /**
     * @throws RemoteDrillDeniedException when the operator may not drill it
     * @throws RemoteTargetException when it cannot be found
     */
    public function resolve(RemoteDrillRequest $request): RemoteDrillSource;
}
