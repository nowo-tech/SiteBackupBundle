<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Drill\Remote;

use Closure;
use InvalidArgumentException;
use JsonException;
use Nowo\SiteBackupBundle\Backup\BackupArchiver;
use Nowo\SiteBackupBundle\Backup\PrivateTempDirectory;
use Nowo\SiteBackupBundle\Drill\BeatingProgress;
use Nowo\SiteBackupBundle\Drill\DrillProgressInterface;
use Nowo\SiteBackupBundle\Drill\RestoreDrill;
use Nowo\SiteBackupBundle\Drill\SnapshotTableStats;
use Nowo\SiteBackupBundle\Event\RemoteDrillApprovedEvent;
use Nowo\SiteBackupBundle\Event\RemoteDrillFailedEvent;
use Nowo\SiteBackupBundle\Event\RemoteDrillFinishedEvent;
use Nowo\SiteBackupBundle\Event\RemoteDrillRequestedEvent;
use Nowo\SiteBackupBundle\Event\RemoteDrillStartedEvent;
use Nowo\SiteBackupBundle\Exception\CorruptArchiveException;
use Nowo\SiteBackupBundle\Exception\DumpFailedException;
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
use Nowo\SiteBackupBundle\Remote\RemoteStream;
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
use function str_contains;
use function str_starts_with;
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
 * 1. {@see RemoteDrillRequestedEvent}; the schema is checked; the drill account `backup.drill.database_url` is
 *    required (owner decision 2026-12-01: never the live account); with `backup.drill.skip_binlog`, a signature
 *    verification key (`backup.signing`) too (1.43, ZJJ-18); the host's
 *    {@see RemoteDrillSourceResolverInterface} authorises and locates the run, and its answer must name the requested
 *    run / backup / tenant;
 * 2. one drill per run: a {@see BackupOperationLock} on a key derived from {@see RemoteDrillRequest::subject()}
 *    (symfony/lock store when configured, else a `flock()` in storage_dir);
 * 3. before any token is spent or escrow read (ZGF-I4 / L4): the sidecar must record the size and SHA-256 and match
 *    the object; size limit; free space for the download and its decrypted copy; the throwaway schema is created
 *    (a second drill on the same schema, or one left by a killed drill, fails here);
 * 4. with an approval token only: {@see DrillApprovalGateInterface::consume()} (single use, bound to the subject and
 *    the operator, short lived; checked again here), {@see RemoteDrillApprovedEvent}, then the escrow is read;
 * 5. {@see RemoteDrillStartedEvent}; streamed download into a private (0700) directory, file 0600, with a deadline;
 *    size and SHA-256 compared before anything is decrypted; signature checked when required;
 * 6. decrypt and extract with the import guards and a free-space check on the decompressed size (ZGF-L2), with the
 *    heartbeat (ZGF-L3); restore into the throwaway schema, compare;
 * 7. in `finally`: the escrowed password is wiped, the schema dropped, the temporary directory removed;
 *    {@see RemoteDrillFinishedEvent} or {@see RemoteDrillFailedEvent} (redacted).
 *
 * 1.42+: a {@see DrillProgressInterface} passed as `$tick` is told the phases (download bytes, verify, decrypt,
 * import tables, compare); the comparison uses the dump's snapshot statistics when the archive has them
 * ({@see SnapshotTableStats}) and the request's tolerated tables.
 *
 * Worker mode: no state is kept on the service between calls; the lock handle, the password and the temporary
 * directory belong to one call. A killed process leaves an owner-tagged directory that `nowo:site-backup:cleanup`
 * removes, and possibly the throwaway schema (the next drill on it fails before spending its token; drop it by hand).
 */
final class RemoteRestoreDrill implements RemoteRestoreDrillInterface
{
    public const DEFAULT_MAX_ARCHIVE_BYTES = 53_687_091_200;

    public const DEFAULT_DOWNLOAD_TIMEOUT = 3600;

    public const DEFAULT_APPROVAL_MAX_TTL = 900;

    /** Free space needed before the download, in archive sizes: the download and its decrypted copy. */
    public const DISK_FACTOR = 2;

