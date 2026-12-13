# Coverage policy (REQ-TEST-003)

## Table of contents

- [Threshold](#threshold)
- [Measured coverage](#measured-coverage)
- [Justified residual branches](#justified-residual-branches)
- [README](#readme)

## Threshold

- **PHP line coverage gate:** **≥ 99%** of includable `src/` (`make coverage-check`).
- Prefer **100%**; residual lines are OS/environment defensive branches that are not reproducible under the Docker QA image (process runs as root; `exec`/`tar` always available).

## Measured coverage

Run `make test-coverage` and read the summary from `coverage-php.txt` / Clover `coverage.xml`.

1.42.0 branch head (local `make coverage-check`, 2026-12-13): **99.14%** Lines (11734/11836) with 2105 PHPUnit tests. Last CI Code Coverage job on a tag (v1.41.1, 2026-12-01): 99.18% (11434/11529, 2076 tests).

## Justified residual branches

These paths remain hard to exercise without breaking the host or mocking PHP internals:

| Area | Why excluded from the 100% ambition |
| --- | --- |
| Unreadable include directories in `BackupArchiver` | Docker QA runs as root; `chmod 000` does not deny read |
| Defensive I/O failures in progress/history storages | `tempnam` / `file_put_contents` / `rename` / `file()` OS failures |
| `RequirementsStep` when `tar`/`exec` missing | Image always has `tar` and `exec` enabled |
| Dead `delete()` false after pre-check in `SiteBackupManager` | Preceding guard throws before the false return |

Do **not** add broad `@codeCoverageIgnore` on business logic. Expand tests when a residual becomes reproducible.

## README

The Tests and coverage section must match this measured percentage (not a stale 100% badge claim).
