# Feature Specification: Drill statistics of the dump snapshot

**Feature Branch**: `feat/1.42.0-drill-snapshot-stats`  
**Created**: 2026-12-13  
**Status**: Implemented (Unreleased, planned 1.42.0)  
**Input**: the host application/DEVOPS after the first production remote restore drill (run 118): 104 MB, 182 s, signature verified, escrow used, 439 tables restored, 431 identical, 8 "mismatches", all hot telemetry tables written during the ~100 s backup (row deltas: `http_log_entry`, `messenger_processed_messages`, `scheduled_task_run`, `perf_transaction`; checksum only: `daily_project_stat`, `http_log_daily`, `scheduled_task`, `uptime_monitor`). The drill exited 1 although the archive restored fine: `table_stats` are read outside the dump's `--single-transaction` snapshot.

**Related docs**: [`docs/USAGE.md`](../../docs/USAGE.md#statistics-of-the-dump-snapshot-142), [`docs/CONFIGURATION.md`](../../docs/CONFIGURATION.md), [`docs/UPGRADING.md`](../../docs/UPGRADING.md#to-1420)

---

## User Scenarios & Testing

### User Story 1: A clean drill of a busy database exits 0 (Priority: P1)

DEVOPS drills a production run whose backup was taken while logs, queues and telemetry kept being written. The drill compares the restored schema with the dump's own snapshot and passes.

**Independent Test**: `tests/Integration/RealClient/RealSnapshotStatsTest` (MySQL 8.4 + mysqldump, MariaDB 11.8 + mariadb-dump, a writer running during the backup), `tests/Unit/Engine/DrillSnapshotStatsTest::testBackupRecordsSnapshotStatisticsWithConcurrentWrites`.

1. **Given** rows inserted and rows updated during the backup, **Then** those tables are listed in `written_during_backup`, their rows are compared with the dump, their checksum is not, and the drill exits 0.
2. **Given** an incomplete import, or a table nobody wrote whose checksum differs, **Then** the drill still fails.

### User Story 2: Older archives can be drilled (Priority: P2)

**Independent Test**: `DrillSnapshotStatsTest::testToleratedTablesAndOldArchives`, `testCommandProgressOnStderrAndWarnings`.

1. **Given** an archive without snapshot statistics, **Then** it is compared as in 1.41.
2. **Given** `backup.drill.tolerate_tables` / `--tolerate-table` patterns, **Then** the differences of matching tables are reported in `tolerated` and as warnings, and do not fail the drill.

### User Story 3: Progress without polluting the JSON (Priority: P2)

1. **Given** `--json`, **Then** stdout holds the JSON report only and stderr shows download, verify, decrypt, import N/M tables and compare.

**Independent Test**: `DrillSnapshotStatsTest::testRemoteDrillReportsEveryPhase`, `testCommandProgressOnStderrAndWarnings`, `testProgressPrinterThrottlesAndFormats`.

## Requirements

- **FR-001**: With `recordTableStats`, the archiver reads the statistics before and after the dump and counts each table's rows in the dump file (`DumpRowCounter`); it stores `table_stats_snapshot` {version 1, rows, unstable, dump_differs} next to the unchanged `table_stats`. A table nobody wrote (same statistics before and after) keeps its live row count even when the dump counts others, with a backup warning (ZJD-M1).
- **FR-002**: The drill (`SnapshotTableStats::expected()`) compares the tables written during the backup with the dump's row count (no checksum) and every other table with the live statistics (rows and checksum). Missing or malformed snapshot statistics fall back to the 1.41 comparison (BC).
- **FR-003**: A dump that cannot be read (unknown INSERT form, truncated statement, `NO_BACKSLASH_ESCAPES`, a table of the statistics missing from it) keeps the 1.41 statistics, with a backup warning. A lock-wait timeout before the dump only drops the snapshot statistics.
- **FR-004**: `backup.drill.tolerate_tables` (env-only list), `--tolerate-table`, `RemoteDrillRequest::$tolerateTables`: validated `fnmatch()` patterns, wildcards-only refused; matching differences go to `tolerated`, never a table missing from the restore (ZJD-L1).
- **FR-005**: `DrillProgressInterface` passed as `$tick`; the console prints progress on stderr with `--json` or `-v`.
- **FR-006** (REQ-RUNTIME-003): no state between calls; concurrent writes during the backup are covered by a real-engine test.
- **FR-007**: MySQL / MariaDB only; the bundle dumps no PostgreSQL or SQLite (documented).
- **FR-008** (docs + import): drill imports strip `DEFINER=` clauses and `SET @@SESSION.SQL_LOG_BIN` lines, so the drill account needs only `ALL` on its prefix (never `SET_ANY_DEFINER`, audit ZJD-M2); its DSN names a permanent home database.
- **FR-009** (1.43, the host application/DEVOPS; audit ZJJ-1, ZJJ-4, ZJJ-7): `backup.drill.skip_binlog` (env-only, default `false`) starts every drill session (create, import, drop) with `SET SESSION sql_log_bin = 0`; the drill account needs `SESSION_VARIABLES_ADMIN` (ERROR 1227 names it). Refused on MariaDB servers (one probe: version, `@@version_comment`, Aria engine; it would need `BINLOG ADMIN`; ZJJ-14), for imported archives (`imported_from`) and for remote archives whose signature is not verified (ZJJ-13, `RemoteDrillTest::testSkipBinlogNeedsAVerifiedSignature`); without a verification key every remote drill is refused before the token, the escrow and the schema (ZJJ-18, `BackupArchiver::canVerifySignatures()`, `RemoteDrillTest::testSkipBinlogWithoutAVerificationKeyFailsBeforeTheTokenIsSpent`). `SQL_LOG_BIN` lines are always dropped. Tests: `tests/Unit/Database/DrillDumpFilterTest`, `tests/Integration/RealClient/RealDrillBinlogTest` (MySQL 8.4 with GTIDs, `gtid_executed` unchanged; MariaDB refused), `DrillStatsAndUrlTest::testSkipBinlogRefusesImportedArchives`.
- **FR-010** (1.43; audit ZJJ-3, ZJJ-5): outside `DELIMITER ;;` … `DELIMITER ;` blocks, drill imports drop `SET @@GLOBAL.GTID_PURGED`, `SET GLOBAL gtid_slave_pos`, `CHANGE MASTER|REPLICATION SOURCE TO` (multi-line) and `SQL_LOG_BIN` lines; bodies are kept byte for byte. `DrillDumpFilter::SED_SCRIPT` and its PHP twin agree on real mysqldump 9.7 / 8.4 and mariadb-dump 11.8 output (busybox and GNU sed).
- **FR-011** (1.43; audit ZJJ-2, ZJJ-6): `DrillStatementScanner` refuses, before the import, binary log, GTID, replication, dynamic SQL, `sql_mode` and client-command statements anywhere in what the client receives (versioned comments and bodies included, row data and comments excluded); drill imports start with `SET NAMES utf8mb4` and without `NO_BACKSLASH_ESCAPES` / `ANSI_QUOTES`, and only allow-listed `sql_mode` values (ZJJ-11) and client character sets (ZJJ-12) may be set. ZJJ-16: a statement touching `sql_mode`, `character_set_client`, `NAMES` / `CHARSET` or a saved variable must have an exact dump form (saved names written only as `@saved = @@its_variable`, restored only after that save, state held by the caller); quoted or non-ASCII user variable names are refused. ZJJ-19: a statement cut at 4 KiB that names a guarded setting before the cut is refused at its end (sticky flag), the kept end is flattened, and `SET` statements over 4 KiB are refused; ZJJ-20: saves inside routine bodies are recorded (documented in `docs/SECURITY.md`). ZJJ-21/22: versioned comments must be self-contained (no `/*` or `*/` inside their literals) and closed in their statement; optimizer hints, backslashes in quoted names, `--` before a control character, NUL bytes, mid-line `delimiter` and dollar quotes are refused (divergence table in `docs/SECURITY.md`). Documented in `docs/SECURITY.md`. Tests: `tests/Unit/Database/DrillStatementScannerTest` (the auditor's proofs of concept).
