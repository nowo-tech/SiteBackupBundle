# Feature Specification: Drill statistics of the dump snapshot

**Feature Branch**: `feat/1.42.0-drill-snapshot-stats`  
**Created**: 2026-12-13  
**Status**: Implemented (Unreleased, planned 1.42.0)  
**Input**: Beacon/DEVOPS after the first production remote restore drill (run 118): 104 MB, 182 s, signature verified, escrow used, 439 tables restored, 431 identical, 8 "mismatches", all hot telemetry tables written during the ~100 s backup (row deltas: `http_log_entry`, `messenger_processed_messages`, `scheduled_task_run`, `perf_transaction`; checksum only: `daily_project_stat`, `http_log_daily`, `scheduled_task`, `uptime_monitor`). The drill exited 1 although the archive restored fine: `table_stats` are read outside the dump's `--single-transaction` snapshot.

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
