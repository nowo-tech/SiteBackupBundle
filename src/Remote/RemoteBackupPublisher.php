<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Remote;

use DateTimeImmutable;
use JsonException;
use Nowo\SiteBackupBundle\Contract\RetentionSuspensionInterface;
use Nowo\SiteBackupBundle\Event\RemoteBackupPrunedEvent;
use Nowo\SiteBackupBundle\Event\RemoteBackupUploadedEvent;
use Nowo\SiteBackupBundle\Exception\RemoteTargetException;
use Nowo\SiteBackupBundle\Incremental\IncrementalOptions;
use Nowo\SiteBackupBundle\Log\SecretRedactor;
use Nowo\SiteBackupBundle\Model\BackupArtifact;
use Nowo\SiteBackupBundle\Retention\RetentionItem;
use Nowo\SiteBackupBundle\Retention\RetentionPlanner;
use Nowo\SiteBackupBundle\Retention\RetentionPolicy;
use Nowo\SiteBackupBundle\Retention\RetentionSuspension;
use Nowo\SiteBackupBundle\Signing\BackupSigner;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\NativeClock;
use Throwable;

use function array_diff_key;
use function array_fill_keys;
use function array_filter;
use function array_intersect_key;
use function array_key_exists;
use function array_keys;
use function array_merge;
use function array_pop;
use function array_reverse;
use function array_values;
use function count;
use function fclose;
use function feof;
use function fopen;
use function fwrite;
use function hash_final;
use function hash_init;
use function hash_update;
use function is_array;
use function is_int;
use function is_resource;
use function is_string;
use function json_decode;
use function json_encode;
use function mb_substr;
use function preg_match;
use function rewind;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function substr;

use const DATE_ATOM;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

/**
 * Upload → verify → sidecar, retention and orphan detection on any {@see BackupRemoteTargetInterface} (1.29+).
 *
 * Layout: `<key>` is the archive, `<key>.backup.json` its sidecar (no secrets, no local paths). The sidecar is written
 * only after the archive upload is verified, so a sidecar always means a complete archive; retention only ever counts
 * and deletes archives that have one, under the given prefix.
 */
final class RemoteBackupPublisher
{
    public const SIDECAR_SUFFIX = '.backup.json';

    public const META_PREFIX = 'nowo-';

    private const CHUNK_BYTES = 8 * 1024 * 1024;

    private const SIDECAR_MAX_BYTES = 64 * 1024;

    /** A remote read that brings no byte for this long is given up (a stream may never say that it ended). */
    private const IDLE_READ_SECONDS = 300;

    /** 1.36+: object metadata naming the chain of a chain member. */
    private const CHAIN_METADATA = 'nowo-chain-id';

    /** 1.44+: {@see PruneReport::$errors} value of an archive kept because an incremental that needs it is still there. */
    public const ERROR_DEPENDENT_NOT_DELETED = 'DependentNotDeleted';

    /** 1.44.3+: {@see PruneReport::$errors} value, under the prefix: more archives without a sidecar than one run checks. */
    public const ERROR_TOO_MANY_UNCHECKED = 'TooManyArchivesWithoutSidecar';

    /** Bundle backup ids (`Ymd-His-<8 hex>`); other ids in a sidecar are ignored by prune (EO-L3). */
    private const ID_PATTERN = '/^\d{8}-\d{6}-[0-9a-f]{8}$/';

    /** The same id anywhere in an archive key. */
    private const ID_IN_KEY_PATTERN = '/\d{8}-\d{6}-[0-9a-f]{8}/';

    /** Most `head()` calls of one prune for archives without a sidecar. */
    private const MAX_BARE_CHECKS = 1000;

    /** Exception code: the stored copy could not be read to its end, so nothing is known about its bytes. */
    private const NOT_CHECKED = 2;

    /** Tolerated clock skew for sidecar dates (EO-L3: future-dated sidecars are ignored). */
    private const FUTURE_SKEW_SECONDS = 300;

    public function __construct(
        private readonly ?EventDispatcherInterface $eventDispatcher = null,
        private readonly ClockInterface $clock = new NativeClock(),
        private readonly ?BackupSigner $signer = null,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?RetentionSuspensionInterface $retentionSuspension = null,
    ) {
    }

