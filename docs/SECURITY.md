# Security

## Table of contents

- [Scope](#scope)
- [Attack surface](#attack-surface)
- [Threat model](#threat-model)
- [Setup access: default-deny (1.27+)](#setup-access-default-deny-127)
  - [Gate audience (`setup.gate`, 1.31+)](#gate-audience-setupgate-131)
- [Backups never contain secrets (1.28+)](#backups-never-contain-secrets-128)
- [Secrets & cryptography](#secrets--cryptography)
- [Production secrets guard (opt-in, v1.16+)](#production-secrets-guard-opt-in-v116)
- [CSP nonces](#csp-nonces)
- [Logging](#logging)
- [Dependency and updates](#dependency-and-updates)
- [Firewall / `access_control` (host app)](#firewall--access_control-host-app)
- [Restore drills and the binary log (`backup.drill.skip_binlog`)](#restore-drills-and-the-binary-log-backupdrillskip_binlog)
- [Release security checklist (12.4.1)](#release-security-checklist-1241)

## Scope

Covers backup creation, integrity verification, restore orchestration, restore loading page, the admin panel, and the setup wizard. Does **not** cover host OS backups, object-storage offsite replication, or automatic production DB failover.

## Attack surface

- Admin panel (`/_site_backup`) — create/delete/restore
- Progress JSON endpoint (intentionally reachable during restore for the loading UI; anonymous callers get `active` / `phase` / `percent` / `message` only)
- Setup wizard (`/_setup`, `/_setup/api/progress`, `/_setup/api/advance`) — the page and `api/advance` exist only while setup is required (302 `/` / 404 otherwise); every request needs `setup.setup_token` or a one-time token from `nowo:site-backup:setup-token` (default-deny, 1.27+)
- CLI commands (`nowo:site-backup:*`)
- Configured `database_dump_command` and setup `console` steps (shell — operator-configured only)
- Archive extract/apply paths

## Threat model

| Threat | Risk | Mitigation |
| --- | --- | --- |
| Panel password guessing / session fixation | High | `security.login_throttle` per-IP rate limit (HTTP 429 + `Retry-After`) and session id rotation after login (v1.17+) |
| Unauthorized restore/delete | High | REQ-UI-002 `access_roles` / `SiteBackupAccessCheckerInterface` (default `ROLE_ADMIN`) unless `allow_unauthenticated`; plus password gate / custom `SiteBackupAccessGateInterface` (**fail-closed** when `password_protection` is true but `password_hash` is empty); CSRF on panel POSTs (**fail-closed** if CSRF manager missing — require `symfony/security-csrf`; `CsrfProtectionPass` also refuses to compile the container while the panel or the setup wizard is registered without `form.type_extension.csrf` or with `framework.form.csrf_protection: false`, where the token manager exists but forms would skip validation). Password gate is **additional** to role check. `allow_unauthenticated: true` is demo/dev only |
| Unauthorized setup / admin creation | High | **Default-deny (1.27+):** no static `setup_token` ⇒ only a one-time token issued on the server by `nowo:site-backup:setup-token` (SHA-256 hash, `0600`, removed on completion) opens the wizard; the dev-only `setup.allow_without_token` is a literal boolean refused unless `kernel.debug`, and never opens `api/advance`. The page and `api/advance` exist only while `SetupNeedEvaluator::isSetupRequired()` (302 `/` / 404); the profile is pinned once a run started; CSRF fail-closed (controller check + `CsrfProtectionPass` at compile time); `AdminUserProvisionerInterface` is app-owned |
| Wizard started by a page view | High | **1.27+:** a GET never starts or advances a run — the first step runs on a CSRF-protected POST (or a token-authenticated `api/advance`); a host that does not need setup answers `GET /_setup` with 302 `/` and writes nothing, so the site-wide redirect to `/_setup` only follows a real need (detectors, `setup.required` from an operator / restore, an unfinished run) |
| Wizard reopened from a stale / lost progress file | Medium | **1.27+:** the wizard is closed whenever setup is not required, and `setup.done` (or the durable store) short-circuits that check whatever the progress file says (idle after a `var/` wipe, or a stale `running`) |
| `.env.local` injection via DATABASE_URL | High | Value always written single-quoted (no Dotenv `$VAR` / `$(cmd)` expansion); single quotes, line breaks and control characters rejected |
| Option-like `DATABASE_URL` components reaching the `mysqldump` argv | Medium | **1.27+:** `MysqlDumpCommandFactory` puts `--` (end of options) before the database name and rejects a database, user, host or `unix_socket` that starts with `-` or holds control characters (decoded); the setup `database_url` step refuses the same values before writing `.env.local` (`DatabaseUrlSafety`). The password stays in `MYSQL_PWD`, never in argv. No other dump / client argv is built by the bundle (`database_dump_command` is operator shell config; SQL import goes through PDO) |
| Arbitrary file import via `sql_import_path` | High | Only existing `.sql` files under `var/site-backup/` (real path, no `../` / symlink escape); SQL errors report the SQLSTATE only, never the dump contents |
| Path traversal on apply | High | Relative paths from archive; protected paths; never overwrite `var/site-backup/` |
| Command injection via dump/setup cmd | High | Dump / console commands are **operator-configured** only (not from free-form HTTP input) |
| Progress info disclosure | Low | Restore `progress.json` gives the log / error / backup id only to authorised panel users; `/_setup/api/progress` needs the setup token and never returns wizard answers |
| Archive / dump at rest | Medium | Archives (`chmod 0600`) and `var/site-backup/last-restore-dump.sql` (`0600`, deleted after the setup `sql_file` step imports it) are owner-only |
| Backup / verify / restore staging read by another local user | Low | **1.27+:** the staging trees under the system temp dir are created `0700` with an atomic `mkdir` under an unpredictable name (`nowo-site-backup[-verify\|-restore]-<id>-<32 hex>`); the DB dump and `MANIFEST.json` are `0600`; project files keep their own modes inside the archive (restore BC) but sit under the `0700` parent. No process-wide `umask()` is changed (worker-safe) |
| DoS via huge archives / long setup / hung subprocess | Medium | `process_timeout` is the hard **and** idle timeout of every subprocess (`tar`, dump, console steps); on expiry the whole process tree is killed (no orphan `mysqldump`) and the partial archive removed. Layer PHP / proxy / FrankenPHP deadlines above it ([CONFIGURATION.md](CONFIGURATION.md#timeouts-req-runtime-001)); ops should size storage and includes carefully |
| Zip that declares a false size (decompression bomb) | Medium | `backup.extract_limits` holds on the bytes really written: zip entries go through counted streams and stop at the limit, and the output is removed on failure, for plaintext and AES-256 entries (the HMAC does not cover declared sizes). Fixed after 1.29.1, independent audit Appendix HK (2026-11-06), verified at `2e54dd1`. Affected: 1.28.0, 1.29.0, 1.29.1. See [UPGRADING.md](UPGRADING.md#to-1300) |
| Modified AES-256 zip | Medium | Before anything is written, the HMAC of every entry is checked on the raw bytes libzip itself reads, so what is authenticated is what is extracted. An entry that is not AES-256, an empty archive, a second end of central directory record and data after the end record are refused. The HMAC covers the ciphertext only: names, sizes and other metadata are not authenticated, so a `MANIFEST.json` that passes still matters. Fixed after 1.29.1, where a planted end record turned the check off (affected: 1.29.1 only), independent audit Appendix HK (2026-11-06), verified at `2e54dd1` |
| Plaintext archive swapped in for an encrypted one | Medium | With a password, every path refuses an archive that is not encrypted unless `allowPlaintext` is passed. **Without** a password a plaintext archive is accepted: the check depends on the caller giving one, and a sidecar's `encrypted` field is not trusted for it. Fixed on the extract and verify paths after 1.29.1, independent audit Appendix HK (2026-11-06), verified at `2e54dd1` |
| Archive modified in `storage_dir` | Medium | `verifyIntegrity()` stops at a SHA-256 or signature failure and unpacks nothing. A SHA-256 in the sidecar proves nothing against someone who can write both files; use signatures. Audit status **Appendix HK (2026-11-06), verified at `2e54dd1`** |
| Zip extraction over existing files | Low | A zip target that exists, or a link on the way to one, fails the extraction; a failure removes only what the call created. **Modes stored in a zip are not applied**: files come back with the umask's mode, so `0600` becomes `0644` under a 022 umask. Use `tar.gz` where modes matter |
| Remote drill reads the escrowed archive password without consent (1.41+) | High | The escrow port is called **only** after `DrillApprovalGateInterface::consume()` accepted a token. The defaults refuse every token (`DenyAllDrillApprovalGate`) and every escrow read (`NoArchivePasswordEscrow`). The host consumes tokens atomically (single use). The bundle checks the returned approval again: same subject (tenant + run) and operator, not expired, not issued in the future, lifetime ≤ `backup.drill.remote.approval_max_ttl` (default 900 s). A request with both a password and a token is refused. Before a token is spent (ZGF-I4 / L4), the sidecar, the limits, the free space and the throwaway schema are checked, so an unusable archive or a busy schema never triggers an escrow read |
| Remote drill with a self-asserted operator (1.41+) | Medium | The CLI `--operator` is whatever the caller types (ZGF-I5): on the console the escrow path trusts the holder of a valid token. Issue tokens to a person, keep them single use and short lived, and restrict who can run the console. The host API passes the operator from its own authentication |
| Remote drill of another tenant's run (1.41+) | High | The host's `RemoteDrillSourceResolverInterface` authorises operator, run and tenant. The bundle refuses an answer whose tenant, run or backup id differs from the request, and a key outside its prefix. The default resolver refuses run ids and tenants (single instance only) |
| Archive password leak through the remote drill (1.41+) | High | No `--password` option and no `--password-env` for remote drills: `--password-stdin` (never echoed) or the escrow. The password lives in an `ArchivePassword` (masked, not serialisable). It is never written to argv, env, temporary files, exceptions, logs, events or the JSON report, and an escrowed one is wiped in `finally`. Approval tokens are `#[SensitiveParameter]`, read from stdin by the CLI and never printed. Host exceptions of the target adapter are redacted and never chained (ZGF-L1) |
| Hostile remote dump writing to live data (1.41+) | High | Owner decision 2026-12-01: a remote drill always runs on `backup.drill.database_url`, never on the live account, signed or not. This is refused at container build when the remote drill is set up without it, and at run time |
| Tampered or swapped remote archive (1.41+) | Medium | Before anything is decrypted, the sidecar must record size and SHA-256 and match the object (size, `nowo-sha256`, `nowo-backup-id`, the requested id). The download is hashed while it streams and compared. **That SHA-256 detects corruption and truncation only** (ZGF-I2): whoever can write the archive can rewrite its sidecar. Authenticity comes from the archive's encryption (zip AES-256 HMAC per entry, age AEAD) with the escrowed password, or from a signature verified with `backup.signing`. An unencrypted, unsigned archive has none, and only the restricted drill account limits what its dump can do. `signature_verified` is true only after a successful verification (ZGF-M1). The signed fields do not bind the remote key, the tenant or the run (ZGF-I3): a signed archive copied under another run's key still verifies, and the host resolver's run-to-key mapping binds them. Extraction then uses the import guards (zip slip, links, secret paths, extraction limits, MANIFEST checksums) |
| Remote drill fills the disk or hangs (1.41+) | Medium | `backup.drill.remote.max_archive_bytes` (50 GiB). Before the download the work directory needs 2 × the archive size free. Before anything is extracted, it needs the decompressed size (measured for `tar.gz` / `sql.gz`, declared for `zip`, itself capped by `backup.extract_limits`). An unknown free space fails (ZGF-L2). The download has a deadline and a stream read timeout (`download_timeout`), and more bytes than recorded abort at once. The private `0700` directory (download `0600`) is removed on every exit path, and a killed process leaves an owner-tagged directory that `nowo:site-backup:cleanup` removes |

## Setup access: default-deny (1.27+)

Since 1.27.0 the wizard is **default-deny**:

1. It exists only while setup is required (`SetupNeedEvaluator::isSetupRequired()`): otherwise `/_setup` answers 302 `/` and `api/advance` 404 (the read-only, token-gated `api/progress` keeps answering). `setup.done` closes it whatever the progress file says.
2. Every request needs a token: the static `setup.setup_token` (`?token=` or `X-Setup-Token`), or the **one-time token** printed by `php bin/console nowo:site-backup:setup-token` (add `--open` to write `setup.required` on a host whose detectors do not report a need; `--revoke` deletes it). Only the SHA-256 hash is stored (`setup.access_token_file`, default `var/site-backup/setup.token`, `0600`); the token is deleted when the wizard completes. Without a static token the 403 gate tells the operator to run that command.
3. A GET never starts or advances a run; advancing is a CSRF-protected POST. `api/advance` always needs a token (the token is its CSRF defence).
4. `setup.allow_without_token: true` (DEV/DEMO only) reopens the page without a token when no `setup_token` is set; it must be a literal boolean and the container refuses to compile it unless `kernel.debug` is true. It never opens `api/advance`.

On internet-facing hosts still prefer a long random `SITE_SETUP_TOKEN` (or the one-time token) **and** firewall `/_setup`; turn on `security_guard.enabled: true` so an empty or documented static token fails closed.

### Gate audience (`setup.gate`, 1.31+)

The site gate (`SetupRequestSubscriber`, the redirect to the wizard while setup is required) is an access decision:

- `all` (default) is unchanged: every visitor is redirected, at `subscriber_priority - 1`, before the firewall.
- `guests_and_admins` lets a signed-in user **without** `setup.gate_admin_role` (default `ROLE_ADMIN`) keep using the
  app while setup is required; guests and admins are still redirected. It needs the user, so the listener moves to
  priority 7, after the firewall (8): the firewall's own `access_control` decisions (login redirect, 403) now happen
  first on those requests. Without `security.authorization_checker` (no security-bundle), or when the check throws,
  everyone counts as a guest (fail closed). Only the redirect changes: the wizard itself stays default-deny (token,
  CSRF) whatever the audience.
- Choose it only when the pages a signed-in member reaches still work while setup is required (e.g. platform
  catalogs missing). A detector tagged `reopen: true` re-opens a done wizard when it reports a need; it runs on every
  request after setup, so keep it cheap and side-effect free.
- Reopen guards (1.31, audit IN-M1 / IN-L1): reopen detectors run only on a main `GET` / `HEAD` request that the gate
  would redirect (never on the setup, panel or excluded paths, never on `POST` / `PUT` / …); a detector that throws
  counts as "not required" and is logged. A reopen detector **must return `false` when it cannot decide**: a
  fail-true detector lets any anonymous request during a database error clear `setup.done` and the durable store.
- Global flag `setup.reopen_when_detector_requires` (1.15, default `false`; audit IN-L2, **fixed in 1.32**): it now
  goes through the same guards as `reopen: true`. After done, detectors run only from the site gate on a main `GET` /
  `HEAD` outside the setup, panel and excluded paths (never on `POST`, never from the wizard, `SetupDbDoneGuard` or the
  commands, and `getReasons()` never reopens); a detector that throws counts as "not required" and is logged; and the
  built-in `doctrine_connect` / `doctrine_schema_empty` detectors are not reopen signals once setup is done (a database
  blip is not a missing setup). They still open the wizard on a cold start. A fail-true **host** detector still reopens
  on a navigational `GET`, as with `reopen: true`: the "never fail-true" contract applies to every detector while the
  flag is on, so prefer `reopen: true` on the one detector that needs it.
- `gate_admin_role` is not validated: a typo means admins are not redirected (fail open for the redirect only; no
  privilege is granted). With `guests_and_admins` a lazy firewall's own response (`LazyResponseException`, e.g. a 401
  for bad API credentials) is kept; other authorization failures count as a guest.
- Reopened wizard on a live instance (audit IN-I1, owner decision 2026-11-08, **fixed in 1.32**): when
  `SetupWizardReopener` re-opens a configured instance (`setup.done` existed, or the durable store said done) it first
  writes `setup.reopened` (`setup.reopened_marker_file`). While that marker exists the wizard shows and runs only the
  steps still missing: admin creation (`admin_user`), the `.env.local` rewrite (`database_url`) and the SQL import
  (`bootstrap_mode`, `sql_file`), plus host steps that implement `InitialInstallOnlyStepInterface`, are left out of the
  steps list and never run, on the page (GET render and POST), the JSON API and the CLI alike; a stale or crafted
  progress record that points at one of them gets no form and no run. The marker is a server-side file: no request
  parameter, header or progress answer sets or clears it. It is removed when the wizard completes (the `marker` step)
  or by an operator with `nowo:site-backup:setup-reset --initial`. The token model is unchanged: a static
  `setup_token` still opens the re-opened wizard, but it can no longer create an admin, rewrite `DATABASE_URL` or
  import SQL there. Keep the marker on the same storage as `setup.done` (shared `var/site-backup` on multi-node hosts).
  **Limits (audit IR):** the marker is a local file. A new node, an autoscaled container or a `var/` wipe while a
  reopen is open sees "not done, not reopened", which is an initial install with every step (IR-L1 b); keep
  `setup.done` and `setup.reopened` on shared or persistent storage. A durable reopened state is a follow-up. A plain
  `setup-reset` (without `--initial`) on an instance that was never reopened, or deleting `setup.done` by hand without
  a durable store, also gives a full install: that is an operator action, not reachable from HTTP (IR-I2). Host step
  services, `console` and `sample_data` steps still run on a reopen unless they implement
  `InitialInstallOnlyStepInterface` (IR-I3). If `reopen()` fails (the marker cannot be written), the site gate logs a
  warning and the instance stays done (IR-L2).
  Audit status: Appendix IR (immediate, 2026-11-08) **Pass-Low**; IR-L1 (a) and IR-L2 fixed before 1.32.0, IR-L1 (b) durable reopened state is a follow-up; IR-I1..I6 Info documented.

## Backups never contain secrets (1.28+)

- **Secrets floor** (`SecretPathPolicy`, not removable by config): `.env*` (except the committed root `.env.dist` /
  `.env.example`), `config/secrets/**`, `var/secrets/**`, `config/jwt/**`, `*.key`, `*.pem`, `*.p12`, `*.pfx`,
  `*.jks`, SSH keys and credential files are skipped while files are collected (also through symlinks), the final file
  list is checked again before packing, and restore never writes them. `backup.forbidden_paths` adds patterns.
- **Staging** happens in `backup.work_dir` (`0700`): per-run directories are removed in a `finally`; archives and
  sidecars are `0600` and are moved into `storage_dir` only when complete.
  A missing `work_dir` is created `0700` (1.38.2+); the symlink and owner checks apply to the `work_dir` path itself
  only, not to its parents (ZFC-L1): put `work_dir` under a parent that only the PHP user (or root) can write to, as the
  default `var/site-backup/work` is. Without a configured `work_dir` the system temp dir is used unchecked.
- **Database credentials** travel in `MYSQL_PWD` (dump, schema inspection, import), never argv; subprocess errors are
  redacted and cut; the importer keeps only the MySQL error code and line (never row data).
- **Table rules** are validated against the live schema; names are checked against `[A-Za-z0-9_$]{1,64}` and passed as
  separate argv elements (no shell).
- The database dump itself is not scrubbed: hash and ciphertext columns, tokens and personal data stay in it. Use
  structure-only rules for volatile secret tables and protect archives at rest (archive passwords arrive in 1.29).

## Secrets & cryptography

- Panel password stored as `password_hash` (bcrypt/argon2id). **Required** whenever `security.password_protection` is true (default). Generate with `php bin/console nowo:site-backup:hash-password`.
- **Brute force (v1.17+):** `security.login_throttle` (on by default) limits panel password attempts per client IP (5 per 15 minutes, `symfony/rate-limiter` on a cache pool). Over the limit the login page answers **HTTP 429** with `Retry-After` (never a 500). The limiter is reset on success. Behind a reverse proxy configure `framework.trusted_proxies` so `Request::getClientIp()` is the real client.
- **Session fixation (v1.17+):** after a correct password the session id is rotated (`$session->migrate(true)`), for the default and for custom `access_gate` services.
- Integrity uses SHA-256 (checksums, not secrecy)
- **Runtime settings (1.40+, REQ-RUNTIME-004):** only `process_timeout`, the local retention and the table statistics
  settings can come from a database (`runtime_settings.source: instance_settings` or a host provider). The rest stays
  env-only and is never read from a database:
  - the connection URLs and credentials;
  - the signing key;
  - the panel password hash and the setup token;
  - every security switch: the password gate, the login throttle, the production guard and the extract limits.

  So an admin who can edit settings cannot point a dump at another server, read a secret, or weaken a control. No
  outbound endpoint comes from the database, so no allowlist is needed (rule 8). Every value from a provider is validated
  by the bundle. A retention it cannot read deletes nothing (fail closed). Settings warnings name the key, never the
  value; a store error logs only the exception class. Provider values are bounded by the configuration (audits ZFL,
  ZFL-v):
  - every provider's `process_timeout` is capped at the env-only `runtime_settings.max_process_timeout`, and the lock
    TTL and the stale-restore window (computed from the configuration only, no store read on the restore gate) cover
    it;
  - a stored retention can only keep more than a configured rule, and cannot enable a retention where none is
    configured unless the env-only `runtime_settings.allow_store_retention` is true;
  - a stored statistics lock wait can only be shorter.
- Never commit real `.env` with production dump credentials

## Production secrets guard (opt-in, v1.16+)

`security_guard.enabled: true` registers `ProductionSecretsGuardSubscriber` (`kernel.request` and `console.command`, priority 1024). Outside `security_guard.local_environments` (default `dev`, `test` — so `staging` and misnamed environments are checked) it throws when:

- `setup.setup_token` is empty (setup enabled) or listed in `forbidden_setup_tokens`;
- `security.password_hash` is empty (panel + `password_protection`, no custom `access_gate`) or listed in `forbidden_password_hashes`;
- `APP_SECRET` (`security_guard.app_secret`, default `%env(default::APP_SECRET)%`) is empty, a known placeholder (`forbidden_app_secrets`) or shorter than `app_secret_min_length` (16).

`cache:clear`, `cache:warmup`, `assets:install` and `nowo:site-backup:hash-password` are skipped (`skip_console_commands`) so Docker image builds can warm the cache without runtime secrets. The guard is stateless (re-checks on each request; no latch kept in workers). Put the values documented in your `.env.dist` into the `forbidden_*` lists.

## CSP nonces

Bundle templates follow the nowo-tech kit convention: inline script and style tags carry `nonce="…"` from the request attribute `csp_nonce` when the host sets it (`$request->attributes->set('csp_nonce', $nonce)` in its CSP subscriber). There are no inline event handlers or `style=""` attributes: the panel confirm dialogs use `data-nowo-confirm` plus one delegated, nonce'd listener.

## Logging

**PSR-3 logs (REQ-OBS-001).** `SiteBackupManager`, `SetupOrchestrator`, `SetupTabCheckerLocator` and the panel login gate log through the
injected `Psr\Log\LoggerInterface` on the Monolog channel **`site_backup`** (tag ignored without MonologBundle; no
logger = `NullLogger`):

| Event | Level | Context |
| --- | --- | --- |
| Backup started / created | info | `action`, `backup_id`, `size_bytes` |
| Backup / restore / deletion failed | error | `action`, `backup_id`, `exception` (class), `error` (redacted message) |
| Restore started, backup deleted, setup progress reset | warning | `action`, `backup_id` |
| Restore completed | info | `action`, `backup_id` |
| Setup started / step completed / completed | info | `profile`, `step` |
| Setup step failed | error | `profile`, `step`, `error` (redacted) |
| Misconfigured tab `checker:` id | warning | `checker`, `exception` / `type` |
| Panel login succeeded / failed / throttled (HTTP 429) | info / notice / warning | `action: panel_login` (no client IP, no password) |

**Never logged:** passwords, the setup token, the panel password hash, `DATABASE_URL`, the configured dump command,
actors (usernames), client IPs and backup labels. Error messages pass through `SecretRedactor` (URL user info, `password=` /
`MYSQL_PWD=` pairs, `-p…` / `--password=…` options are masked as `***`) and the exception is logged by class name,
not as an object (no unredacted message or trace). The dump timeout error never repeats the command line. There is
no `dump()` / `error_log()` in `src/`.

**History JSONL** (`storage.history_file`) stores action, actor, backup id and messages for the panel *History*
tab — avoid putting secrets in labels.

## Dependency and updates

Run `composer audit` before releases. See checklist 12.4.1 below.

## Firewall / `access_control` (host app)

The bundle's own guards are **fail-closed** (roles, password hash, CSRF). Still configure Symfony Security so panel and setup URLs are not anonymously reachable:

```yaml
# config/packages/security.yaml
security:
    access_control:
        - { path: ^/_site_backup, roles: ROLE_ADMIN }
        # Setup wizard — only while setup is required; optional setup_token is additional
        - { path: ^/_setup, roles: ROLE_ADMIN }
```

- `/_site_backup` — admin panel (create/delete/restore). Match `ROLE_ADMIN` (or your `security.access_roles`).
- `/_setup` — setup wizard routes. Restrict similarly; prefer disabling or blocking after setup completes. See [INSTALLATION.md](INSTALLATION.md) and [SETUP-WIZARD.md](SETUP-WIZARD.md).

Progress JSON used by the restore loading UI may need to stay reachable during an active restore — do not open the full panel anonymously for that reason.

## Restore drills and the binary log (`backup.drill.skip_binlog`)

Restore drills import an archive into a throwaway schema with a restricted account (`backup.drill.database_url`,
`ALL` on the drill prefix only; see [USAGE.md](USAGE.md#restore-drill-129)). On a server with binary logging on,
everything a drill does is written to the binary log and, with GTIDs on, to the GTID stream. `backup.drill.skip_binlog`
(1.43, env-only, default `false`) starts every drill session (create, import and drop of the drill schema) with
`SET SESSION sql_log_bin = 0`, so drills stay out of binlog incrementals and replicas.

**The grant.** It needs `SESSION_VARIABLES_ADMIN` on the drill account (MySQL 8.0+). That privilege is global: it lets
the account set **every** restricted session variable, not only `sql_log_bin`. A dump drilled with it could:

- set `gtid_next` and commit under a GTID of its choice: an **errant GTID** on the production server, which breaks
  GTID auto-positioning of replicas and fail-overs (`gtid_next` and `sql_log_bin` are session variables: the
  statements a drill runs are the only ones affected, but the GTIDs they leave in `gtid_executed` are global);
- set the session `binlog_format`, `sql_log_bin` and other restricted session variables, also through dynamic SQL
  (`PREPARE` / `EXECUTE` of a string built at run time).

It does **not** allow `SET GLOBAL`, `SET PERSIST`, `PURGE BINARY LOGS`, `RESET MASTER` or `CHANGE REPLICATION SOURCE`
(those need `SYSTEM_VARIABLES_ADMIN`, `BINLOG_ADMIN`, `REPLICATION_SLAVE_ADMIN` or `SUPER`, which the drill account must
never have).

**The statement scan (always on, 1.43).** Before anything is imported, every drill import is refused when the
statements the client would receive hold `GTID_NEXT`, `binlog_format`, `SQL_LOG_BIN`, `PREPARE` / `EXECUTE` /
`DEALLOCATE`, `GLOBAL`, `PERSIST`, `PURGE`, `BINLOG`, `RESET MASTER|BINARY|REPLICA|SLAVE`,
`CHANGE MASTER|REPLICATION`, `START|STOP SLAVE|REPLICA|GROUP_REPLICATION`, a `sql_mode` or client character set
change other than the forms dumps write, a client command (`\d`, `\.`, …) or an unusual `DELIMITER`. It reads the
dump as a small SQL lexer: row data and comments never match, versioned comments (`/*!80000 … */`, `/*M!100000 … */`)
and routine, trigger and event bodies (inside `DELIMITER ;;` blocks) do.

The lexer reads string literals and quoted names one way: backslash escapes on, double quotes as strings, and a client
character set in which no multi-byte character ends with the byte of `\` or a quote. The server reads them the same
way only because the drill pins and guards that reading:

- every drill import session starts with `SET NAMES utf8mb4` (and the client's `--default-character-set=utf8mb4`), and
  with the session `sql_mode` minus `NO_BACKSLASH_ESCAPES`, `ANSI_QUOTES` and the combination modes that imply one
  (`DumpImporter::DRILL_INIT_SQL_MODE`);
- (1.43, ZJJ-16) a statement that writes `sql_mode` or `character_set_client` (any scope, quoted or not), holds
  `NAMES`, `CHARSET` or `CHARACTER SET` after `SET` or a comma, or names a saved variable is accepted only in the exact
  forms mysqldump and mariadb-dump write: `SET item[, item…]`, alone or wrapped whole in one versioned comment
  (`/*!40101 … */;`, `/*!50003 … */ ;`, `… */ ;;` in routine blocks), each item one of:
  - `sql_mode = '<modes>'`, every mode on `DrillStatementScanner::SQL_MODES` (never `NO_BACKSLASH_ESCAPES`,
    `ANSI_QUOTES`, `ANSI`, `ORACLE`, `MSSQL`, `DB2`, `POSTGRESQL`, `MAXDB`);
  - `character_set_client = <charset>` or `NAMES <charset>`, the character set written bare and one of `utf8mb4`,
    `utf8mb3`, `utf8`, `latin1`, `binary`, `ascii`. In `gbk`, `sjis`, `big5`, `cp932` or `gb18030`, a multi-byte
    character can end with the byte of `\`, so the next quote would end a literal the lexer still reads as open;
  - the save `@saved = @@variable` and the restore `variable = @saved`. Each saved name has one variable:
    `@OLD_SQL_MODE` and `@saved_sql_mode` → `sql_mode`; `@OLD_CHARACTER_SET_CLIENT` and `@saved_cs_client` →
    `character_set_client`; `@OLD_CHARACTER_SET_RESULTS` and `@saved_cs_results` → `character_set_results`;
    `@OLD_COLLATION_CONNECTION` and `@saved_col_connection` → `collation_connection` (names compare case
    insensitively). A saved name is never written any other way (a literal, another variable, `:=`, `SELECT … INTO`,
    an assignment inside `SELECT`), and a restore is accepted only after its save. The save form is recorded wherever
    it appears, inside routine, trigger and event bodies too (ZJJ-20): whether such a save ever runs does not matter,
    because every write the scan accepts copies the saved name's own variable, so a restore can only read a value
    that variable already had, which these rules keep safe (or NULL, which the server refuses).

  Anything else is refused: `SET SESSION sql_mode`, `SET NAMES … COLLATE`, a quoted character set,
  `SET CHARACTER SET`, `SET STATEMENT sql_mode = … FOR`, a versioned comment around part of a statement;
- (1.43, ZJJ-19) the scan keeps at most 4 KiB of a statement (blanks collapsed, literals as one token). When a longer
  statement is cut, a statement that names a guarded setting before the cut (`sql_mode`, `character_set_client`,
  `NAMES`, `CHARSET`, `CHARACTER SET`, a saved variable; the `=` may come later) is flagged and refused at its end,
  and the end it keeps is flattened (no versioned comment marks), so a name or a `SET` / `,` cut in two stays whole.
  A `SET` statement longer than 4 KiB is refused outright: dumps never write one;
- (1.43, ZJJ-16) a user variable name is `@` and a plain ASCII name: a quoted name (`` @`x` ``, `@'x'`, `@"x"`), a
  blank or comment between `@` and the name, and a non-ASCII name (the server compares names case and accent
  insensitively) are refused anywhere. Dumps never write one (the drill filter strips `DEFINER=user@host`).

**Where literals and comments end (1.43, ZJJ-21).** The scan is only right if the server, and the mysql client that
splits the file into statements, end every literal and comment where the scan does. Each place they could disagree,
under the pinned `sql_mode` and `utf8mb4`:

| Case | Server / client | Drill scan |
|---|---|---|
| Versioned comment `/*!NNNNN … */`, `/*M!NNNNNN … */` | the server runs the content, or skips it to the first `*/` (version above its own; MySQL always skips `/*M!`) | the content must be self-contained, so both readings end at the same `*/`: no `--`, `#` or `/*` inside it, no nested versioned comment, no literal or quoted name holding `/*` or `*/` (a skipping server nests at `/*`, ZJJ-22), no client delimiter inside it (it must close in its own statement), and it must be closed by the end of the dump |
| Optimizer hint `/*+ … */` | the server ends it at `*/`; the mysql client reads quotes inside it | refused |
| Plain comment `/* … */` | both end at the first `*/` (no nesting) | the same |
| Backslash in a quoted name `` `a\` `` | the server reads it as a plain byte, the client as an escape | refused |
| Backslash in a string, `\Z`, `\0`, backslash before a line end | an escape pair for the server, the client and the scan (a client that drops a trailing backslash still ends the string at the same quote) | the same |
| Doubled quotes `''`, `""`, ``` `` ``` | an escaped quote everywhere | the same |
| `--` then a space, tab, CR or line end | a comment for both | a comment |
| `--` then another control character (`\x01` to `\x08`, vertical tab, form feed, `\x0e` to `\x1f`, DEL) | a comment for the server, code for the client (vertical tab and form feed: refused fail safe, ZJJ-22) | refused |
| `--` at the end of the file, `#` | a comment for both | a comment |
| Raw NUL byte | the clients cut the line or refuse it | refused (dumps write `\0`) |
| `delimiter …` | the mysql client runs it anywhere in a line | only at a line start, with `;`, `;;` or `//` |
| `$$`, `$tag$` | a dollar-quoted string in MySQL 9 stored program bodies | refused (`DELIMITER $$` too) |
| Client character set | the client reads `utf8mb4`, the server one of the ASCII-safe sets: no multi-byte character holds a quote or `\` | the same |

mysqldump and mariadb-dump write balanced versioned content. A trigger, event or view whose own body holds a comment,
or `/*` or `*/` inside a literal, is refused for drills.

A database whose routines were created with one of the refused modes or character sets cannot be drilled. mysqldump and
mariadb-dump never write these statements outside the lines drills drop (`SQL_LOG_BIN`, `GTID_PURGED`,
`gtid_slave_pos`, `CHANGE MASTER|REPLICATION SOURCE TO`), so a dump of your own database is never refused, unless its
routines use dynamic SQL or set those variables. The scan is best effort, like the EO-M3 / EO-R1 database scan: the
drill account's grants stay the real limit.

**Recommendations.**

- Enable `skip_binlog` only to drill **your own archives** (taken by this bundle on this host). **Imported archives**
  (`imported_from`, uploaded or copied in) are refused with `skip_binlog`: drill them without it.
- **Remote drills** run with `skip_binlog` only on an archive whose signature verified (`backup.signing`, ZJJ-13):
  an unsigned or imported remote archive is refused before anything is imported. Without a verification key
  configured, every remote drill with `skip_binlog` is refused at once, before the approval token is spent, the
  escrow read or the schema created (ZJJ-18). Sign your backups, or drill remote archives without `skip_binlog`.
- Grant `SESSION_VARIABLES_ADMIN` only to the dedicated drill account, never to the live or the restore account, and
  never grant it `SUPER`, `SYSTEM_VARIABLES_ADMIN`, `BINLOG_ADMIN` or `REPLICATION_SLAVE_ADMIN`.
- If you can, drill on a replica or a server without binary logging instead: then `skip_binlog` is not needed.

**MariaDB is refused.** On MariaDB, `SET SESSION sql_log_bin` needs `BINLOG ADMIN` (or `SUPER`), which also lets the
account run `PURGE BINARY LOGS` and change global binary-log settings (`binlog_format`, `binlog_expire_logs_seconds`).
The bundle never asks for it: with `skip_binlog`, a drill on a MariaDB server is refused before it creates or imports
anything. One query on the drill connection reads the version, `@@version_comment` and whether the Aria engine exists
(MariaDB only), so a changed version string does not hide a MariaDB server. Do not grant `BINLOG ADMIN` to a drill account. Drill MariaDB without
`skip_binlog`, on a replica or on a server without binary logging.

**Without `skip_binlog`** the drill account needs no global privilege at all: the dump's `SQL_LOG_BIN` lines are
dropped, and the statement scan still refuses the statements above.

## Release security checklist (12.4.1)

| Item | Status |
| --- | --- |
| `docs/SECURITY.md` present | ✅ |
| `.env` in `.gitignore` | ✅ |
| No secrets in repo | ✅ |
| Safe recipe config | ✅ |
| Input/output validation + escaping | ✅ |
| `composer audit` | Before each release |
| No-secret logs | ✅ |
| Safe cryptography | ✅ |
| Permissions/exposure documented | ✅ |
| Limits/DoS (`process_timeout`) | ✅ |
| Passes AI security audit (REQ-SEC-004; grade in monorepo `BUNDLES_SECURITY_ANALYSIS.md`) | ✅ Latest independent audits: Appendix KZ (2026-11-10, 1.34.0, PASS), Appendix LX (2026-11-11, 1.34.1, Pass/Info), Appendix MJ (2026-11-11, 1.35.0, MJ-S-L1 and L2 fixed, I1 and I2 documented). 1.35.1 and 1.35.2 are tests and docs only. History: Appendix CG (2026-11-01 / 02, 1.26.0 Fail / High: unauthenticated setup wizard, `mysqldump` argument injection, fixed in 1.27.0, GHSA-p56j-455r-7vm7, re-verified Pass (conditional) / Low); Appendix IR (2026-11-08, 1.32.0, Pass-Low); Appendix KH (2026-11-10, 1.33.0, OK to tag, every KH-S item closed). Residuals: host must set `password_hash` + install `symfony/security-csrf`; firewall `/_site_backup` and `/_setup` |
