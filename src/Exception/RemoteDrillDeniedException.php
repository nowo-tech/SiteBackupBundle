<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Exception;

use RuntimeException;

/**
 * A remote restore drill was refused (1.41+): the operator may not drill this run, the approval token is missing,
 * invalid, expired, already used or bound to another run or operator, or no archive password escrow is configured.
 *
 * Messages never carry the token, the password or the escrow reference.
 */
final class RemoteDrillDeniedException extends RuntimeException implements SiteBackupException
{
}