    /**
     * @param array<string, string> $extraMetadata host metadata (keys [a-z0-9-], not starting with `nowo-`)
     *
     * @throws RemoteTargetException upload failure or verify mismatch (the object is deleted best effort, no sidecar); 1.44.3+:
     *                               a full rehash whose read stopped keeps the object, without a sidecar
     */
    public function publish(
        BackupArtifact $artifact,
        BackupRemoteTargetInterface $target,
        string $prefix,
        string $key,
        array $extraMetadata = [],
        VerifyMode $verify = VerifyMode::SizeAndMetadata,
    ): RemoteObject {
        self::assertKey($prefix, $key);
        $metadata = $this->metadata($artifact, $extraMetadata);

        // EO-L4: never overwrite (and so never delete on failure) an object that already exists.
        try {
            $existing = $target->head($key);
        } catch (Throwable $e) {
            throw $this->wrap('head', $e);
        }
        if ($existing instanceof RemoteObject) {
            throw new RemoteTargetException('The remote key already exists; publish each backup to a new key.');
        }

        $stream = @fopen($artifact->getAbsolutePath(), 'r');
        if ($stream === false) {
            throw new RemoteTargetException('The local archive is not readable.');
        }

        try {
            $target->upload($stream, $key, $artifact->getSizeBytes(), $metadata);
        } catch (Throwable $e) {
            $this->deleteQuietly($target, $key);

            throw $this->wrap('upload', $e);
        } finally {
            fclose($stream);
        }

        try {
            $stored = $this->verify($artifact, $target, $key, $verify);
        } catch (RemoteTargetException $e) {
            // 1.44.3+: a read that stopped says nothing about the stored bytes: that copy stays, without a sidecar.
            if ($e->getCode() !== self::NOT_CHECKED) {
                $this->deleteQuietly($target, $key);
            }

            throw $e;
        }

        $sidecar = $this->openMemory($this->encode($this->sidecar($artifact)));
        try {
            $target->upload($sidecar['stream'], $key . self::SIDECAR_SUFFIX, $sidecar['size'], ['nowo-backup-id' => $artifact->getId()]);
        } catch (Throwable $e) {
            throw $this->wrap('sidecar upload', $e);
        } finally {
            fclose($sidecar['stream']);
        }

        $this->eventDispatcher?->dispatch(new RemoteBackupUploadedEvent($artifact, $stored));

        return $stored;
    }

