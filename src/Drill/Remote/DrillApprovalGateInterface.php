<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Drill\Remote;

use Nowo\SiteBackupBundle\Exception\RemoteDrillDeniedException;
use SensitiveParameter;

/**
 * Port (1.41+): the host's approval step before the drill reads an escrowed archive password. The default
 * ({@see DenyAllDrillApprovalGate}) refuses every token, so no escrow is ever read until the host implements it.
 *
 * Host obligations:
 * - single use: validate AND consume the token atomically (a second call with the same token is refused, also when
 *   two workers race; e.g. a conditional UPDATE … WHERE used_at IS NULL);
 * - short lived, bound to `$request->subject()` and `$request->operator`;
 * - store only a hash of the token; never log it; throw {@see RemoteDrillDeniedException} without the token in the
 *   message;
 * - keep no per-request state on the service (worker mode).
 */
interface DrillApprovalGateInterface
{
    /**
     * @throws RemoteDrillDeniedException when the token is unknown, expired, used or bound to another run or operator
     */
    public function consume(#[SensitiveParameter] string $token, RemoteDrillRequest $request): DrillApproval;
}
