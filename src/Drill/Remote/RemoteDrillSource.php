<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Drill\Remote;

use Nowo\SiteBackupBundle\Remote\BackupRemoteTargetInterface;
use Nowo\SiteBackupBundle\Remote\RemoteBackupPublisher;

/**
 * Where the archive of a drilled run lives (1.41+), as returned by a {@see RemoteDrillSourceResolverInterface}: the
 * target adapter (used read-only: head, openRead), the archive key under its prefix (its `.backup.json` sidecar sits
 * next to it, see {@see RemoteBackupPublisher}) and the run / backup / tenant it belongs to. The drill checks those
 * against the request.
 */
final readonly class RemoteDrillSource
{
    /**
     * @param string|null $backupId bundle backup id the sidecar must carry (null = not checked)
     * @param string|null $escrowReference opaque host reference for {@see ArchivePasswordEscrowInterface} (never logged)
     */
    public function __construct(
        public BackupRemoteTargetInterface $target,
        public string $key,
        public string $prefix = '',
        public ?string $runId = null,
        public ?string $backupId = null,
        public ?string $tenantId = null,
        public ?string $escrowReference = null,
    ) {
    }
}