    /**
     * Deletes what the policy drops among the archives with a sidecar under $prefix. Never runs without the just
     * created backup among them (a failed run prunes nothing), never deletes it nor the newest one.
     *
     * Only trustworthy sidecars count (EO-L3 / EO-M2): a bundle id contained in the archive key and matching its
     * `nowo-backup-id` metadata when present, the archive's size, a creation date not in the future, and — when
     * $requireSignature (default `backup.signing.required`) — a valid signature over the archive's sha256.
     *
     * 1.44+ (LH-PURGE-HOOKS): the host's {@see RetentionSuspensionInterface} is asked before each archive is deleted
     * (its sidecar goes with it). Once suspended (or when the hook throws) the run deletes nothing more and
     * {@see PruneReport::$kept} counts the archives the plan would still have deleted. The prune holds no operation
     * lock: a hold placed between an answer and the delete that follows it does not save that one archive.
     * A hand-built publisher without the hook is never suspended.
     *
     * 1.44+: an archive is not deleted while an incremental that depends on it is still there, e.g. because deleting
     * that incremental failed in this run or (1.44.1+) because $filter rejects it. It is reported in
     * {@see PruneReport::$errors} as {@see self::ERROR_DEPENDENT_NOT_DELETED} and the next run retries.
     *
     * 1.44.3+: the chain named by the metadata of an archive object (`nowo-chain-id`) counts as well. An archive without
     * a sidecar, or whose sidecar names another chain or none, keeps the chain its object names. This needs a target
     * that gives the metadata back, in `list()` or in `head()`. `head()` is asked only when the policy drops something and
     * `list()` gave no metadata: for the archives without a sidecar whose key holds a backup id when a chain is to be
     * deleted (at most {@see self::MAX_BARE_CHECKS}), and, with $requireSignature, for the archives with a sidecar. When
     * it fails, no backup of a chain is deleted in that run, and a warning names the key.
     *
     * @param (callable(array<string, mixed>): bool)|null $filter only sidecars it accepts are counted and deleted
     *                                                            (e.g. one plan); one it rejects is never deleted and
     *                                                            keeps the backups it depends on (1.44.1+)
     */
    public function prune(
        BackupRemoteTargetInterface $target,
        string $prefix,
        RetentionPolicy $policy,
        string $justCreatedId,
        ?callable $filter = null,
        ?bool $requireSignature = null,
    ): PruneReport {
        $required = $requireSignature ?? ($this->signer instanceof BackupSigner && $this->signer->isRequired());
        $latest   = $this->clock->now()->getTimestamp() + self::FUTURE_SKEW_SECONDS;
        $members  = [];
        $chained  = [];
        $items    = [];
        // Flysystem gives no metadata back: asking for it would only cost requests.
        $asks                            = !$target instanceof FlysystemRemoteTarget;
        [$catalogue, $unreadable, $bare] = $this->catalogue($target, $prefix);
        $errors                          = [];
        $blind                           = false;
        // PP-D1-I1: a prefix without any chain keeps the 1.35 behaviour (an unreadable sidecar is reported and skipped);
        // with chains that archive could be a parent, so nothing is pruned in this run.
        $hasChains = false;
        foreach ($catalogue as [$sidecar]) {
            $hasChains = $hasChains || is_array($sidecar['chain'] ?? null);
        }
        foreach ($unreadable as $archiveKey => $object) {
            // PHP turns a key made only of digits into an integer.
            $archiveKey = (string) $archiveKey;
            // PP-M5: never skip silently. The archive's own metadata names its chain: that chain is kept whole; without
            // it nothing is pruned in this run (the archive could be the parent of anything).
            $errors[$archiveKey . self::SIDECAR_SUFFIX] = 'UnreadableSidecar';
            [$known, $chainId]                          = $this->chainOf($target, $archiveKey, $object);
            $this->logger?->warning('SiteBackup: remote sidecar unreadable or too large; it is kept and so is its chain.', ['bundle' => 'site_backup', 'action' => 'prune', 'key' => $archiveKey . self::SIDECAR_SUFFIX, 'chain_known' => $known]);
            if (!$known) {
                $blind = true;
                continue;
            }
            if ($chainId !== null) {
                $items[] = new RetentionItem('unreadable:' . $archiveKey, $this->clock->now(), false, $chainId);
            }
        }
        // 1.44.1+: archive key => id of the backup it depends on, for every readable sidecar: an incremental the filter
        // rejects (or one that is not trusted) needs its chain as much as any other.
        $parentOf = [];
        foreach ($catalogue as $archiveKey => [$sidecar, $object]) {
            $archiveKey = (string) $archiveKey;
            $chain      = is_array($sidecar['chain'] ?? null) ? $sidecar['chain'] : [];
            $parentId   = $chain['parent_id'] ?? null;
            if (is_string($parentId)) {
                $parentOf[$archiveKey] = $parentId;
            }
            if ($chain !== []) {
                $chained[(string) $sidecar['id']] = true;
            }
            if ($filter !== null && !$filter($sidecar)) {
                continue;
            }
            $id        = (string) $sidecar['id'];
            $createdAt = DateTimeImmutable::createFromFormat(DATE_ATOM, (string) $sidecar['created_at']);
            if ($createdAt === false || $createdAt->getTimestamp() > $latest || !$this->trusted($archiveKey, $id, $sidecar, $object, $required)) {
                // 1.36+: an untrusted member of a chain is never deleted and keeps its whole chain (fail safe).
                if ($chain !== [] && preg_match(self::ID_PATTERN, $id) === 1) {
                    $items[] = RetentionItem::fromMeta($id, $this->clock->now(), $chain, false);
                }
                continue;
            }
            $members[$archiveKey] = RetentionItem::fromMeta($id, $createdAt, $chain);
        }

        // 1.44.3+: the archive object names its chain too (`nowo-chain-id`). An archive that names another chain than its
        // sidecar does (the signature does not cover the chain block), or that has no sidecar, keeps that chain. The
        // metadata of the listing is free; head() is asked only when the answer can change what is deleted.
        $seen = ['chains' => [], 'errors' => []];
        foreach ($catalogue as $archiveKey => [$sidecar, $object]) {
            $this->compareChain($target, (string) $archiveKey, $object, $sidecar, false, $seen);
        }
        foreach ($bare as $archiveKey => $object) {
            $this->compareChain($target, (string) $archiveKey, $object, null, false, $seen);
        }
        [$plan, $keysById] = $this->planMembers($members, $items, $seen, $policy, $justCreatedId);
        if ($blind && $hasChains) {
            $this->logUnknownChain('SiteBackup: the chain of a remote archive with an unreadable sidecar is unknown; no backup is deleted in this run.', count($plan));
            $plan = [];
        }
        $unsure = false;
        if ($plan !== [] && $asks) {
            $planned    = array_fill_keys($plan, true);
            $dropsChain = array_intersect_key($chained, $planned) !== [];
            if ($required) {
                foreach ($catalogue as $archiveKey => [$sidecar, $object]) {
                    // Without a chain among them only the archives to delete have to be checked.
                    if ($dropsChain || isset($planned[(string) $sidecar['id']])) {
                        $unsure = !$this->compareChain($target, (string) $archiveKey, $object, $sidecar, true, $seen) || $unsure;
                    }
                }
            }
            $calls = 0;
            foreach ($dropsChain ? $bare : [] as $archiveKey => $object) {
                // Only a key with a backup id can be a backup of this bundle that prune() could know; other objects of a
                // shared prefix are never asked.
                if (isset($object->metadata['nowo-backup-id']) || preg_match(self::ID_IN_KEY_PATTERN, (string) $archiveKey) !== 1) {
                    continue;
                }
                if ($unsure) {
                    break;
                }
                if (++$calls > self::MAX_BARE_CHECKS) {
                    $this->logger?->warning('SiteBackup: too many remote archives without a sidecar to check.', ['bundle' => 'site_backup', 'action' => 'prune', 'checked' => self::MAX_BARE_CHECKS]);
                    $errors[$prefix] = self::ERROR_TOO_MANY_UNCHECKED;
                    $unsure          = true;
                    break;
                }
                $unsure = !$this->compareChain($target, (string) $archiveKey, $object, null, true, $seen);
            }
            $errors += $seen['errors'];
            // A backup without a chain block became a chain member: an unknown archive could be its parent, as above.
            [$plan, $keysById] = $this->planMembers($members, $items, $seen, $policy, $justCreatedId);
            if ($blind && $seen['chains'] !== []) {
                $this->logUnknownChain('SiteBackup: the chain of a remote archive with an unreadable sidecar is unknown; no backup is deleted in this run.', count($plan));
                $plan = [];
            }
            if ($unsure) {
                // One archive could not be checked: it may belong to any chain. No other backup can depend on a backup
                // without a chain, so only those are deleted.
                $before = count($plan);
                $plan   = array_values(array_filter($plan, static fn (string $id): bool => !isset($chained[$id])));
                $this->logUnknownChain('SiteBackup: the chain of a remote archive is unknown; no backup of a chain is deleted in this run.', $before - count($plan));
            }
        }

        $deleted = [];
        // Archive key => id of what the policy drops. With chains, newest first (like the local retention). A backup
        // published under several keys of the prefix is dropped with all its copies.
        $dropped = [];
        foreach ($hasChains ? array_reverse($plan) : $plan as $id) {
            foreach ($keysById[$id] as $key) {
                $dropped[$key] = $id;
            }
        }
        // 1.44.1+: whatever stays in the prefix keeps what it depends on, down to the full backup. The planner did this
        // for the archives it knows; here it covers the others too (rejected by the filter, not trusted).
        $staying = array_keys(array_diff_key($parentOf, $dropped));
        while ($staying !== []) {
            $parentId = $parentOf[array_pop($staying)] ?? '';
            foreach ($keysById[$parentId] ?? [] as $key) {
                if (isset($dropped[$key])) {
                    unset($dropped[$key]);
                    $errors[$key] = self::ERROR_DEPENDENT_NOT_DELETED;
                    $staying[]    = $key;
                }
            }
        }
        // Parent id => keys of the dropped incrementals still in the prefix that depend on it (empty without chains).
        $dependents = [];
        foreach (array_intersect_key($parentOf, $dropped) as $key => $parentId) {
            $dependents[$parentId][$key] = true;
        }
        $kept = 0;
        // Never a backup before the incrementals that depend on it: neither a hold nor a failed delete leaves an
        // incremental without the backup it needs.
        foreach (self::dependentsFirst($dropped, $parentOf, $dependents) as $index => $key) {
            // 1.44+: asked again before each archive: deletes go over the network, a hold may be placed meanwhile.
            if (RetentionSuspension::isSuspended($this->retentionSuspension, $this->logger, 'prune')) {
                $kept = count($dropped) - $index;
                $this->logger?->info('SiteBackup: retention suspended.', ['bundle' => 'site_backup', 'action' => 'prune', 'kept' => $kept]);
                break;
            }
            if (($dependents[$dropped[$key]] ?? []) !== []) {
                $errors[$key] = self::ERROR_DEPENDENT_NOT_DELETED;
                continue;
            }
            try {
                $target->delete($key);
                $target->delete($key . self::SIDECAR_SUFFIX);
                $deleted[] = $key;
                if (isset($parentOf[$key])) {
                    unset($dependents[$parentOf[$key]][$key]);
                }
            } catch (Throwable $e) {
                $errors[$key] = $e::class;
            }
        }

        $report = new PruneReport($deleted, $errors, $kept);
        $this->eventDispatcher?->dispatch(new RemoteBackupPrunedEvent($prefix, $report));

        return $report;
    }

