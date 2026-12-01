# Feature Specification: Remote restore drill

**Feature Branch**: `feat/1.41.0-remote-drill`  
**Created**: 2026-12-01  
**Status**: Implemented (Unreleased, planned 1.41.0)  
**Input**: Beacon request 2026-12-01 (DEVOPS postponed the production restore drill). `nowo:site-backup:drill <id>` only sees archives in `storage_dir`. Production plans store encrypted archives on a remote target, and the archive password is in a key escrow. The host exposes "Drill this run" on a run row, and Beacon builds the UI and the approval step.

**Related docs**: [`docs/USAGE.md`](../../docs/USAGE.md#remote-restore-drill-141), [`docs/CONFIGURATION.md`](../../docs/CONFIGURATION.md), [`docs/SECURITY.md`](../../docs/SECURITY.md#threat-model), [`docs/CONCURRENCY.md`](../../docs/CONCURRENCY.md), [`docs/UPGRADING.md`](../../docs/UPGRADING.md#unreleased)

---

## User Scenarios & Testing

### User Story 1: An owner drills a production run from the host (Priority: P1)

An operator clicks "Drill this run". The owner approves it, and the host issues a single-use token for that run and operator. The host calls `RemoteRestoreDrillInterface::drill()` with the token. The bundle fetches the archive, reads the escrowed password, restores the dump into a throwaway schema, compares the table statistics and cleans up. The run row shows the report.

**Independent Test**: `tests/Unit/Engine/RemoteDrillTest::testEscrowNeedsAValidApprovalAndIsWiped`, `tests/Integration/Kernel/DddHostKernelTest::testDddHostWiring`.

1. **Given** a valid approval, **Then** the escrow is read once, the drill passes and the password is wiped.
2. **Given** an approval for another run or operator, an expired one, one issued in the future or one that lives longer than `approval_max_ttl`, **Then** the escrow is never read.

### User Story 2: An operator drills from the console (Priority: P1)

1. `nowo:site-backup:drill <backup id> --remote [--password-stdin]` drills a bundle backup id under `backup.drill.remote.prefix`.
2. `--run <run id> --tenant … --escrow` reads the approval token from stdin.
3. The exit codes and the JSON report are those of the local drill.

**Independent Test**: `RemoteDrillTest::testCommand`.

### User Story 3: Nothing unsafe happens by default (Priority: P1)

1. **Given** no host ports, **Then** run ids and tenants are refused, every token is refused and the escrow is refused.

**Independent Test**: `RemoteDrillTest::testDefaultsFailClosed`, `testConfiguredResolver`, `EngineWiringTest::testRemoteDrillWiringAndLimits`.

## Requirements

- **FR-001**: A public application API, `Drill\Remote\RemoteRestoreDrillInterface::drill(RemoteDrillRequest, ?ArchivePassword, ?string $approvalToken, ?callable $tick): RemoteDrillReport`. The CLI has the options `--remote`, `--run`, `--tenant`, `--operator` and `--escrow`. The exit codes (0 / 1 / 2) and the JSON report are those of the local drill.
- **FR-002** (scoping): The `RemoteDrillSourceResolverInterface` port authorises the operator and locates the archive. The bundle refuses an answer whose tenant, run or backup id differs from the request, and a key outside its prefix. The default serves bundle backup ids only, with no runs and no tenants.
- **FR-003** (approval, fail closed): The escrow (`ArchivePasswordEscrowInterface`) is read only after `DrillApprovalGateInterface::consume()` accepted a single-use token. The bundle checks the approval again: the subject, the operator, the expiry, the issue date and the lifetime (`approval_max_ttl`). The defaults refuse. A password and a token together are refused.
- **FR-004** (secrets): The password never appears in argv, env, process titles, temporary files, exceptions, logs, events or the JSON report. `--password-env` is refused for remote drills, and `--password-stdin` is never echoed. An escrowed password is wiped in `finally`.
- **FR-005** (temporary files and integrity):
  - The download goes into a private `0700` directory, into a `0600` file created exclusively.
  - The size limit and a check for 3 × the archive size of free disk space run before the download. The download has a deadline and a stream timeout.
  - The size and SHA-256 recorded in the sidecar, and the object metadata, are checked before decryption. The signature is checked when signing is required.
  - Extraction uses the import guards.
  - Everything is removed on every exit path. Owner-tagged directories are left for `cleanup` after a crash.
- **FR-006** (concurrency, REQ-RUNTIME-003):
  - One drill per run. The lock `<backup.lock.key>.drill.<hash>` is taken before the token is consumed, and refreshed on each heartbeat.
  - No state is kept on services, so the drill is worker-mode safe.
- **FR-007** (audit): The bundle dispatches the events `RemoteDrillRequested`, `RemoteDrillApproved`, `RemoteDrillStarted`, `RemoteDrillFinished` and `RemoteDrillFailed`. They carry ids only, and a failure carries a redacted message.
- **FR-008** (EO-R1): A remote archive is drilled on `backup.drill.database_url`. It can be drilled on the live account only when a configured key verified its signature.
- **FR-009** (REQ-RUNTIME-004): The new settings `backup.drill.remote.*` are env-only security limits, declared in `SiteBackupSettings` and in the CONFIGURATION table.

## Success Criteria

- Every changed line is covered, and the gate stays at or above 99 %.
- PHPStan, Rector, PHP-CS-Fixer and Igor are clean.
- No BC break: the command keeps its arguments, and its new constructor argument is optional.