    /** Shortest interval between two lock refreshes of the heartbeat (ZGF-I1). */
    public const LOCK_REFRESH_SECONDS = 30;

    public const ACCOUNT_REQUIRED = 'Remote restore drills always run on backup.drill.database_url (an account granted only on the drill schemas), never on the live account: configure it.';

    /** 1.43 (ZJJ-13): backup.drill.skip_binlog on a remote archive whose signature was not verified. */
    public const SKIP_BINLOG_UNSIGNED = 'backup.drill.skip_binlog is refused for remote archives whose signature is not verified (or that were imported): its grant (SESSION_VARIABLES_ADMIN) widens what a foreign dump could do. Sign your backups (backup.signing) or drill without it (see docs/SECURITY.md).';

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
        private readonly ?EventDispatcherInterface $eventDispatcher = null,
        private readonly ClockInterface $clock = new NativeClock(),
        private readonly Filesystem $filesystem = new Filesystem(),
        private readonly ?Closure $freeSpace = null,
    ) {
    }

    public function drill(RemoteDrillRequest $request, #[SensitiveParameter] ?ArchivePassword $password = null, #[SensitiveParameter] ?string $approvalToken = null, ?callable $tick = null): RemoteDrillReport
    {
        $drillId = bin2hex(random_bytes(8));
        $this->eventDispatcher?->dispatch(new RemoteDrillRequestedEvent($drillId, $request));

        try {
            if ($password instanceof ArchivePassword && $approvalToken !== null) {
                throw new InvalidArgumentException('Pass the archive password or an approval token for the escrow, not both.');
            }
            if ($approvalToken === '') {
                throw new RemoteDrillDeniedException('The approval token is empty.');
            }
            $this->drill->assertSchema($request->schema);
            if (!$this->drill->usesRestrictedAccount()) {
                throw new InvalidArgumentException(self::ACCOUNT_REQUIRED);
            }
            if ($this->drill->skipsBinlog() && !$this->archiver->canVerifySignatures()) {
                // 1.43 (ZJJ-18): no verification key, no signed archive: refused before any token, escrow or schema.
                throw new InvalidArgumentException(self::SKIP_BINLOG_UNSIGNED);
            }
            $source = $this->resolve($request);

            $lock = $this->lock($request)->acquire();
            try {
                $result = $this->run($drillId, $request, $source, $password, $approvalToken, $this->beat($lock, $tick), $tick instanceof DrillProgressInterface ? $tick : null);
            } finally {
                $lock->release();
            }
        } catch (Throwable $e) {
            $this->eventDispatcher?->dispatch(new RemoteDrillFailedEvent($drillId, $request, SecretRedactor::fromThrowable($e), $e::class));

            throw $e;
        }

        $this->eventDispatcher?->dispatch(new RemoteDrillFinishedEvent($drillId, $request, $result->report));

        return $result;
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
     * Heartbeat: the host's tick every time, the lock refresh at most every {@see self::LOCK_REFRESH_SECONDS} (ZGF-I1).
     *
     * @param (callable(): void)|null $tick
     *
     * @return Closure(): void
     */
    private function beat(BackupOperationLockHandle $lock, ?callable $tick): Closure
    {
        $last = null;

        return static function () use ($lock, $tick, &$last): void {
            $now = hrtime(true);
            if ($last === null || $now - $last >= self::LOCK_REFRESH_SECONDS * 1_000_000_000) {
                $lock->refresh();
                $last = $now;
            }
            if ($tick !== null) {
                $tick();
            }
        };
    }

    /**
     * @param Closure(): void $beat
     */
    private function run(string $drillId, RemoteDrillRequest $request, RemoteDrillSource $source, #[SensitiveParameter] ?ArchivePassword $password, #[SensitiveParameter] ?string $approvalToken, Closure $beat, ?DrillProgressInterface $progress): RemoteDrillReport
    {
        $started  = hrtime(true);
        $work     = PrivateTempDirectory::createOwned(self::WORK_PREFIX, $this->workDir);
        $created  = false;
        $escrowed = null;

        try {
            [$sha256, $size, $sidecar] = $this->inspect($source, $work);
            $this->createSchema($request->schema);
            $created = true;

            if ($approvalToken !== null) {
                $approval = $this->approve($approvalToken, $request);
                $this->eventDispatcher?->dispatch(new RemoteDrillApprovedEvent($drillId, $request, $approval->approvedBy, $approval->expiresAt));
                $escrowed = $this->escrow->release($source, $approval);
                $password = $escrowed;
            }
            $this->eventDispatcher?->dispatch(new RemoteDrillStartedEvent($drillId, $request, $source->key, $escrowed instanceof ArchivePassword));

            $archive = $this->download($source, $work, $sha256, $size, $beat, $progress);
            // Size and SHA-256 were checked by the download; the signature, then decryption and extraction follow.
            $progress?->progress(DrillProgressInterface::VERIFY);
            $progress?->progress(DrillProgressInterface::DECRYPT);
            $unpacked = $this->archiver->unpackForDrill($archive, $sha256, $sidecar, $password, $work, $beat, $this->budget($work));
            $this->filesystem->remove($archive);
            if ($this->drill->skipsBinlog() && (!$unpacked['signed'] || isset($unpacked['meta']['imported_from']))) {
                // 1.43 (ZJJ-13): only an archive this bundle signed (verified) may run on the wider grant.
                throw new InvalidArgumentException(self::SKIP_BINLOG_UNSIGNED);
            }
            $expected = SnapshotTableStats::expected($unpacked['meta']);
            $report   = $this->drill->importAndCompare($unpacked['payload'] . '/database/dump.sql', $expected['stats'], $request->schema, $request->rowTolerance, $progress instanceof DrillProgressInterface ? new BeatingProgress($progress, $beat) : $beat, $started, $request->tolerateTables, $expected['unstable'], $expected['in_snapshot']);
        } finally {
            $escrowed?->wipe();
            try {
                if ($created) {
                    $this->drill->dropSchema($request->schema);
                }
            } finally {
                $this->filesystem->remove($work);
            }
        }

        return new RemoteDrillReport($drillId, $report, $source->key, $unpacked['signed'], $escrowed instanceof ArchivePassword);
    }

    /**
     * Creates the throwaway schema before any token is spent (ZGF-L4). The `DROP DATABASE` advice is given only for
     * MySQL error 1007 ("database exists") on a drill-named schema (ZGJ-L2): never for another schema or failure.
     */
    private function createSchema(string $schema): void
    {
        try {
            $this->drill->createSchema($schema);
        } catch (DumpFailedException $e) {
            if (str_contains($e->getMessage(), 'ERROR 1007 ') && str_starts_with($schema, RemoteDrillRequest::DEFAULT_SCHEMA)) {
                throw new InvalidArgumentException(sprintf('The drill schema "%s" already exists: another drill is using it, or a killed drill left it behind (when no drill runs, drop it on the drill account: DROP DATABASE `%s`). No approval token was spent and the escrow was not read.', $schema, $schema), 0, $e);
            }

            throw new InvalidArgumentException(sprintf('The drill schema "%s" cannot be created on the drill account (check its grants and the schema name). No approval token was spent and the escrow was not read.', $schema), 0, $e);
        }
    }

    /**
     * Checks the archive against its sidecar and the limits, without downloading it (before the escrow, ZGF-I4).
     *
     * @return array{0: string, 1: int, 2: array<string, mixed>} SHA-256, size, sidecar
     */
    private function inspect(RemoteDrillSource $source, string $work): array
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
        $this->assertFreeSpace($work, $size * self::DISK_FACTOR);

        return [$sha, $size, $sidecar];
    }

    /**
     * Free-space check of the work directory; an unknown free space fails too (ZGF-L2).
     */
    private function assertFreeSpace(string $work, int $needed): void
    {
        $free = ($this->freeSpace ?? static fn (string $dir): float|false => @disk_free_space($dir))($work);
        if ($free === false || $free < $needed) {
            throw new InsufficientDiskException('the drill work directory', $needed, $free === false ? 0 : (int) $free);
        }
    }

    /**
     * The archiver calls it with the decompressed size before it extracts anything (ZGF-L2).
     *
     * @return Closure(int): void
     */
    private function budget(string $work): Closure
    {
        return function (int $bytes) use ($work): void {
            $this->assertFreeSpace($work, $bytes);
        };
    }

    /**
     * Streams the archive into $work and verifies size and SHA-256.
     *
     * The deadline counts from before the target opens the archive: a target may download all of it there and return a
     * buffered copy. The bundle cannot interrupt that call; it refuses the copy when it arrives too late.
     *
     * @param Closure(): void $beat
     */
    private function download(RemoteDrillSource $source, string $work, string $sha, int $size, Closure $beat, ?DrillProgressInterface $progress = null): string
    {
        $target = $source->target;
        $path   = $work . '/archive';
        $out    = @fopen($path, 'x');
        if ($out === false) {
            throw new RuntimeException('Unable to create the drill download file.');
        }
        chmod($path, 0o600);

        $in      = null;
        $hash    = hash_init('sha256');
        $written = 0;
        try {
            $deadline = $this->clock->now()->getTimestamp() + $this->downloadTimeoutSeconds;
            $in       = $this->remote('read', static fn (): mixed => $target->openRead($source->key));
            if (!is_resource($in)) {
                throw new RemoteTargetException('The remote target returned no readable stream.');
            }
            stream_set_timeout($in, $this->downloadTimeoutSeconds);
            $progress?->progress(DrillProgressInterface::DOWNLOAD, 0, $size);
            while (!feof($in)) {
                $chunk = $this->read($in, self::CHUNK_BYTES, $deadline);
                $written += strlen($chunk);
                if ($written > $size) {
                    throw new CorruptArchiveException('The remote archive is larger than its sidecar records.', CorruptArchiveException::CHECKSUM);
                }
                hash_update($hash, $chunk);
                fwrite($out, $chunk);
                $beat();
                $progress?->progress(DrillProgressInterface::DOWNLOAD, $written, $size);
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

        return $path;
    }

    /**
     * The next chunk of a remote stream, within the deadline.
     *
     * @param resource $in
     * @param positive-int $length
     *
     * @throws RemoteTargetException
     */
    private function read($in, int $length, int $deadline): string
    {
        if ($this->clock->now()->getTimestamp() > $deadline) {
            throw new RemoteTargetException('The download exceeded backup.drill.remote.download_timeout.');
        }
        $chunk = RemoteStream::read($in, $length, $this->clock);
        // PHP leaves `timed_out` out for streams that cannot time out (`php://temp`, `data:`), whatever the stubs say.
        if (stream_get_meta_data($in)['timed_out'] ?? false) { // @phpstan-ignore nullCoalesce.offset
            throw new RemoteTargetException('The remote read failed or timed out.');
        }

        return $chunk;
    }

    /**
     * @throws CorruptArchiveException|RemoteTargetException
     *
     * @return array<string, mixed>
     */
    private function readSidecar(BackupRemoteTargetInterface $target, string $key): array
    {
        $deadline = $this->clock->now()->getTimestamp() + $this->downloadTimeoutSeconds;
        $stream   = $this->remote('sidecar read', static fn (): mixed => $target->openRead($key));
        $raw      = '';
        try {
            if (is_resource($stream)) {
                stream_set_timeout($stream, $this->downloadTimeoutSeconds);
            }
            // EO-I10: network streams return short reads; read up to the cap in a loop.
            while (is_resource($stream) && !feof($stream) && strlen($raw) <= self::SIDECAR_MAX_BYTES) {
                $raw .= $this->read($stream, self::SIDECAR_MAX_BYTES + 1 - strlen($raw), $deadline);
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
     * Runs a target call; a host exception becomes a redacted {@see RemoteTargetException} that is never chained
     * (ZGF-L1: its message or trace may hold signed URLs or headers).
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
            throw $this->wrap($operation, $e);
        }
    }

    private function wrap(string $operation, Throwable $e): RemoteTargetException
    {
        return new RemoteTargetException(sprintf('Remote %s failed (%s): %s', $operation, $e::class, mb_substr(SecretRedactor::redact($e->getMessage()), 0, 300)));
    }
}