    /**
     * The ids the policy drops, and the archive keys of each trusted id. An archive in $seen is not trusted.
     *
     * @param array<RetentionItem> $members archive key => trusted archive
     * @param list<RetentionItem> $items what the planner must also know (not trusted, unreadable)
     * @param array{chains: array<string>, errors: array<string, string>} $seen
     *
     * @return array{0: list<string>, 1: array<string, list<string>>}
     */
    private function planMembers(array $members, array $items, array $seen, RetentionPolicy $policy, string $justCreatedId): array
    {
        $keysById = [];
        foreach ($members as $archiveKey => $item) {
            if (isset($seen['chains'][$archiveKey]) || isset($seen['errors'][$archiveKey])) {
                // It stays, so the chain its sidecar names stays too (the chain its object names: below).
                $items[] = new RetentionItem('claimed:' . $archiveKey, $this->clock->now(), false, $item->chainId, $item->parentId);
                continue;
            }
            $keysById[$item->id][] = (string) $archiveKey;
            $items[]               = $item;
        }
        foreach ($seen['chains'] as $archiveKey => $chainId) {
            $items[] = new RetentionItem('unconfirmed:' . $archiveKey, $this->clock->now(), false, $chainId);
        }

        return [RetentionPlanner::plan($items, $policy, $justCreatedId, $this->clock->now()), $keysById];
    }

    private function logUnknownChain(string $message, int $notDeleted): void
    {
        if ($notDeleted > 0) {
            $this->logger?->warning($message, ['bundle' => 'site_backup', 'action' => 'prune', 'not_deleted' => $notDeleted]);
        }
    }

