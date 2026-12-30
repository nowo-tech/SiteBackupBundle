# Remote targets (1.29+)

The bundle ships the interface and the upload / verify / retention logic; the host ships the storage client.

## Table of contents

- [Implement `BackupRemoteTargetInterface`](#implement-backupremotetargetinterface)
- [Flysystem](#flysystem)
- [Signatures (optional)](#signatures-optional)
- [Publish, verify, prune](#publish-verify-prune)
- [Suspended retention (1.44+)](#suspended-retention-144)
- [Remote restore drill (1.41+)](#remote-restore-drill-141)

## Implement `BackupRemoteTargetInterface`

```php
final class S3BackupTarget implements BackupRemoteTargetInterface
{
    public function upload($stream, string $key, int $sizeBytes, array $metadata): RemoteObject { /* multipart from the stream */ }
    public function head(string $key): ?RemoteObject { /* size + x-amz-meta-* */ }
    public function list(string $prefix): iterable { /* paged ListObjectsV2, keys under $prefix only */ }
    public function delete(string $key): void { /* idempotent */ }
    public function openRead(string $key) { /* readable stream */ }
}
```

Obligations: stream (never read a whole archive into memory; parts ≥ 8 MiB; abort a failed multipart); `upload()`
stores everything or throws; `list()` stays under the prefix; exceptions carry no credentials or signed URLs (the
bundle redacts them again and never chains them). `InMemoryRemoteTarget` is a reference implementation for tests.

## Flysystem

With league/flysystem 3 installed, point `nowo_site_backup.backup.remote.flysystem_storage` at a
`League\Flysystem\FilesystemOperator` service: `FlysystemRemoteTarget` is registered and aliased to
`BackupRemoteTargetInterface`. Flysystem cannot read object metadata back, so the `.backup.json` sidecar carries the
checksum (`VerifyMode::SizeAndMetadata` falls back to the size; use `FullRehash` for periodic checks).

## Signatures (optional)

With `backup.signing.secret_key` set (base64 Ed25519 seed from `nowo:site-backup:signing-keygen`, kept in the
environment), every backup is signed and the sidecars carry `signature` / `signing_key_id`. Verifiers list the public
keys in `backup.signing.public_keys`; `verifyIntegrity()` and `nowo:site-backup:verify --file … --sidecar …` reject a
modified sidecar (exit code 4).

## Publish, verify, prune

```php
$stored = $publisher->publish($artifact, $target, 'backups/prod/', 'backups/prod/2026/11/nightly-….zip',
    ['beacon-run' => $runId], VerifyMode::SizeAndMetadata);
$report = $publisher->prune($target, 'backups/prod/', new RetentionPolicy(keepLast: 7), $artifact->getId());
$orphans = $publisher->orphans($target, 'backups/prod/');
```

- Metadata: `nowo-backup-id`, `nowo-sha256`, `nowo-size`, `nowo-format`, `nowo-encrypted`, `nowo-content`,
  `nowo-bundle-version`, `nowo-key-id` (when set), plus yours (`[a-z0-9-]`, not `nowo-*`).
- `<key>.backup.json` sidecar (no secrets, no local paths) is written **after** the upload is verified, so retention
  and `importArchive()` work on targets without native metadata (SFTP, local disks). A failed or mismatched upload is
  deleted best effort and gets no sidecar.
- `VerifyMode::FullRehash` downloads the object again: use it for periodic checks, not every run.
- `prune()` only considers archives with a sidecar under the prefix; it never deletes the backup just created or the
  newest one, and deletes nothing when the just-created id is not there (failed run). A delete error is reported in
  `PruneReport::$errors` and retried next time. 1.44+: the backups that archive depends on (its chain down to the full
  backup) then stay too, reported as `DependentNotDeleted`; other chains are not affected.
- `$filter` (5th argument) limits what the policy counts and deletes, for example to one plan. An archive it rejects is
  never deleted. 1.44.1+: an incremental it rejects still protects the backups it depends on, down to the full backup.
  Those stay as long as that incremental is in the prefix, and `PruneReport::$errors` lists each of them under its
  archive key as `DependentNotDeleted`. Typical case: the filter accepts the plan of the full backups, and the plan of
  the incrementals was deleted. To free the space, delete those incrementals (newest first) or let the filter accept
  them; the next run then deletes the full backup.
- `prune()` trusts a sidecar only when it is well formed, matches its object (id, size, sha256), is not dated in the
  future and, when signatures are required, carries a valid signature.
- **Without signing, prune can be steered (EO-R2).** Anyone who can write to the bucket can plant objects with
  plausible sidecars (bundle-style ids, the right sizes, recent dates). Retention counts them as backups and deletes
  your genuine ones to keep `keepLast`. **Enable `backup.signing` for every remote target that other writers (or a
  compromised credential) can reach**: then unsigned or forged sidecars are ignored. Prefer bucket policies that deny
  writes to everything but the backup job, and object lock / versioning so a deleted backup can be recovered.

## Suspended retention (1.44+)

While the host's `RetentionSuspensionInterface` answers `true`, `prune()` deletes nothing. The hook is asked before each
archive, so a hold placed while a prune runs keeps the rest; at most the archive being deleted at that moment (with its
sidecar) still goes. In a prefix with chains the newest archive is deleted first, and no archive is deleted while
an incremental that depends on it is still there: neither a hold nor a failed delete during the run leaves an
incremental without the backups it needs. 1.44.1+: this includes the incrementals `$filter` rejects. A backup kept for
one of them is in `PruneReport::$errors`, never in `kept`. See [USAGE.md](USAGE.md#suspending-the-retention-144).

The suspension does **not** cover:

- **Lifecycle or expiry rules of the bucket.** The storage applies them without asking the bundle. For a legal hold,
  suspend those rules or use the storage's object lock.
- **Your own deletes**, for example of the result of `orphans()`, which only lists objects and never asks the hook, or
  of what `RetentionPlanner::plan()` returns. Ask the hook before each of them.
- **A `RemoteBackupPublisher` built by hand** without `$retentionSuspension`: it is never suspended.

## Remote restore drill (1.41+)

`RemoteRestoreDrillInterface` / `nowo:site-backup:drill --remote|--run` read archives back through the same interface
(`head()` and `openRead()` only, never a write) and need the `.backup.json` sidecar: it carries the size and SHA-256
checked before decryption. See [USAGE.md](USAGE.md#remote-restore-drill-141).
