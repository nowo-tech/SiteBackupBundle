<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Drill\Remote;

use Closure;
use InvalidArgumentException;
use JsonException;
use Nowo\SiteBackupBundle\Backup\BackupArchiver;
use Nowo\SiteBackupBundle\Backup\PrivateTempDirectory;
use Nowo\SiteBackupBundle\Drill\RestoreDrill;
use Nowo\SiteBackupBundle\Event\RemoteDrillApprovedEvent;
use Nowo\SiteBackupBundle\Event\RemoteDrillFailedEvent;
use Nowo\SiteBackupBundle\Event\RemoteDrillFinishedEvent;
use Nowo\SiteBackupBundle\Event\RemoteDrillRequestedEvent;
use Nowo\SiteBackupBundle\Event\RemoteDrillStartedEvent;
use Nowo\SiteBackupBundle\Exception\CorruptArchiveException;
use Nowo\SiteBackupBundle\Exception\InsufficientDiskException;
use Nowo\SiteBackupBundle\Exception\RemoteDrillDeniedException;
use Nowo\SiteBackupBundle\Exception\RemoteTargetException;
use Nowo\SiteBackupBundle\Lock\BackupOperationLock;
use Nowo\SiteBackupBundle\Lock\BackupOperationLockHandle;
use Nowo\SiteBackupBundle\Log\SecretRedactor;
use Nowo\SiteBackupBundle\Model\ArchivePassword;
use Nowo\SiteBackupBundle\Remote\BackupRemoteTargetInterface;
use Nowo\SiteBackupBundle\Remote\RemoteBackupPublisher;
use Nowo\SiteBackupBundle\Remote\RemoteObject;
use Nowo\SiteBackupBundle\Signing\BackupSigner;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use RuntimeException;
use SensitiveParameter;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Throwable;

use function bin2hex;
use function chmod;
use function clearstatcache;
use function disk_free_space;
use function fclose;
use function feof;
use function filesize;
use function fopen;
use function fread;
use function fwrite;
use function hash;
use function hash_equals;
use function hash_final;
use function hash_init;
use function hash_update;
use function hrtime;
use function is_array;
use function is_int;
use function is_resource;
use function is_string;
use function json_decode;
use function mb_substr;
use function preg_match;
use function random_bytes;
use function sprintf;
use function stream_get_meta_data;
use function stream_set_timeout;
use function strlen;
use function substr;

use const JSON_THROW_ON_ERROR;

/**
 * Remote restore drill (1.41+, Beacon request 2026-12-01): drills the archive of a plan run, or a bundle backup id,
 * stored on a remote target (see {@see RemoteRestoreDrillInterface}).
 *
 * Order, fail closed at every step:
 * 1. {@see RemoteDrillRequestedEvent}; the schema is checked, the host's {@see RemoteDrillSourceResolverInterface}
 *    authorises and locates the run, and the result must name the requested run / backup / tenant;
 * 2. one drill per run: a {@see BackupOperationLock} on a key derived from {@see RemoteDrillRequest::subject()}
 *    (symfony/lock store when configured, else a `flock()` in storage_dir);
 * 3. with an approval token only: {@see DrillApprovalGateInterface::consume()} (single use, bound to the subject and
 *    the operator, short lived; checked again here), {@see RemoteDrillApprovedEvent}, then the escrow is read;
 * 4. {@see RemoteDrillStartedEvent}; the sidecar must record the size and SHA-256 and match the object; size limit
 *    and free-space check; streamed download into a private (0700) directory, file 0600, with a deadline; size and
 *    SHA-256 compared before anything is decrypted; signature checked when required;
 * 5. decrypt and extract with the import guards, restore into the throwaway schema, compare, drop the schema;
 * 6. the temporary directory is removed and the escrowed password wiped in `finally`;
 *    {@see RemoteDrillFinishedEvent} or {@see RemoteDrillFailedEvent} (redacted).
 *
 * A remote archive is foreign data (EO-R1): it is drilled with the restricted `backup.drill.database_url` account,
 * or with the live account only when its signature was verified with a configured key.
 *
 * Worker mode: no state is kept on the service between calls; the lock handle, the password and the temporary
 * directory belong to one call. A killed process leaves an owner-tagged directory that `nowo:site-backup:cleanup`
 * removes, and possibly the throwaway schema (the next drill on it refuses to reuse it).
 */
final class RemoteRestoreDrill implements RemoteRestoreDrillInterface
{
    public const DEFAULT_MAX_ARCHIVE_BYTES = 53_687_091_200;

    public const DEFAULT_DOWNLOAD_TIMEOUT = 3600;