    /**
     * Compares the chain in the metadata of an archive object with its sidecar and records a difference in $seen, or the
     * failure to read the metadata.
     *
     * @param array<string, mixed>|null $sidecar null = the archive has none
     * @param bool $ask false = only the metadata of the listing
     * @param array{chains: array<string>, errors: array<string, string>} $seen archive key => chain of the object; archive key => exception class
     *
     * @param-out array{chains: array<string>, errors: array<string, string>} $seen
     *
     * @return bool false when the metadata could not be read
     */
    private function compareChain(BackupRemoteTargetInterface $target, string $archiveKey, RemoteObject $object, ?array $sidecar, bool $ask, array &$seen): bool
    {
        if (isset($seen['chains'][$archiveKey]) || isset($seen['errors'][$archiveKey])) {
            return !isset($seen['errors'][$archiveKey]);
        }
        [, $chainId, $failure] = $this->chainOf($target, $archiveKey, $object, $ask);
        if ($failure !== null) {
            $seen['errors'][$archiveKey] = $failure;
            $this->logger?->warning('SiteBackup: the metadata of a remote archive cannot be read.', ['bundle' => 'site_backup', 'action' => 'prune', 'key' => $archiveKey, 'exception_class' => $failure]);

            return false;
        }
        $named = is_array($sidecar['chain'] ?? null) ? ($sidecar['chain']['chain_id'] ?? null) : null;
        if ($chainId !== null && $chainId !== $named) {
            $seen['chains'][$archiveKey] = $chainId;
            $message                     = $sidecar === null
                ? 'SiteBackup: remote archive of a chain without a sidecar; it is kept and so is its chain.'
                : 'SiteBackup: a remote sidecar does not name the chain of its archive; the archive is kept and so is its chain.';
            $this->logger?->warning($message, ['bundle' => 'site_backup', 'action' => 'prune', 'key' => $archiveKey]);
        }

        return true;
    }

    /**
     * The dropped archives in the given order, except that every archive comes after those that depend on it: a parent
     * can carry the same second as its incremental, or a later one (clock skew). Members of a parent cycle come last.
     *
     * @param array<string, string> $dropped archive key => backup id
     * @param array<string, string> $parentOf archive key => id of the backup it depends on
     * @param array<string, array<string, true>> $dependents backup id => keys of the dropped archives that depend on it
     *
     * @return list<string> archive keys
     */
    private static function dependentsFirst(array $dropped, array $parentOf, array $dependents): array
    {
        $ordered = [];
        $waiting = [];
        foreach ($dropped as $key => $id) {
            $waiting[$id][] = $key;
            $candidates     = [$id];
            while ($candidates !== []) {
                $candidate = array_pop($candidates);
                if (($dependents[$candidate] ?? []) !== []) {
                    continue;
                }
                foreach ($waiting[$candidate] ?? [] as $ready) {
                    $ordered[] = $ready;
                    if (isset($parentOf[$ready])) {
                        unset($dependents[$parentOf[$ready]][$ready]);
                        $candidates[] = $parentOf[$ready];
                    }
                }
                unset($waiting[$candidate]);
            }
        }

        return array_merge($ordered, ...array_values($waiting));
    }

    /**
     * Archives under $prefix without a sidecar, older than $olderThanSeconds: half-finished uploads of killed
     * workers. Never counted by retention; the host may delete them.
     *
     * @return list<RemoteObject>
     */
    public function orphans(BackupRemoteTargetInterface $target, string $prefix, int $olderThanSeconds = 86400): array
    {
        $objects = [];
        foreach ($this->listSafely($target, $prefix) as $object) {
            $objects[$object->key] = $object;
        }

        // PP-L11: an archive that a chain member names as its parent, or that carries chain metadata, is never an orphan
        // to delete: removing it would break the chain.
        $parents = [];
        foreach ($this->catalogue($target, $prefix)[0] as [$sidecar]) {
            $parent = is_array($sidecar['chain'] ?? null) ? ($sidecar['chain']['parent_id'] ?? null) : null;
            if (is_string($parent) && preg_match(self::ID_PATTERN, $parent) === 1) {
                $parents[] = $parent;
            }
        }

        $limit   = $this->clock->now()->getTimestamp() - $olderThanSeconds;
        $orphans = [];
        foreach ($objects as $key => $object) {
            $key = (string) $key;
            if (str_ends_with($key, self::SIDECAR_SUFFIX) || isset($objects[$key . self::SIDECAR_SUFFIX]) || isset($object->metadata[self::CHAIN_METADATA])) {
                continue;
            }
            foreach ($parents as $parent) {
                if (str_contains($key, $parent)) {
                    continue 2;
                }
            }
            if ($object->lastModified->getTimestamp() <= $limit) {
                $orphans[] = $object;
            }
        }

        return $orphans;
    }

