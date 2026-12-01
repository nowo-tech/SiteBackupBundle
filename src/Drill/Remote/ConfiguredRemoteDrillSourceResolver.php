<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Drill\Remote;

use Nowo\SiteBackupBundle\Exception\RemoteDrillDeniedException;
use Nowo\SiteBackupBundle\Exception\RemoteTargetException;
use Nowo\SiteBackupBundle\Log\SecretRedactor;
use Nowo\SiteBackupBundle\Remote\BackupRemoteTargetInterface;
use Nowo\SiteBackupBundle\Remote\RemoteBackupPublisher;
use Throwable;

use function basename;
use function count;
use function mb_substr;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * Default {@see RemoteDrillSourceResolverInterface} (1.41+): finds a bundle backup id under
 * `backup.drill.remote.prefix` on the configured remote target (`BackupRemoteTargetInterface`), as published by
 * {@see RemoteBackupPublisher} (an archive with its `.backup.json` sidecar whose file name contains the id).
 *
 * It refuses plan run ids (host data) and tenant-scoped requests: a multi-tenant host implements the port itself.
 */
final class ConfiguredRemoteDrillSourceResolver implements RemoteDrillSourceResolverInterface
{
    public function __construct(
        private readonly ?BackupRemoteTargetInterface $target = null,
        private readonly string $prefix = '',
    ) {
    }

    public function resolve(RemoteDrillRequest $request): RemoteDrillSource
    {
        if (!$this->target instanceof BackupRemoteTargetInterface) {
            throw new RemoteDrillDeniedException('No remote target is configured: set backup.remote.flysystem_storage or alias BackupRemoteTargetInterface.');
        }
        if ($request->runId !== null || $request->backupId === null) {
            throw new RemoteDrillDeniedException('Plan runs are host data: alias RemoteDrillSourceResolverInterface to the host\'s resolver to drill a run.');
        }
        if ($request->tenantId !== null) {
            throw new RemoteDrillDeniedException('The configured resolver serves one instance only: tenant-scoped drills need the host\'s RemoteDrillSourceResolverInterface.');
        }
        if ($this->prefix !== '') {
            RemoteBackupPublisher::assertKey($this->prefix, $this->prefix . 'x');
        }

        $suffix = RemoteBackupPublisher::SIDECAR_SUFFIX;
        $keys   = [];
        try {
            foreach ($this->target->list($this->prefix) as $object) {
                $keys[$object->key] = true;
            }
        } catch (Throwable $e) {
            throw $e instanceof RemoteTargetException ? $e : new RemoteTargetException(sprintf('Remote list failed (%s): %s', $e::class, mb_substr(SecretRedactor::redact($e->getMessage()), 0, 300)));
        }

        $matches = [];
        foreach ($keys as $key => $_) {
            $key = (string) $key;
            if (!str_starts_with($key, $this->prefix) || !str_ends_with($key, $suffix)) {
                continue;
            }
            $archive = substr($key, 0, -strlen($suffix));
            if (isset($keys[$archive]) && str_contains(basename($archive), $request->backupId)) {
                $matches[] = $archive;
            }
        }
        if (count($matches) !== 1) {
            throw new RemoteTargetException($matches === [] ? 'No remote archive with a sidecar matches this backup id under the prefix.' : 'Several remote archives match this backup id: drill it through the host\'s resolver.');
        }

        return new RemoteDrillSource($this->target, $matches[0], $this->prefix, backupId: $request->backupId);
    }
}