    public const DEFAULT_APPROVAL_MAX_TTL = 900;

    /** Free space the work directory needs, in archive sizes: the download, its decrypted copy and the dump. */
    public const DISK_FACTOR = 3;

    private const CHUNK_BYTES = 1024 * 1024;

    private const SIDECAR_MAX_BYTES = 64 * 1024;

    /** Tolerated clock skew for an approval's issue date. */
    private const CLOCK_SKEW_SECONDS = 60;

    private const WORK_PREFIX = 'nowo-site-backup-drill-remote-';

    /**
     * @param string $lockDirectory directory of the `flock()` fallback (storage_dir)
     * @param string $lockKey base of the per-run lock keys (`backup.lock.key`)
     * @param (Closure(string): (false|float))|null $freeSpace @internal test seam for disk_free_space()
     */
    public function __construct(
        private readonly RestoreDrill $drill,
        private readonly BackupArchiver $archiver,
        private readonly RemoteDrillSourceResolverInterface $resolver,
        private readonly DrillApprovalGateInterface $approvals,
        private readonly ArchivePasswordEscrowInterface $escrow,
        private readonly string $lockDirectory,
        private readonly ?LockFactory $lockFactory = null,
        private readonly string $lockKey = BackupOperationLock::DEFAULT_KEY,
        private readonly float $lockTtlSeconds = 2700.0,
        private readonly ?string $workDir = null,
        private readonly int $maxArchiveBytes = self::DEFAULT_MAX_ARCHIVE_BYTES,
        private readonly int $downloadTimeoutSeconds = self::DEFAULT_DOWNLOAD_TIMEOUT,
        private readonly int $approvalMaxTtlSeconds = self::DEFAULT_APPROVAL_MAX_TTL,
        private readonly ?BackupSigner $signer = null,
        private readonly ?EventDispatcherInterface $eventDispatcher = null,
        private readonly ClockInterface $clock = new NativeClock(),
        private readonly Filesystem $filesystem = new Filesystem(),
        private readonly ?Closure $freeSpace = null,
    ) {
    }