    /**
     * The remote sidecar of an artifact: no secrets, no local paths.
     *
     * @return array<string, mixed>
     */
    public function sidecar(BackupArtifact $artifact): array
    {
        $meta = $artifact->getMeta();

        return [
            'id'                => $artifact->getId(),
            'created_at'        => $artifact->getCreatedAt()->format(DATE_ATOM),
            'format'            => $artifact->getFormat()->value,
            'encrypted'         => $artifact->isEncrypted(),
            'encryption'        => is_string($meta['encryption'] ?? null) ? $meta['encryption'] : null,
            'key_id'            => is_string($meta['key_id'] ?? null) ? $meta['key_id'] : null,
            'content'           => $artifact->getContent(),
            'compression_level' => is_int($meta['compression_level'] ?? null) ? $meta['compression_level'] : null,
            'size'              => $artifact->getSizeBytes(),
            'sha256'            => $artifact->getArchiveSha256(),
            'plaintext_sha256'  => $artifact->getPlaintextSha256(),
            'table_rules'       => $artifact->getTableRules(),
            'warnings'          => $artifact->getWarnings(),
            'bundle_version'    => is_string($meta['bundle_version'] ?? null) ? $meta['bundle_version'] : null,
            'manifest_version'  => is_int($meta['manifest_version'] ?? null) ? $meta['manifest_version'] : 1,
            'label'             => $artifact->getLabel(),
            'created_by'        => $artifact->getCreatedBy(),
            'extra_meta'        => is_array($meta['extra'] ?? null) ? $meta['extra'] : [],
            'checksums_sha256'  => BackupSigner::checksumsDigest($artifact->getChecksums()),
            'signature'         => is_string($meta['signature'] ?? null) ? $meta['signature'] : null,
            'signing_key_id'    => is_string($meta['signing_key_id'] ?? null) ? $meta['signing_key_id'] : null,
        ] + $this->chainSidecar($meta);
    }

    /**
     * 1.36+: the `chain` block of a chain backup's remote sidecar (absent for other backups): what retention needs to
     * prune whole chains, and what {@see IncrementalOptions::fromParentMeta()} needs to build the next incremental when
     * the local copy is gone.
     *
     * @param array<string, mixed> $meta
     *
     * @return array{chain?: array<string, mixed>}
     */
    private function chainSidecar(array $meta): array
    {
        if (!is_string($meta['chain_id'] ?? null) || !is_string($meta['type'] ?? null)) {
            return [];
        }
        $chain = [];
        foreach (IncrementalOptions::SIDECAR_KEYS as $key) {
            if (array_key_exists($key, $meta)) {
                $chain[$key] = $meta[$key];
            }
        }
        if (is_array($meta['file_manifest'] ?? null)) {
            // PP-M5: the manifest itself stays in the archive (MANIFEST.json); the sidecar stays small.
            $chain['file_manifest_entries'] = count(is_array($meta['file_manifest']['entries'] ?? null) ? $meta['file_manifest']['entries'] : []);
            $chain['file_manifest_bytes']   = strlen((string) json_encode($meta['file_manifest']));
        }

        return ['chain' => $chain];
    }

    /**
     * @throws RemoteTargetException
     */
    public static function assertKey(string $prefix, string $key): void
    {
        foreach (['prefix' => $prefix, 'key' => $key] as $name => $value) {
            if (strlen($value) > 1024 || str_starts_with($value, '/') || str_contains('/' . $value . '/', '/../') || str_contains('/' . $value . '/', '/./') || preg_match('/[\x00-\x1F\x7F\\\\]/', $value) === 1) {
                throw new RemoteTargetException(sprintf('Invalid remote %s.', $name));
            }
        }
        if ($prefix !== '' && !str_ends_with($prefix, '/')) {
            throw new RemoteTargetException('The remote prefix must be empty or end with "/".');
        }
        if ($key === $prefix || !str_starts_with($key, $prefix) || str_ends_with($key, '/') || str_ends_with($key, self::SIDECAR_SUFFIX)) {
            throw new RemoteTargetException('The remote key must name a file under the prefix.');
        }
    }

