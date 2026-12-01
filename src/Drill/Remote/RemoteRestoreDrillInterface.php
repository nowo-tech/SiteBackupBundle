<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Drill\Remote;

use InvalidArgumentException;
use Nowo\SiteBackupBundle\Exception\BackupAlreadyRunningException;
use Nowo\SiteBackupBundle\Exception\RemoteDrillDeniedException;
use Nowo\SiteBackupBundle\Exception\SiteBackupException;
use Nowo\SiteBackupBundle\Model\ArchivePassword;
use SensitiveParameter;

/**
 * Application API (1.41+): drill a remote run — the host's "Drill this run" action and `nowo:site-backup:drill
 * --remote|--run` call it. Fetches the archive from its target into a private temporary directory, checks its size
 * and checksum (and signature) before decrypting, restores it into a throwaway schema, compares the table statistics
 * and always drops the schema and the temporary files.
 *
 * The archive password is either passed by the caller, or — with an approval token — read from the host's escrow
 * after the token was consumed. Never both; without either, only an unencrypted archive can be drilled.
 */
interface RemoteRestoreDrillInterface
{
    /**
     * @param (callable(): void)|null $tick called while long steps run (heartbeat)
     *
     * @throws RemoteDrillDeniedException refused: scope, approval or escrow
     * @throws BackupAlreadyRunningException another drill of the same run holds its lock
     * @throws InvalidArgumentException|SiteBackupException invalid request, unsafe or corrupt archive, import failure
     */
    public function drill(RemoteDrillRequest $request, #[SensitiveParameter] ?ArchivePassword $password = null, #[SensitiveParameter] ?string $approvalToken = null, ?callable $tick = null): RemoteDrillReport;
}
