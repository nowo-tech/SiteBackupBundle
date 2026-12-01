<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Event;

/**
 * A remote restore drill was requested (1.41+), before any authorisation: also dispatched for requests that are then
 * refused ({@see RemoteDrillFailedEvent} follows).
 */
final class RemoteDrillRequestedEvent extends AbstractRemoteDrillEvent
{
}