    /**
     * @param array<string, string> $extra
     *
     * @return array<string, string>
     */
    private function metadata(BackupArtifact $artifact, array $extra): array
    {
        $metadata = [
            'nowo-backup-id'      => $artifact->getId(),
            'nowo-sha256'         => $artifact->getArchiveSha256(),
            'nowo-size'           => (string) $artifact->getSizeBytes(),
            'nowo-format'         => $artifact->getFormat()->value,
            'nowo-encrypted'      => $artifact->isEncrypted() ? '1' : '0',
            'nowo-content'        => $artifact->getContent(),
            'nowo-bundle-version' => (string) ($artifact->getMeta()['bundle_version'] ?? 'unknown'),
        ];
        $keyId = $artifact->getMeta()['key_id'] ?? null;
        if (is_string($keyId) && $keyId !== '') {
            $metadata['nowo-key-id'] = $keyId;
        }
        // 1.36+: chain members name their chain on the object itself (prune / orphans without a readable sidecar).
        $chainId = $artifact->getMeta()['chain_id'] ?? null;
        if (is_string($chainId) && preg_match('/^[A-Za-z0-9._-]{1,128}$/', $chainId) === 1) {
            $metadata[self::CHAIN_METADATA] = $chainId;
        }

        foreach ($extra as $name => $value) {
            if (!is_string($name) || preg_match('/^[a-z0-9-]{1,64}$/', $name) !== 1 || str_starts_with($name, self::META_PREFIX)) {
                throw new RemoteTargetException('Extra metadata keys must match [a-z0-9-]{1,64} and must not start with "nowo-".');
            }
            if (!is_string($value) || preg_match('/^[\x20-\x7E]{0,512}$/', $value) !== 1) {
                throw new RemoteTargetException(sprintf('Extra metadata "%s" must be printable ASCII (≤ 512 chars).', $name));
            }
            $metadata[$name] = $value;
        }

        return $metadata;
    }

    private function verify(BackupArtifact $artifact, BackupRemoteTargetInterface $target, string $key, VerifyMode $mode): RemoteObject
    {
        try {
            $stored = $target->head($key);
        } catch (Throwable $e) {
            throw $this->wrap('head', $e);
        }

        if (!$stored instanceof RemoteObject || $stored->sizeBytes !== $artifact->getSizeBytes()) {
            throw new RemoteTargetException('Upload verification failed: size mismatch or object missing.', 1);
        }

        $sha = $stored->metadata['nowo-sha256'] ?? null;
        if ($mode === VerifyMode::SizeAndMetadata && is_string($sha) && $sha !== $artifact->getArchiveSha256()) {
            throw new RemoteTargetException('Upload verification failed: sha256 metadata mismatch.', 1);
        }

        if ($mode === VerifyMode::FullRehash && $this->remoteSha256($target, $key) !== $artifact->getArchiveSha256()) {
            throw new RemoteTargetException('Upload verification failed: the stored bytes differ.', 1);
        }

        return $stored;
    }