    public function drill(RemoteDrillRequest $request, #[SensitiveParameter] ?ArchivePassword $password = null, #[SensitiveParameter] ?string $approvalToken = null, ?callable $tick = null): RemoteDrillReport
    {
        $drillId  = bin2hex(random_bytes(8));
        $escrowed = null;
        $this->eventDispatcher?->dispatch(new RemoteDrillRequestedEvent($drillId, $request));

        try {
            if ($password instanceof ArchivePassword && $approvalToken !== null) {
                throw new InvalidArgumentException('Pass the archive password or an approval token for the escrow, not both.');
            }
            if ($approvalToken === '') {
                throw new RemoteDrillDeniedException('The approval token is empty.');
            }
            $this->drill->assertSchema($request->schema);
            if (!$this->drill->usesRestrictedAccount() && !($this->signer?->canVerify() ?? false)) {
                throw new InvalidArgumentException($this->foreignRefusal());
            }
            $source = $this->resolve($request);

            $lock = $this->lock($request)->acquire();
            try {
                if ($approvalToken !== null) {
                    $approval = $this->approve($approvalToken, $request);
                    $this->eventDispatcher?->dispatch(new RemoteDrillApprovedEvent($drillId, $request, $approval->approvedBy, $approval->expiresAt));
                    $escrowed = $this->escrow->release($source, $approval);
                    $password = $escrowed;
                }
                $this->eventDispatcher?->dispatch(new RemoteDrillStartedEvent($drillId, $request, $source->key, $escrowed instanceof ArchivePassword));
                $result = $this->run($drillId, $request, $source, $password, $escrowed instanceof ArchivePassword, $this->beat($lock, $tick));
            } finally {
                $lock->release();
            }
        } catch (Throwable $e) {
            $this->eventDispatcher?->dispatch(new RemoteDrillFailedEvent($drillId, $request, SecretRedactor::fromThrowable($e), $e::class));

            throw $e;
        } finally {
            $escrowed?->wipe();
        }

        $this->eventDispatcher?->dispatch(new RemoteDrillFinishedEvent($drillId, $request, $result->report));

        return $result;
    }

    private function foreignRefusal(): string
    {
        return 'Drilling a remote archive needs backup.drill.database_url (an account granted only on the drill schema), or a signature verified with backup.signing: with the live account a hostile dump could write to the live database.';
    }

    /**
     * @throws RemoteDrillDeniedException|RemoteTargetException
     */
    private function resolve(RemoteDrillRequest $request): RemoteDrillSource
    {
        $source = $this->resolver->resolve($request);
        if ($source->tenantId !== $request->tenantId
            || ($request->runId !== null && $source->runId !== $request->runId)
            || ($request->backupId !== null && $source->backupId !== $request->backupId)) {
            throw new RemoteDrillDeniedException('The resolved archive does not belong to the requested run, backup or tenant.');
        }
        RemoteBackupPublisher::assertKey($source->prefix, $source->key);

        return $source;
    }

    private function lock(RemoteDrillRequest $request): BackupOperationLock
    {
        $hash = substr(hash('sha256', $request->subject()), 0, 32);

        return new BackupOperationLock(
            $this->lockDirectory,
            $this->lockFactory,
            $this->lockKey . '.drill.' . $hash,
            $this->lockTtlSeconds,
            $this->filesystem,
            '.drill-' . $hash . '.lock',
            retryAfterSeconds: 60,
        );
    }

    /**
     * @throws RemoteDrillDeniedException
     */
    private function approve(#[SensitiveParameter] string $token, RemoteDrillRequest $request): DrillApproval
    {
        $approval = $this->approvals->consume($token, $request);
        if ($approval->subject !== $request->subject() || $approval->operator !== $request->operator) {
            throw new RemoteDrillDeniedException('The approval was issued for another run or operator.');
        }
        $now      = $this->clock->now()->getTimestamp();
        $issuedAt = $approval->issuedAt->getTimestamp();
        $expires  = $approval->expiresAt->getTimestamp();
        if ($expires <= $now || $issuedAt > $now + self::CLOCK_SKEW_SECONDS || $expires - $issuedAt > $this->approvalMaxTtlSeconds) {
            throw new RemoteDrillDeniedException('The approval has expired, is not valid yet or lives longer than backup.drill.remote.approval_max_ttl.');
        }

        return $approval;
    }

    /**
     * @param (callable(): void)|null $tick
     *
     * @return Closure(): void
     */
    private function beat(BackupOperationLockHandle $lock, ?callable $tick): Closure
    {
        return static function () use ($lock, $tick): void {
            $lock->refresh();
            if ($tick !== null) {
                $tick();
            }
        };
    }

    /**
     * @param Closure(): void $beat
     */
    private function run(string $drillId, RemoteDrillRequest $request, RemoteDrillSource $source, #[SensitiveParameter] ?ArchivePassword $password, bool $escrowUsed, Closure $beat): RemoteDrillReport
    {
        $started = hrtime(true);
        $work    = PrivateTempDirectory::createOwned(self::WORK_PREFIX, $this->workDir);

        try {
            [$archive, $sha256, $sidecar] = $this->fetch($source, $work, $beat);
            $unpacked                     = $this->archiver->unpackForDrill($archive, $sha256, $sidecar, $password, $work);
            $this->filesystem->remove($archive);
            if (!$unpacked['signed'] && !$this->drill->usesRestrictedAccount()) {
                throw new InvalidArgumentException($this->foreignRefusal());
            }
            $expected = RestoreDrill::expectedStats($unpacked['meta']);
            $report   = $this->drill->drillDump($unpacked['payload'] . '/database/dump.sql', $expected, $request->schema, $request->rowTolerance, $beat, $started);
        } finally {
            $this->filesystem->remove($work);
        }

        return new RemoteDrillReport($drillId, $report, $source->key, $unpacked['signed'], $escrowUsed);
    }

    /**
     * Downloads the archive into $work after checking it against its sidecar; verifies size and SHA-256.
     *
     * @param Closure(): void $beat
     *
     * @return array{0: string, 1: string, 2: array<string, mixed>} path, SHA-256, sidecar
     */
    private function fetch(RemoteDrillSource $source, string $work, Closure $beat): array
    {
        $target = $source->target;
        $object = $this->remote('head', static fn (): ?RemoteObject => $target->head($source->key));
        if (!$object instanceof RemoteObject) {
            throw new RemoteTargetException('The remote archive does not exist.');
        }
        $sidecar = $this->readSidecar($target, $source->key . RemoteBackupPublisher::SIDECAR_SUFFIX);

        $sha  = $sidecar['sha256'] ?? null;
        $size = $sidecar['size'] ?? null;
        $id   = $sidecar['id'] ?? null;
        if (!is_string($sha) || preg_match('/^[0-9a-f]{64}$/', $sha) !== 1 || !is_int($size) || $size < 0) {
            throw new CorruptArchiveException('The remote sidecar records no valid size and SHA-256: the archive cannot be checked before decryption.', CorruptArchiveException::CHECKSUM);
        }
        $metaSha = $object->metadata['nowo-sha256'] ?? null;
        $metaId  = $object->metadata['nowo-backup-id'] ?? null;
        if ($object->sizeBytes !== $size || (is_string($metaSha) && $metaSha !== $sha) || (is_string($metaId) && $metaId !== $id)
            || ($source->backupId !== null && $id !== $source->backupId)) {
            throw new CorruptArchiveException('The remote archive does not match its sidecar or the requested backup (size, SHA-256 or backup id).', CorruptArchiveException::CHECKSUM);
        }
        if ($size > $this->maxArchiveBytes) {
            throw new RemoteTargetException(sprintf('The remote archive (%d bytes) is larger than backup.drill.remote.max_archive_bytes (%d bytes).', $size, $this->maxArchiveBytes));
        }
        $needed = $size * self::DISK_FACTOR;
        $free   = ($this->freeSpace ?? static fn (string $dir): float|false => @disk_free_space($dir))($work);
        if ($free !== false && $free < $needed) {
            throw new InsufficientDiskException('the drill work directory', $needed, (int) $free);
        }

        $path = $work . '/archive';
        $out  = @fopen($path, 'x');
        if ($out === false) {
            throw new RuntimeException('Unable to create the drill download file.');
        }
        chmod($path, 0o600);

        $in      = null;
        $hash    = hash_init('sha256');
        $written = 0;
        try {
            $in       = $this->remote('read', static fn (): mixed => $target->openRead($source->key));
            $deadline = $this->clock->now()->getTimestamp() + $this->downloadTimeoutSeconds;
            if (!is_resource($in)) {
                throw new RemoteTargetException('The remote target returned no readable stream.');
            }
            stream_set_timeout($in, $this->downloadTimeoutSeconds);
            while (!feof($in)) {
                if ($this->clock->now()->getTimestamp() > $deadline) {
                    throw new RemoteTargetException('The download exceeded backup.drill.remote.download_timeout.');
                }
                $chunk = fread($in, self::CHUNK_BYTES);
                if ($chunk === false || stream_get_meta_data($in)['timed_out']) {
                    throw new RemoteTargetException('The remote read failed or timed out.');
                }
                $written += strlen($chunk);
                if ($written > $size) {
                    throw new CorruptArchiveException('The remote archive is larger than its sidecar records.', CorruptArchiveException::CHECKSUM);
                }
                hash_update($hash, $chunk);
                fwrite($out, $chunk);
                $beat();
            }
        } finally {
            if (is_resource($in)) {
                fclose($in);
            }
            fclose($out);
        }

        // A short write (disk full) shows up as a file size that differs from what was read.
        clearstatcache(true, $path);
        if ($written !== $size || filesize($path) !== $size || !hash_equals($sha, hash_final($hash))) {
            throw new CorruptArchiveException('The downloaded archive does not match the size and SHA-256 recorded in its sidecar.', CorruptArchiveException::CHECKSUM);
        }

        return [$path, $sha, $sidecar];
    }

    /**
     * @return array<string, mixed>
     */
    private function readSidecar(BackupRemoteTargetInterface $target, string $key): array
    {
        $stream = $this->remote('sidecar read', static fn (): mixed => $target->openRead($key));
        $raw    = '';
        try {
            // EO-I10: network streams return short reads; read up to the cap in a loop.
            while (is_resource($stream) && !feof($stream) && strlen($raw) <= self::SIDECAR_MAX_BYTES) {
                $raw .= (string) fread($stream, self::SIDECAR_MAX_BYTES + 1 - strlen($raw));
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        try {
            $data = strlen($raw) > self::SIDECAR_MAX_BYTES ? null : json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $data = null;
        }
        if (!is_array($data)) {
            throw new CorruptArchiveException('The remote sidecar is unreadable or too large: the archive cannot be checked before decryption.', CorruptArchiveException::CHECKSUM);
        }

        /* @var array<string, mixed> $data */
        return $data;
    }

    /**
     * Runs a target call; a host exception becomes a redacted {@see RemoteTargetException}, never chained (its message
     * or trace may hold signed URLs or headers).
     *
     * @template T
     *
     * @param Closure(): T $call
     *
     * @return T
     */
    private function remote(string $operation, Closure $call): mixed
    {
        try {
            return $call();
        } catch (RemoteTargetException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new RemoteTargetException(sprintf('Remote %s failed (%s): %s', $operation, $e::class, mb_substr(SecretRedactor::redact($e->getMessage()), 0, 300)), $e->getCode(), $e);
        }
    }
}