    private function remoteSha256(BackupRemoteTargetInterface $target, string $key): string
    {
        try {
            $stream = $target->openRead($key);
        } catch (Throwable $e) {
            throw $this->wrap('read', $e);
        }

        try {
            $context = hash_init('sha256');
            foreach ($this->chunks($stream, self::CHUNK_BYTES) as $chunk) {
                hash_update($context, $chunk);
            }

            return hash_final($context);
        } catch (RemoteTargetException $e) {
            throw new RemoteTargetException('Upload verification could not finish; the stored copy was kept without a sidecar. ' . $e->getMessage(), self::NOT_CHECKED, $e);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * EO-L3: a sidecar is only trusted for the archive object it sits next to.
     *
     * @param array<string, mixed> $sidecar
     */
    private function trusted(string $archiveKey, string $id, array $sidecar, RemoteObject $object, bool $requireSignature): bool
    {
        if (preg_match(self::ID_PATTERN, $id) !== 1 || !str_contains($archiveKey, $id)) {
            return false;
        }
        $metaId = $object->metadata['nowo-backup-id'] ?? null;
        if (is_string($metaId) && $metaId !== $id) {
            return false;
        }
        if (!is_int($sidecar['size'] ?? null) || $sidecar['size'] !== $object->sizeBytes) {
            return false;
        }
        $metaSha = $object->metadata['nowo-sha256'] ?? null;
        if (is_string($metaSha) && $metaSha !== ($sidecar['sha256'] ?? null)) {
            return false;
        }
        if (!$requireSignature) {
            return true;
        }
        $signature = $sidecar['signature'] ?? null;

        return $this->signer instanceof BackupSigner && is_string($signature)
            && $this->signer->verify(BackupSigner::fieldsFromSidecar($sidecar), $signature, (string) ($sidecar['signing_key_id'] ?? ''));
    }

    /**
     * The archives under $prefix by the state of their sidecar. A key made only of digits is an integer in these arrays.
     *
     * @return array{0: array<array{0: array<string, mixed>, 1: RemoteObject}>, 1: array<RemoteObject>, 2: array<RemoteObject>} archive key => [readable sidecar, object]; archive key => object for the unreadable ones; the same for the objects without a sidecar
     */
    private function catalogue(BackupRemoteTargetInterface $target, string $prefix): array
    {
        $keys = [];
        foreach ($this->listSafely($target, $prefix) as $object) {
            $keys[$object->key] = $object;
        }

        $catalogue  = [];
        $unreadable = [];
        $bare       = [];
        foreach ($keys as $key => $object) {
            $key = (string) $key;
            if (!str_ends_with($key, self::SIDECAR_SUFFIX)) {
                if (!isset($keys[$key . self::SIDECAR_SUFFIX])) {
                    $bare[$key] = $object;
                }
                continue;
            }
            $archiveKey = substr($key, 0, -strlen(self::SIDECAR_SUFFIX));
            if (!isset($keys[$archiveKey])) {
                continue;
            }
            $sidecar = $this->readSidecar($target, $key);
            if ($sidecar !== null) {
                $catalogue[$archiveKey] = [$sidecar, $keys[$archiveKey]];
            } else {
                $unreadable[$archiveKey] = $keys[$archiveKey];
            }
        }

        return [$catalogue, $unreadable, $bare];
    }

    /**
     * What an archive object's metadata says about its chain (listing first, then head): [known, chain id, failure].
     * Known = the object carries the bundle's metadata (`nowo-backup-id`): without `nowo-chain-id` it is not a chain
     * member. Failure = class of the exception that head threw.
     *
     * @param bool $ask false = only the metadata of the listing
     *
     * @return array{0: bool, 1: ?string, 2: ?class-string<Throwable>}
     */
    private function chainOf(BackupRemoteTargetInterface $target, string $archiveKey, RemoteObject $object, bool $ask = true): array
    {
        $metadata = $object->metadata;
        if ($ask && !isset($metadata['nowo-backup-id'])) {
            try {
                $metadata = $target->head($archiveKey)->metadata ?? [];
            } catch (Throwable $e) {
                return [false, null, $e::class];
            }
        }
        if (!isset($metadata['nowo-backup-id'])) {
            return [false, null, null];
        }
        $chainId = $metadata[self::CHAIN_METADATA] ?? null;

        return [true, is_string($chainId) && $chainId !== '' ? $chainId : null, null];
    }

    /**
     * The stream in chunks until it ends; a stream that fails or stays silent for {@see self::IDLE_READ_SECONDS} throws.
     * A read timeout of the connection only counts as silence.
     *
     * @param resource $stream
     * @param positive-int $length
     *
     * @throws RemoteTargetException
     *
     * @return iterable<string>
     */
    private function chunks($stream, int $length): iterable
    {
        $last = $this->clock->now()->getTimestamp();
        while (!feof($stream)) {
            $chunk = RemoteStream::read($stream, $length, $this->clock);
            $now   = $this->clock->now()->getTimestamp();
            if ($chunk !== '') {
                $last = $now;
                yield $chunk;
            } elseif ($now - $last > self::IDLE_READ_SECONDS) {
                throw new RemoteTargetException('The remote read stalled.');
            }
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readSidecar(BackupRemoteTargetInterface $target, string $key): ?array
    {
        try {
            $stream = $target->openRead($key);
            // EO-I10: network streams return short reads; read up to the cap in a loop.
            $raw = '';
            try {
                foreach ($this->chunks($stream, self::SIDECAR_MAX_BYTES + 1) as $chunk) {
                    $raw .= $chunk;
                    if (strlen($raw) > self::SIDECAR_MAX_BYTES) {
                        break;
                    }
                }
            } finally {
                fclose($stream);
            }
            if (strlen($raw) > self::SIDECAR_MAX_BYTES) {
                return null;
            }
            $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }

        if (!is_array($data) || !is_string($data['id'] ?? null) || !is_string($data['created_at'] ?? null)) {
            return null;
        }
        // 1.44.3+: with a chain block of a wrong type nobody could see what the archive depends on.
        $chain = $data['chain'] ?? [];
        if (!is_array($chain) || !is_string($chain['chain_id'] ?? '') || !is_string($chain['parent_id'] ?? '')) {
            return null;
        }

        /* @var array<string, mixed> $data */
        return $data;
    }

    /**
     * @return iterable<RemoteObject>
     */
    private function listSafely(BackupRemoteTargetInterface $target, string $prefix): iterable
    {
        if ($prefix !== '') {
            self::assertKey($prefix, $prefix . 'x');
        }

        try {
            foreach ($target->list($prefix) as $object) {
                if (str_starts_with($object->key, $prefix)) {
                    yield $object;
                }
            }
        } catch (Throwable $e) {
            throw $this->wrap('list', $e);
        }
    }

    private function deleteQuietly(BackupRemoteTargetInterface $target, string $key): void
    {
        try {
            $target->delete($key);
        } catch (Throwable) {
            // Best effort: the orphan scan reports what is left.
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function encode(array $data): string
    {
        try {
            return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $e) {
            throw new RemoteTargetException('Unable to encode the sidecar.', 0, $e);
        }
    }

    /**
     * @return array{stream: resource, size: int}
     */
    private function openMemory(string $data): array
    {
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw new RemoteTargetException('Unable to open a temporary stream.');
        }
        fwrite($stream, $data);
        rewind($stream);

        return ['stream' => $stream, 'size' => strlen($data)];
    }

    private function wrap(string $operation, Throwable $e): RemoteTargetException
    {
        if ($e instanceof RemoteTargetException) {
            return $e;
        }

        // Not chained: a host client's message or trace may hold signed URLs or headers.
        return new RemoteTargetException(sprintf('Remote %s failed (%s): %s', $operation, $e::class, mb_substr(SecretRedactor::redact($e->getMessage()), 0, 300)));
    }
}
