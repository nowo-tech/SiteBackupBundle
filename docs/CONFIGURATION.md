# Configuration

Root key: `nowo_site_backup`.

## Table of contents

- [Keys](#keys)
  - [Setup locales from a parameter or env var](#setup-locales-from-a-parameter-or-env-var)
  - [Setup step / tab keys](#setup-step--tab-keys)
- [Secrets floor (1.28+)](#secrets-floor-128)
- [Profiles (REQ-CFG-001)](#profiles-req-cfg-001)
- [Timeouts (REQ-RUNTIME-001)](#timeouts-req-runtime-001)
- [Runtime settings (REQ-RUNTIME-004)](#runtime-settings-req-runtime-004)
- [FormKit profile (REQ-TWIG-005)](#formkit-profile-req-twig-005)
- [Example](#example)

## Keys

| Key | Default | Notes |
| --- | --- | --- |
| `enabled` | `true` | Master switch for the restore loading page. Accepts `%env(bool:NAME)%`, read at run time |
| `default_message` | `restore.page.message` | Translation id (domain `NowoSiteBackupBundle`) or literal for the public loading page. v1.19+: always rendered as the page's lead text; the current step (`restore.message.*` translation ids written by the orchestrator) is shown below it. JSON responses use the step message and fall back to `default_message` |
| `status_code` | `503` | HTTP status while restore is active. Accepts `%env(int:NAME)%`, read at run time |
| `subscriber_priority` | `31` | After router (exclusions / attributes). Literal number: `%env(int:NAME)%` is refused |
| `process_timeout` | `600` | Hard **and** idle timeout (seconds, min 30) of every subprocess: `tar`, `database_dump_command`, `nowo:site-backup:db-dump` and console setup steps. On expiry the process tree is killed — see [Timeouts](#timeouts-req-runtime-001) |
| `runtime_settings.source` | `config` | (1.40+, REQ-RUNTIME-004) Where the runtime settings come from: `config` (bundle configuration and env, the 1.39 behaviour) or `instance_settings` (the `site_backup` section of `nowo-tech/instance-settings-bundle` over the configuration). See [Runtime settings](#runtime-settings-req-runtime-004) |
| `runtime_settings.max_process_timeout` | `null` | (1.40+, env-only) Highest `process_timeout` any provider may serve (a store, Instance Settings or a host alias): every value is capped at it. `null` = `process_timeout`, so a provider can only lower it. The operation / setup lock TTL and the stale-restore window are computed from it, so they always cover the timeout in use (see [Runtime settings](#runtime-settings-req-runtime-004)). 30–604800 |
| `runtime_settings.allow_store_retention` | `false` | (1.40+, env-only) With no `backup.retention` rule configured (nothing is deleted), may a store enable a local retention? `false` = a stored retention is ignored. With a configured rule a store can only keep more, whatever this flag |
| `bump_time_limit` | `false` | (v1.16+) `set_time_limit()` on main requests under `panel.path_prefix` and `setup.path_prefix` (incl. `/{locale}` variants) so a short prod `max_execution_time` / FrankenPHP worker timer does not kill dump, restore or migrate subprocesses mid-pipe. Other requests keep the host limit. Literal value only: `%env(...)%` is refused |
| `bump_time_limit_seconds` | `null` | Value for `set_time_limit()` when `bump_time_limit` is on; `null` = `process_timeout`, `0` = unlimited |
| `conflict_response.status` | `409` | (1.37+, REQ-RUNTIME-003) Status of the panel and setup wizard when another backup / restore / setup run holds the lock: `409`, or `503` for clients that only retry on 503. Always with `Retry-After` and `X-Conflict-Code: CONFLICT_001` (nothing was done). See [Concurrency](CONCURRENCY.md). Literal value only: `%env(...)%` is refused |
| `setup.lock_fallback_local` | `cold_only` | (1.37+) When the shared lock store fails: may the setup lock use its local lock file? `cold_only` = only before the first install completes (no `setup.done`, not re-opened, durable store not done); `always` (single server only); `never`. Otherwise the wizard answers 503. See [Concurrency](CONCURRENCY.md) |
| `security_guard.enabled` | `false` | (v1.16+) Opt-in production safety guard (`ProductionSecretsGuardSubscriber`): outside `local_environments`, main HTTP requests and console commands fail with a `RuntimeException` while secrets are empty / placeholders. This switch, `require_setup_token`, `require_panel_password`, `check_app_secret` and `check_password_hash_shape` take a literal `true` or `false`: `%env(...)%` is refused. The checked values take variables |
| `security_guard.local_environments` | `[dev, test]` | `kernel.environment` values where the guard is skipped (so `staging`, `preprod`, … are checked) |
| `security_guard.require_setup_token` / `security_guard.forbidden_setup_tokens` | `true` / `[]` | Non-empty `setup.setup_token` (when setup is enabled) and not one of the listed documented values |
| `security_guard.require_panel_password` / `security_guard.forbidden_password_hashes` | `true` / `[]` | Non-empty `security.password_hash` (when panel + `password_protection` are on and no custom `access_gate`) and not a listed hash |
| `security_guard.check_app_secret` / `security_guard.app_secret` / `security_guard.forbidden_app_secrets` / `security_guard.app_secret_min_length` | `true` / `null` (= `%env(default::APP_SECRET)%`) / Symfony & common placeholders / `16` | APP_SECRET must be set, not a placeholder, long enough. `app_secret_min_length` takes a literal number: `%env(...)%` is refused |
| `security_guard.check_password_hash_shape` | `true` | (v1.20+) The panel `password_hash` must be recognised by `password_get_info()` — a bcrypt hash cut by Docker Compose `$` interpolation (`$2y$13$Y1VK…` → `$2y$13`) is refused instead of silently locking the panel. Single-quote hashes in env files |
| `security_guard.extra_secrets` | `[]` | (v1.20+) More secrets: `{label, value: '%env(default::MERCURE_JWT_SECRET)%', min_length: 32, forbidden: ['…'], required: false}` — empty values are skipped unless `required`. `required` as an environment variable that is empty or misspelled means "not required" |
| `security_guard.dsn_credentials` | `[]` | (v1.20+) DSNs that must carry a password: `{label, value: '%env(default::MESSENGER_TRANSPORT_DSN)%', schemes: [redis, rediss, amqp, amqps], forbidden_credentials: ['guest:guest'], password_fallback: '%env(default::REDIS_PASSWORD)%'}` — password from userinfo, `?auth=` or a non-empty `password_fallback`; other schemes (doctrine://, sync://) are skipped |
| `security_guard.skip_console_commands` | `cache:clear`, `cache:warmup`, `assets:install`, `nowo:site-backup:hash-password` | Image builds warm the cache without runtime secrets; `hash-password` generates the hash |
| `css_framework` | `null` | **Deprecated (1.21)**: set `nowo_ui_kit.css_framework`. When set here (and not on UiKit) it is still seeded into `nowo_ui_kit.css_framework` / `icon_set`. Twig global `nowo_site_backup_css_framework` (deprecated). |
| `web_ui.enabled` | `true` | (1.21, REQ-UI-003) Register the backup panel (controller + routes). With `false` no panel route is registered (404); the restore loading page keeps working (meta refresh). Alias: `panel.enabled` (deprecated). Literal value only: `%env(...)%` is refused |
| `web_ui.path_prefix` | `/_site_backup` | Prefix of the panel routes (`/`, `/history`, `/create`, `/restore/{id}`, `/delete/{id}`, `/progress.json`); auto-excluded from the loading page and the setup gate. Alias: `panel.path_prefix` (deprecated). Parameter `nowo.site_backup.panel.path_prefix` keeps the value |
| `web_ui.layout_template` | `null` | Layout of the panel pages instead of `nowo_ui_kit.layouts.admin` (null = UiKit). Must render the UiKit canonical blocks; a 1.x layout without `nowo_ui_content` is bridged (deprecated). Aliases: `panel.layout_template`, `templates.panel_layout` (deprecated; the removed bundle layout maps to `null`) |
| `web_ui.guest_layout_template` | `null` | Layout of the guest pages (panel sign-in, setup wizard, setup token) instead of `nowo_ui_kit.layouts.guest`. **Renders before the app has a database**: no DB-backed Twig in it. Aliases: `setup.layout_template`, `templates.setup_layout` (deprecated) |
| `web_ui.templates.<page>` | `{}` | Per-page template override: `index`, `history`, `create`, `restore_confirm`, `delete_confirm`, `login`, `setup_wizard`, `setup_token`, `setup_done`, `restore_page` — see [TEMPLATES.md](TEMPLATES.md). Aliases: `templates.panel_index` → `index`, `panel_login` → `login`, `panel_history` → `history`, `setup_wizard`, `setup_token`, `setup_done`, `restore_page` (deprecated) |
| `backup.include_paths` | config, public, templates, … | Relative to `kernel.project_dir`. **`[]` or `["."]` = entire project** (minus `exclude_patterns` and the [secrets floor](#secrets-floor-128)). Omitting the key keeps the selective defaults (1.28+: without `.env`). |
| `backup.exclude_patterns` | cache/log/vendor/… | `fnmatch` against relative paths |
| `backup.storage_dir` | `%kernel.project_dir%/var/site-backup/archives` | Archives + `.meta.json`. v1.19+: wherever it lives inside the project it is never packed into an archive (no nested archives) nor overwritten by a restore |
| `backup.database_dump_command` | `null` | Shell command writing SQL to stdout. Built-in: `php %kernel.project_dir%/bin/console nowo:site-backup:db-dump` (see [USAGE.md](USAGE.md#built-in-database-dumper)). Used while `backup.database.dumper` is `command` |
| `backup.forbidden_paths` | `[]` | (1.28+) fnmatch patterns (project-relative) added to the [secrets floor](#secrets-floor-128): never archived, never written by a restore |
| `backup.work_dir` | `%kernel.project_dir%/var/site-backup/work` | (1.28+) Must not be a symlink and must belong to the PHP user. Root of the owner-only (`0700`) staging directories: plaintext dump, file copies, the archive being built. Each run removes its own directory in a `finally`; leftovers of killed runs are removed by the next backup and by `nowo:site-backup:cleanup`. Needs about 2× the archive size; avoid a tmpfs |
| `backup.default_format` | `tar.gz` | (1.28+) `tar.gz`, `zip` (ext-zip) or `sql.gz` (database only) for backups created without explicit options (panel, CLI) |
| `backup.compression_level` | `6` | (1.28+) 1–9 (0 = store, `tar.gz` / `zip` only). Accepts `%env(int:NAME)%`, read at run time |
| `backup.extract_limits.max_bytes` / `max_entries` / `max_ratio` | `107374182400` / `200000` / `200` | (1.28+) Verify, import, restore and drill: total uncompressed size, entry count, and size / archive ratio (only above 64 MiB). Checked before extraction, and on the bytes really written: `sql.gz` and `zip` stop at the limit, `tar.gz` checks its decompressed stream first and the extracted files after |
| `backup.preflight_disk_check` | `true` | (1.28+) Refuse to start when `work_dir` or `storage_dir` has less than ~3× the last archive free. Accepts `%env(bool:NAME)%`, read at run time |
| `backup.retention.keep_last` / `backup.retention.max_age_days` | `null` / `null` | (1.28+) Local retention of `storage_dir` after each successful backup (a backup is kept when either rule keeps it; `keep_last: 0` keeps only the new one). Both `null` = keep everything |
| `backup.lock.key` | `nowo_site_backup.operation` | (1.28+) Operation lock key (backup, delete, restore). `lock.factory` when symfony/lock is installed (use a shared store with several containers), else an `flock()` in `storage_dir`. 1.37+: the setup wizard lock uses `<key>.setup` (`.setup.lock`). See [Concurrency](CONCURRENCY.md) |
| `backup.encryption.age.binary` / `work_factor` / `max_work_factor` / `plugin` | `age` / `18` / `20` / `null` | (1.29+) age ≥ 1.3 + `age-plugin-batchpass` (in the same directory) for `tar.gz` / `sql.gz` passwords. Use an **absolute** `binary` path: a bare name is resolved once on PHP's PATH and logged; relative paths and world-writable locations are refused. `work_factor` = scrypt log2(N) when encrypting (10–22); `max_work_factor` = highest accepted when decrypting (≤ 22); `plugin` may pin the plugin (it must be the file next to the binary). See [ENCRYPTION.md](ENCRYPTION.md) |
| `backup.signing.secret_key` / `key_id` / `public_keys` / `required` | `null` / `default` / `{}` / `null` | (1.29+) Optional Ed25519 signatures (off while `secret_key` is null). Secret: base64 seed from the environment (`nowo:site-backup:signing-keygen`); `public_keys`: key id → base64 public key for verification; `required` (null = true once a key is configured): verify / import / prune refuse unsigned archives and sidecars. Enable it for remote targets other writers can reach (see [REMOTE-TARGETS.md](REMOTE-TARGETS.md)) |
| `backup.remote.flysystem_storage` | `null` | (1.29+) Service id of a Flysystem `FilesystemOperator`: registers `FlysystemRemoteTarget` as `BackupRemoteTargetInterface` |
| `backup.drill.database_url` | `null` | (1.29+) Connection of the restore drill: an account granted only on the drill schemas, whose URL database already exists. **Required to drill imported archives** (see [USAGE.md](USAGE.md#restore-drill-129)). 1.39+: resolved at runtime, so `'%env(default::BACKUP_DRILL_DATABASE_URL)%'` works: empty, blank or unset = the live account (imported archives refused); a value naming the same account as `backup.database.url` (same user, host, port and socket, whatever the database or query; `localhost`, `127.0.0.1` and a socket count as one host) is the live account too |
| `backup.drill.record_table_stats` | `false` | (1.39+) Record table statistics (`COUNT(*)` + `CHECKSUM TABLE` per table, a full read after the dump; 1.42+: also before the dump, and the rows of each table counted in the dump file, see [USAGE.md](USAGE.md#statistics-of-the-dump-snapshot-142)) on the backups built from the defaults: `nowo:site-backup:create` (`--[no-]record-table-stats` overrides it) and the panel. Needed by `nowo:site-backup:drill`. Files-only backups never record them. `CHECKSUM TABLE` takes a read lock on each live table: writes to it wait while it is read |
| `backup.drill.stats_lock_wait_timeout` | `5` | (1.39+) Seconds each table statistics query waits for a table lock (`SET SESSION lock_wait_timeout`). A table held by a long transaction or a DDL stops the statistics after this wait instead of queueing writes behind a lock request that waits up to the server default (one year). 1.40+: the backup is kept, without `table_stats` and with a warning (the restore drill refuses it). 1–31536000 |
| `backup.drill.skip_binlog` | `false` | (1.43) Keep restore drills of your own archives out of the binary log / GTID stream (binlog incrementals, replicas): every drill session (create, import and drop of the drill schema) starts with `SET SESSION sql_log_bin = 0`. The drill account needs `SESSION_VARIABLES_ADMIN`, without it the drill fails with `ERROR 1227`. That grant lets a dump set any restricted session variable (`gtid_next`: errant GTIDs), so read [SECURITY.md](SECURITY.md#restore-drills-and-the-binary-log-backupdrillskip_binlog) first. Refused for imported archives, remote archives whose signature is not verified (all remote drills when no verification key is configured), and on MariaDB servers. Only the drill's sessions are affected. It does **not** replace `log_bin_trust_function_creators` for triggers and stored functions (`ERROR 1419`). See [USAGE.md](USAGE.md#restore-drill-129). Env-only. Accepts `%env(bool:NAME)%`, read at run time |
| `backup.drill.tolerate_tables` | `[]` | (1.42+) Table patterns (`fnmatch()`: `*`, `?`, `[...]`, e.g. `http_log_*`) whose drill differences are reported as warnings (`tolerated` in the JSON report), not failures. Mainly for archives made before 1.42, whose statistics were read outside the dump snapshot (hot log / queue / telemetry tables); archives from 1.42 on compare with the dump's snapshot and should not need it. `nowo:site-backup:drill --tolerate-table` and `RemoteDrillRequest::$tolerateTables` add more. Env-only |
| `backup.drill.remote.prefix` | `''` | (1.41+) Where the built-in resolver of the remote drill looks for a backup id on `BackupRemoteTargetInterface` (`nowo:site-backup:drill <id> --remote`): `''` or a relative prefix ending with `/`. Hosts that drill plan runs alias `RemoteDrillSourceResolverInterface` instead (see [USAGE.md](USAGE.md#remote-restore-drill-141)). Remote drills always need `backup.drill.database_url`: a prefix (or a host port alias) without it fails at container build. Env-only |
| `backup.drill.remote.max_archive_bytes` | `53687091200` | (1.41+) Largest remote archive the drill downloads (50 GiB). The work directory must have 2 × the archive size free before the download, and the decompressed size before extraction; an unknown free space fails. Env-only |
| `backup.drill.remote.download_timeout` | `3600` | (1.41+) Seconds the whole download may take, opening included (1.44.3+); also the read timeout of the stream, and the limit for the sidecar. A call of your storage client that hangs is not interrupted, see [REMOTE-TARGETS.md](REMOTE-TARGETS.md#remote-restore-drill-141). 1–86400. Env-only |
| `backup.drill.remote.approval_max_ttl` | `900` | (1.41+) Longest lifetime (`expiresAt − issuedAt`) of a drill approval accepted before the escrowed archive password is read. 30–3600. Env-only |
| `backup.database.dumper` | `command` | (1.28+) `command` = `database_dump_command`; `builtin` = `mysqldump` straight into the staging file (`--result-file`, no shell), needed for table rules; adds `--set-gtid-purged=OFF` with the Oracle client |
| `backup.database.url` | `%env(default::DATABASE_URL)%` | (1.28+) Connection of the builtin dumper, the schema inspection and the `mysql` client importer. Password via `MYSQL_PWD`, never argv |
| `backup.database.binary` / `backup.database.client_binary` | `mysqldump` / `mysql` | (1.28+) Dump and client binaries (`mariadb-dump` / `mariadb` work too) |
| `backup.database.mysqlbinlog_binary` | `mysqlbinlog` | (1.36+) Oracle `mysqlbinlog` 8.0.26+ for binary log incrementals (capture and point-in-time replay); only chain backups and chain restores run it. Incrementals also need the Oracle `mysqldump` / `mysql` (see [USAGE.md](USAGE.md#incremental-backups-136)) |
| `backup.database.binlog_url` | `null` | (1.36+) Dedicated account for binlog coordinates, captures and the coordinate dumps (RELOAD, REPLICATION CLIENT, REPLICATION SLAVE on `*.*`; read on the schema). A literal `null` or `''` = `backup.database.url`. 1.39.1+: an env var that resolves empty, blank or unset (or a blank literal) is refused (`binlog account not configured`) unless `binlog_fallback_to_database_url` is `true`. Same server and database |
| `backup.database.binlog_fallback_to_database_url` | `false` | (1.39.1+) With `binlog_url` resolving empty, blank or unset at runtime: `true` uses `backup.database.url` (notice logged once per process, no password); `false` refuses. Decided at runtime (`%env(bool:…)%` allowed) |
| `backup.database.restore_url` | `null` | (1.36+) Dedicated account for chain restores (ALL on the schema, REPLICATION_APPLIER, SESSION_VARIABLES_ADMIN). A literal `null` or `''` = `backup.database.url`. 1.39.1+: an env var that resolves empty, blank or unset (or a blank literal) is refused (`restore account not configured`) unless `restore_fallback_to_database_url` is `true`. Same database |
| `backup.database.restore_fallback_to_database_url` | `false` | (1.39.1+) With `restore_url` resolving empty, blank or unset at runtime: `true` uses `backup.database.url` (notice logged once per process, no password); `false` refuses chain restores before any client process. Decided at runtime (`%env(bool:…)%` allowed) |
| `backup.database.binlog_capture` | `filtered` | (1.36+) `filtered` archives only the schema's binlog events (decoded, attributed event by event, fails closed); `raw` archives the server's binary log files (every schema and account statement: dedicated servers only, encrypt the archives) |
| `backup.database.binlog_min_expiry_seconds` | `604800` | (1.36+) `nowo:site-backup:binlog-check` warns when `binlog_expire_logs_seconds` is below this (min 3600) |
| `backup.database.skip_ssl_verify_server_cert` | `false` | (1.28+) MariaDB client only: keep TLS, skip CA verification. Accepts `%env(bool:NAME)%`, read at run time |
| `backup.database.extra_options` | `[]` | (1.28+) Extra mysqldump long options; options that write elsewhere, read credentials / files or change the dumped scope (`--result-file`, `--password`, `--defaults-*`, `--tab`, `--all-databases`, `--databases`, …, also as `--loose-…` / `_` spellings) are refused at container build. `--set-gtid-purged=OFF` is always added for Oracle clients (harmless without GTIDs) |
| `backup.database.required_tables` / `backup.database.migrations_table` | `[]` / `doctrine_migration_versions` | (1.28+) Tables a table rule can never skip nor dump without rows |
| `restore.progress_file` | `%kernel.project_dir%/var/site-backup/restore-progress.json` | Polled by the loading UI. v1.19+: excluded from archives and never overwritten by a restore, also outside `var/site-backup/` |
| `restore.protected_paths` | `.env.local`, `var/site-backup` | Never overwritten on apply (in addition to `var/site-backup/` and, v1.19+, the configured `backup.storage_dir`, `restore.progress_file`, `storage.history_file` and `setup.progress_file`) |
| `restore.stale_after_seconds` | `null` (= 2 × `process_timeout`) | (v1.19+) An *active* restore whose progress was not updated for this many seconds is treated as abandoned (worker killed / crashed mid-restore): the loading page (and its 503) stops being served, `progress.json` reports `active: false` and a new restore may start (its log records the abandoned one). `0` = never (pre-1.19: a dead worker kept the site in 503 until the progress file was edited). Since the next release a running restore writes heartbeats during archive hashing, extraction and file apply (at most every 5 s, or every third of this value when smaller), so this is the time since the last heartbeat, not the length of a single step. 1.40+: at least 2 × max(`process_timeout`, `runtime_settings.max_process_timeout`); a smaller explicit value is raised, `0` is kept |
| `storage.history_file` | `%kernel.project_dir%/var/site-backup/history.jsonl` | Backup / restore / delete history (JSON lines) shown on the panel history page. v1.19+: excluded from archives and never overwritten by a restore |
| `exclusions.paths` | `[]` | Exact request paths (`getPathInfo()`) that are never replaced by the loading page while a restore runs |
| `exclusions.path_prefixes` | `[]` | Path prefixes never replaced by the loading page nor redirected by the setup gate. `web_ui.path_prefix`, `setup.path_prefix` and (1.21) `/_wdt/`, `/_profiler/` are always added |
| `exclusions.routes` | `[]` | Route names (`_route`) never replaced by the loading page (see also the `#[ExcludeFromRestore]` attribute) |
| `exclusions.patterns` | `[]` | Path patterns: a regex when it starts with `#` or `~`, otherwise an `fnmatch` glob. With `setup.locale.in_path` ≠ `never` a `/{locale}{setup.path_prefix}` regex is added (locales are `preg_quote`d) |
| `exclusions.ips` | `[]` | Client IPs / CIDR ranges (`IpUtils::checkIp`) that keep reaching the application during a restore (ops checks) |
| `panel.enabled` / `panel.path_prefix` | — | **Deprecated aliases** of `web_ui.enabled` / `web_ui.path_prefix` (the canonical key wins when both are set) |
| `panel.layout_template` | — | **Deprecated alias** of `web_ui.layout_template` |
| `panel.row_actions_display` | `null` | **Deprecated (1.21)**: row actions follow `nowo_ui_kit.row_actions_display`. `text` \| `icon` \| `icon_text` still force the display of Verify / Restore / Delete; `kit` / `null` = UiKit |
| `panel.extra_classes.card` / `.table` / `.button` / `.input` | `''` | **Deprecated (1.21)**: bridged into `nowo_ui_kit.theme.bundles.NowoSiteBackupBundle.classes` (`card` → `card`, `table` → `table`, `input` → `input`, `button` → `btn_primary`, `btn_secondary`, `action`); your own `theme.bundles` config wins |
| `security.access_roles` | `[ROLE_ADMIN]` | REQ-UI-002: at least one role grants panel access when `allow_unauthenticated` is false |
| `security.access_checker` | `null` | Optional service id implementing `SiteBackupAccessCheckerInterface` (1.33+: receives the security token user, `null` when anonymous) |
| `security.actor_resolver` | `null` | Service id implementing `PanelActorResolverInterface` (1.35+) or the deprecated `ActorResolverInterface`: the actor recorded for panel create / delete / restore. `null` = `panel`; `Nowo\SiteBackupBundle\Security\SecurityTokenActorResolver` = the logged-in user identifier (1.33+) |
| `security.allow_unauthenticated` | `false` | DEV/DEMO only: skip Symfony role check (password gate may still apply). Configuration file only, literal `true` or `false`, or a `%parameter%` that holds one: it is read while the container is built, so `%env(bool:NAME)%` is refused, also when `access_checker` is set. Use `when@dev` or `config/packages/dev/` to set it per environment. Requires SecurityBundle when `false` and panel is enabled |
| `security.password_protection` | `true` | Ops password gate (additional to role check). Fail-closed without `password_hash` when true. Literal value only: `%env(...)%` is refused |
| `security.password_hash` | `null` | Prefer env `SITE_BACKUP_PASSWORD_HASH` |
| `security.access_gate` | `null` | Custom `PanelAccessGateInterface` (1.35+) or deprecated `SiteBackupAccessGateInterface` service (still wrapped by the login throttle / session rotation below) |
| `security.login_throttle.enabled` | `true` | (v1.17+) Per-client-IP rate limit of panel password attempts. Only while the gate reports `isProtectionEnabled()`. Exceeded → login page re-rendered with HTTP **429** + `Retry-After` and translated `panel.login.too_many_attempts`. Reset on a successful login. The session id is always rotated (`migrate(true)`) after a successful login, even when `enabled: false`. Literal value only: `%env(...)%` is refused |
| `security.login_throttle.limit` | `5` | Attempts per client IP per window (min `1`). Accepts `%env(int:NAME)%`, read at run time |
| `security.login_throttle.interval` | `15 minutes` | Window, relative date format; validated at config time |
| `security.login_throttle.policy` | `fixed_window` | `fixed_window` \| `sliding_window` |
| `security.login_throttle.limiter` | `null` | Host `RateLimiterFactoryInterface` service id (e.g. `limiter.site_backup_login` from `framework.rate_limiter`). When set, `limit` / `interval` / `policy` / `cache_pool` are ignored |
| `security.login_throttle.cache_pool` | `null` | PSR-6 pool for the built-in limiter (`nowo_site_backup.login_limiter`). `null` = `cache.rate_limiter`, else `cache.app`; none available → `LogicException` at container compile time. Use a shared pool (Redis) with several app servers |
| `templates.*` | `null` | **Deprecated (1.21)**: `restore_page`, `panel_index`, `panel_login`, `panel_history`, `setup_wizard`, `setup_done`, `setup_token` map to `web_ui.templates.*`; `panel_layout` / `setup_layout` to the `web_ui` layouts; `setup_admin` / `setup_sample` / `setup_database` have no effect (the steps render inside `setup/wizard.html.twig`) |
| `setup.setup_token` | `null` | Shared secret for `/_setup` (`?token=` or `X-Setup-Token`), also required by `/_setup/api/progress` and `/_setup/api/advance`. 1.27+ default-deny: with `null` the wizard only accepts a one-time token from `php bin/console nowo:site-backup:setup-token` (see [INSTALLATION](INSTALLATION.md#first-install-open-the-setup-wizard-default-deny-127)). Enforce a static token with `security_guard.enabled: true` |
| `setup.access_token_file` | `%kernel.project_dir%/var/site-backup/setup.token` | 1.27+: where `nowo:site-backup:setup-token` stores the SHA-256 hash (`0600`) of the one-time token; deleted when the wizard completes |
| `setup.allow_without_token` | `false` | 1.27+, **DEV/DEMO only**: with no `setup_token`, open the wizard page without a token (`api/advance` still needs one). Literal boolean; the container refuses `true` unless `kernel.debug` is true |
| `setup.token_gate.illustration` | `null` | (1.22+) Illustration of the setup-token gate, above the auth panel, rendered as `<picture>`: a WebP `<source>` + PNG/JPEG fallback `<img>` (`decoding="async"`, `fetchpriority="high"`), sized by a CSP-nonce `<style>`. String shorthand = `src` (asset path, resolved with `asset()`); full form `{ src, webp, width, height, alt }`: `webp` = WebP `<source>` asset path, `true` = `src` with a `.webp` extension, `null` / `false` (default) = no WebP source (1.22.1; 1.22.0 derived it by default); `width` / `height` = intrinsic size (reserve the layout box); `alt` = translation key or text of `token_gate.translation_domain` (default `setup.token.illustration_alt`) |
| `setup.token_gate.howto_steps` | `['setup.token.step_env', 'setup.token.step_url', 'setup.token.step_header']` | (1.22+) Steps of the "Where do I find the token?" `<details>` disclosure: translation keys or already translated texts of `token_gate.translation_domain`, rendered with `%path%` = `<setup prefix>?token=…`. `[]` = no disclosure |
| `setup.token_gate.translation_domain` | `NowoSiteBackupBundle` | (1.22+) Domain of the illustration alt text and the how-to steps (e.g. `messages` to reuse the host copy) |
| `setup.enabled` | `true` | Register the setup wizard (controller, routes, request gate). `false` = no `/_setup` routes. Literal value only: `%env(...)%` is refused |
| `setup.brand_name` | `Site Setup` | Brand shown in the wizard title / header |
| `setup.path_prefix` | `/_setup` | Wizard URL prefix; drives imported setup routes + site-gate exclusions |
| `setup.locale.in_path` | `never` | `never` \| `always` \| `both` — locale prefix on setup URLs (AuthKit-style) |
| `setup.locale.default` | `en` | Default `{_locale}` for localized setup routes |
| `setup.locale.enabled` | `[en]` | Allowed locale codes. A list, or a parameter / env var holding one (`'%kernel.enabled_locales%'`, `'%app.locales%'`, `'%env(json:APP_LOCALES)%'`) — see [Setup locales from a parameter or env var](#setup-locales-from-a-parameter-or-env-var) |
| `setup.locale.unlocalized` | `redirect` | When `in_path: both`: `serve` or `redirect` bare `/_setup`. With `serve`, `UnlocalizedDefaultLocaleSubscriber` re-applies `setup.locale.default` each request (stale route-cache / image-vs-runtime env). |
| `setup.layout_template` | — | **Deprecated alias** of `web_ui.guest_layout_template` |
| `setup.progress_storage` | `filesystem` | `filesystem` (JSON `setup.progress_file`) \| `doctrine` (DBAL `progress_table`) \| `chain` (JSON + DB, prefer DB on load) \| `cache` (PSR-6 pool) \| `cache_doctrine` (cache + DB, prefer DB on load) |
| `setup.progress_table` | `nowo_site_backup_setup_progress` | DBAL table for doctrine/chain (runtime DDL — not Symfony Migrations) |
| `setup.progress_step_rows` | `true` | Upsert per-step journal when doctrine/chain (disabled automatically for filesystem) |
| `setup.progress_steps_table` | `nowo_site_backup_setup_step` | Per-step journal table (`profile` + `step_id` PK) |
| `setup.progress_cache_pool` | `cache.app` | PSR-6 pool service id when `progress_storage` is `cache` / `cache_doctrine` (e.g. a Redis pool shared by several app servers) |
| `setup.progress_cache_key` | `nowo_site_backup.setup_progress` | Cache item key for `cache` / `cache_doctrine` |
| `setup.progress_cache_ttl` | `86400` | Cache item TTL in seconds (min `60`) |
| `setup.required_marker_file` | `%kernel.project_dir%/var/site-backup/setup.required` | Marker that forces the wizard (written after a restore when `trigger_after_restore` is on) |
| `setup.done_marker_file` | `%kernel.project_dir%/var/site-backup/setup.done` | Marker written by the `marker` step (`write_done: true`) |
| `setup.reopened_marker_file` | `null` | (v1.32+) Default `null`: `setup.reopened` in the directory of `done_marker_file`. Written by `SetupWizardReopener` when it re-opens a done instance; while it exists the wizard leaves out `admin_user`, `database_url`, `bootstrap_mode` and `sql_file`. Removed on completion or by `setup-reset --initial`. Keep it beside `setup.done`, on shared or persistent storage (local file; a new node or a `var/` wipe during a reopen looks like an initial install) |
| `setup.require_done_marker` | `false` | Missing `setup.done` forces the wizard. Accepts `%env(bool:NAME)%`, read at run time |
| `setup.short_circuit_when_done` | `true` | Skip all need detectors when `setup.done` exists or durable store `isDone()` (perf; set `false` to re-evaluate host detectors after done). Accepts `%env(bool:NAME)%`, read at run time |
| `setup.gate` | `all` | (v1.31+) Who the site gate redirects while setup is required: `all` (every visitor) or `guests_and_admins` (signed-in users without `gate_admin_role` keep browsing; the listener then runs at priority 7, after the firewall; needs security-bundle, else everyone counts as a guest). See [SECURITY](SECURITY.md#gate-audience-setupgate-131) |
| `setup.gate_admin_role` | `ROLE_ADMIN` | (v1.31+) With `gate: guests_and_admins`, the `is_granted()` attribute whose holders are still redirected |
| `setup.reopen_when_detector_requires` | `false` | (v1.15+) Accepts `%env(bool:NAME)%`, read at run time. With `short_circuit_when_done`, still run detectors; if one requires setup, clear `setup.done` + durable `clearDone()` + reset progress so the wizard re-opens. **Cost:** one detector pass on every request (the built-in Doctrine detectors reuse a healthy answer for `worker_memo.schema_probe_ttl`; host detectors must stay cheap). Since 1.32 (IN-L2) only the site gate re-opens (main `GET` / `HEAD`), a throwing detector counts as not required, and `doctrine_connect` / `doctrine_schema_empty` never re-open a done instance |
| `setup.worker_memo.schema_probe_ttl` | `60` | (v1.16+) Seconds a **positive** answer is reused per worker (survives `kernel.reset`): cold-start `schemaExists()`, `doctrine_connect` (DB reachable), `doctrine_schema_empty` (tables present). Negative answers are never cached. `0` = probe every time. Literal value only: `%env(...)%` is refused |
| `setup.worker_memo.progress_ddl_ttl` | `3600` | (v1.16+) Seconds the Doctrine progress / step-journal `CREATE TABLE IF NOT EXISTS` is remembered across requests (a dropped table is still re-created on the first failing query). `0` = once per request (pre-1.16). Literal value only: `%env(...)%` is refused |
| `setup.durable_done.enabled` | `false` | Register `SetupDbDoneRedirectSubscriber`; host replaces `DurableSetupDoneStoreInterface` alias. Literal value only: `%env(...)%` is refused |
| `setup.durable_done.redirect_target` | `/` | Redirect when durable done closes the wizard |
| `setup.cold_start.enabled` | `false` | Register cold-start schema gate subscriber + checker. Literal value only: `%env(...)%` is refused |
| `setup.cold_start.stop_propagation` | `true` | Stop `kernel.request` propagation after redirect / on safe paths |
| `setup.cold_start.safe_path_prefixes` | `/health/`, `/api/`, `/_wdt`, … | Allowed without redirect when schema missing |
| `setup.cold_start.require_application_tables` | `true` | An empty MySQL schema (only `nowo_site_backup_*` tables) stays cold-start until migrations create application tables |
| `setup.cold_start.mysql_host` / `setup.cold_start.mysql_port` / `setup.cold_start.mysql_user` / `setup.cold_start.mysql_password` / `setup.cold_start.mysql_database` | `null` / `3306` / `null` / `null` / `null` | Optional PDO fallback when DBAL is unavailable. Env vars work (e.g. `mysql_port: '%env(int:DATABASE_PORT)%'`) |
| `setup.progress_file` | `%kernel.project_dir%/var/site-backup/setup-progress.json` | JSON progress when filesystem/chain. v1.19+: excluded from archives and never overwritten by a restore |
| `setup.detectors.incomplete_progress` | `true` | Gate when progress phase is running/waiting/failed |
| `setup.detectors.marker` | `true` | `MarkerFileDetector`: `setup.required` present (or `setup.done` missing with `require_done_marker`) |
| `setup.detectors.doctrine_connect` | `false` | Require setup while the DBAL connection cannot connect |
| `setup.detectors.doctrine_schema_empty` | `false` | Require setup while the database has no application tables |
| `setup.php_binary` | `php` | PHP CLI used by console-based steps (`database_create`, `migrations`, `cache_clear`, `console`, `sample_data`). Use a real CLI binary next to a static FrankenPHP build |
| `setup.admin_provisioner` | `null` | Service id implementing `AdminAccountProvisionerInterface` (1.35+) or the deprecated `AdminUserProvisionerInterface` (`admin_user` step); `null` = `NullAdminUserProvisioner` |
| `setup.dbal_connection` | `doctrine.dbal.default_connection` | DBAL connection service id of the setup progress storages and step journal, the `doctrine_connect` / `doctrine_schema_empty` detectors, the `sql_file` import (the seeds go into this connection's database) and the cold-start gate (1.35+); `console` steps keep the host's own Doctrine setup. The default is ignored without DoctrineBundle; another id must exist (the build fails otherwise) |
| `setup.trigger_after_restore` | `true` | After a successful restore write `setup.required` with `post_restore_profile` so the wizard finishes the DB bootstrap. Accepts `%env(bool:NAME)%`, read at run time |
| `setup.post_restore_profile` | `post_restore` | Profile used after a restore |
| `setup.default_profile` | `fresh_install` | Profile used when none is requested / stored. Must be a key of `setup.profiles` (container compile fails otherwise) — see [Profiles](#profiles-req-cfg-001) |
| Custom setup-need detectors | — | `#[AsSetupNeedDetector]` + `SetupNeedDetectorInterface` → tag `nowo.site_backup.setup_need_detector`. Distinct from tab `checker:` / `SetupTabCheckerInterface`. |
| `setup.advance_mode` | `automatic` | `automatic` \| `manual` — chain auto tabs vs one Continuar per auto tab (CLI always chains) |
| `setup.profiles.*.advance_mode` | inherit | Optional per-profile override |
| `setup.profiles` / `setup.profiles.*.steps` | `fresh_install`, `post_restore`, `full_database`, `minimal` | Profiles keyed by name; `steps` is the legacy ordered step list (ignored when `tabs` is non-empty). Keys below |
| `setup.profiles.*.tabs` | `[]` | Preferred ordered flow (checker/runner; optional `template` — prefer bundle `@NowoSiteBackupBundle/...` or omit); when non-empty, ignores `steps`. Keys below |
| `setup.profiles.fresh_install` | includes `bootstrap_mode` + optional full SQL | Guided vs full dump; see [SETUP-WIZARD.md](SETUP-WIZARD.md) |

### Setup locales from a parameter or env var

Keep one locale list in the host and pass it to the setup wizard:

```yaml
nowo_site_backup:
    setup:
        locale:
            in_path: both
            enabled: '%kernel.enabled_locales%'    # framework.enabled_locales, or '%app.locales%'
            # enabled: '%env(json:APP_LOCALES)%'   # APP_LOCALES='["en","es"]' (or '%env(csv:APP_LOCALES)%' with APP_LOCALES=en,es)
```

Parameters are resolved when the container is built (`nowo.site_backup.setup.locale.enabled` holds the resolved list).
An env var is read at runtime: the setup routes (`{_locale}` requirement, built with the route cache), the setup gates,
the exclusion matcher (`/{locale}{setup.path_prefix}` pattern) and `bump_time_limit` get it through factories. Values
are trimmed and de-duplicated. Any other option may be a build-time parameter too: `prepend()` only processes
`css_framework` and `panel.extra_classes`.

### Setup step / tab keys

Each entry of `setup.profiles.*.steps` and `setup.profiles.*.tabs` (and the nested `tabs.*.runner`) accepts:

| Key | Applies to | Notes |
| --- | --- | --- |
| `type` | all | Required for steps / tabs (`runner.type` optional): `requirements`, `bootstrap_mode`, `database_url`, `database_create`, `cache_clear`, `schema_update`, `migrations`, `sql_file`, `console`, `admin_user`, `sample_data`, `marker`, or `custom` (tab with `checker` / `runner`) |
| `id` / `label` | all | Step id (default `<type>_<index>`) and label / translation id (default per type) |
| `command` | `console` | Console command (string or list of arguments) |
| `commands` | `sample_data` | List of console commands |
| `when` | `sample_data` | `opt_in` (default: the operator chooses load / skip); any other value loads without asking |
| `paths` | `sql_file`, `bootstrap_mode` | SQL files (relative to the project dir) |
| `if_exists` | `sql_file` | Skip silently when no file exists (default `false`) |
| `importer` | `sql_file` | (1.28+) `pdo` (default, the whole file through DBAL) or `client` (streamed through the `mysql` client of `backup.database.*`; for large dumps) |
| `roles` | `admin_user` | Roles of the created admin (default `[ROLE_SUPER_ADMIN]`) |
| `skip_if_admin_exists` | `admin_user` | Default `true` |
| `extensions` / `writable` / `require_tar` | `requirements` | PHP extensions (default `[json, pdo]`), writable dirs (default `[var]`), require `tar` (default `true`) |
| `optional` | `database_url` | Default `true` |
| `write_done` | `marker` | Write `setup.done` (default `true`) |
| `when_answer` | all | Map answer key => required value; the step is skipped unless all match |
| `checker` | tabs | Service id / FQCN implementing `SetupTabCheckerInterface` |
| `template` | tabs | Twig template for a custom `waiting_input` UI |
| `label_domain` / `description` | tabs | Translation domain (default `NowoSiteBackupBundle`) and subtitle translation id |
| `runner` | tabs | Nested step config (same keys) executed by a `custom` tab |

## Secrets floor (1.28+)

Owner decision: no secret ever goes into an archive; keys and passwords are kept apart from the backups. These paths
are skipped while files are collected (also when a symlink points at them), the final file list is checked again
before anything is packed (`SecretsInArchiveException`), and a restore never writes them, even from an older archive:

- every `.env*` file at any depth, except the committed templates `.env.dist` / `.env.example` at the project root;
- `config/secrets/**` (Symfony vault, incl. decrypt keys), `var/secrets/**` (Halite / doctrine-encrypt keys),
  `config/jwt/**`;
- every `*.key`, `*.pem`, `*.p12`, `*.pfx`, `*.jks`, `id_rsa*`, `id_ed25519*` under the project;
- `auth.json`, `.npmrc`, `.git-credentials`, `.netrc`, `.pgpass`, `.my.cnf` at any depth.

Matching is case-insensitive. Hosts cannot remove entries; `backup.forbidden_paths` adds more. The database dump is
not scrubbed: use table rules (structure only) for tables holding sessions, tokens or queued messages.

## Profiles (REQ-CFG-001)

The setup wizard is the bundle's multi-config surface: canonical keys `setup.default_profile` + `setup.profiles`
(REQ-CFG-001, nested feature node). Backup / restore state is global and has no profiles.

| Key | Role |
| --- | --- |
| `setup.profiles` | Map of named profiles (stable public names). Each profile is a complete flow: `tabs` (preferred) or legacy `steps`, plus an optional `advance_mode`. **Declaring the map replaces the bundle defaults** (`fresh_install`, `post_restore`, `full_database`, `minimal`): copy the ones you still use. |
| `setup.default_profile` | Profile used when nothing else selects one. It **must** be a key of `setup.profiles`: the container refuses to compile otherwise (`Invalid nowo_site_backup.setup.default_profile "x": it must be a key of nowo_site_backup.setup.profiles (defined: …)`). Not checked while `setup.enabled` is false. |
| `setup.post_restore_profile` | Profile written into `setup.required` after a restore (`trigger_after_restore`). An unknown name falls back to the resolution below. |

**Runtime selection** (`SetupOrchestrator::resolveProfileName()`), first match wins:

1. an explicit, existing name — `?profile=…` on the wizard (only before a run started), `--profile=…` on
   `nowo:site-backup:setup`, the `profile` field of `POST /_setup/api/advance`;
2. the profile recorded in `var/site-backup/setup.required` (e.g. `post_restore` after a restore);
3. the profile of the stored, unfinished progress;
4. `setup.default_profile`.

There are no legacy synonym keys (`default_config` / `configs`) and no flat (profile-less) setup layout to normalize.

```yaml
nowo_site_backup:
    setup:
        default_profile: cloud
        profiles:
            cloud:                     # used by default
                advance_mode: manual
                tabs:
                    - { type: requirements }
                    - { type: database_create }
                    - { type: migrations }
                    - { type: admin_user }
                    - { type: marker, write_done: true }
            post_restore:              # kept: setup.post_restore_profile
                steps:
                    - { type: database_create }
                    - { type: sql_file, paths: [var/site-backup/last-restore-dump.sql], if_exists: true }
                    - { type: migrations }
                    - { type: marker, write_done: true }
```

Step and tab keys: [Setup step / tab keys](#setup-step--tab-keys); the stock profiles and the wizard flow:
[SETUP-WIZARD.md](SETUP-WIZARD.md#profiles).

## Timeouts (REQ-RUNTIME-001)

Every subprocess the bundle starts runs under `process_timeout` (default **600 s**) as both the Symfony `Process`
timeout and idle timeout:

| Subprocess | Started by |
| --- | --- |
| `backup.database_dump_command` (`sh -c "… > dump.sql"`) | `nowo:site-backup:create`, panel *Create* |
| `mysqldump` / `mariadb-dump` | `nowo:site-backup:db-dump` (usually as the dump command above) |
| `tar -czf` / `tar -xzf` | backup creation / restore extraction |
| `php bin/console …` | setup steps `database_create`, `migrations`, `schema_update`, `cache_clear`, `console`, `sample_data` |

On expiry the whole process tree of `tar`, the dump shell and console steps is killed (descendants first — e.g. `mysqldump` under the dump shell — then the
process itself, SIGKILL; descendants are found through `/proc` on Linux) and the operation fails with a controlled
error: `Database dump timed out after N seconds (process_timeout).` for the dump (the message never repeats the
configured command, which may carry credentials), Symfony's `ProcessTimedOutException` for `tar` and console steps
(the setup step is marked failed). No partial archive is published.

Keep the deadlines layered, innermost first (raise them together):

| Layer | Must be |
| --- | --- |
| `process_timeout` | the operation deadline |
| PHP `max_execution_time` (or `bump_time_limit_seconds` with `bump_time_limit: true`) | **greater** than `process_timeout` |
| Reverse proxy / Caddy `servers.timeouts.write` | **greater** than the PHP limit |
| FrankenPHP `max_wait_time` | short (e.g. 30 s): caps the wait for a free PHP thread |

The nested `nowo:site-backup:db-dump` gets the same `process_timeout`; the outer dump shell's deadline kills it (and
`mysqldump`) when it fires. Long restores are best run from the CLI (`nowo:site-backup:restore`), which no HTTP
deadline bounds. FrankenPHP demo values: [DEMO-FRANKENPHP.md](DEMO-FRANKENPHP.md#timeout-hierarchy-req-runtime-001).

## Runtime settings (REQ-RUNTIME-004)

1.40+. Five settings can change while the application runs, from the environment **or** from a database, without a cache clear or a worker restart. The bundle reads them through one port, `Nowo\SiteBackupBundle\Settings\SiteBackupConfigProviderInterface`, and asks it on every use (each subprocess, each backup, each retention pass, each statistics query). Nothing is decided when the container is built, and nothing is memoized across requests (FrankenPHP worker).

| Provider | When | Reads |
| --- | --- | --- |
| `ConfiguredSiteBackupConfigProvider` | default (`runtime_settings.source: config`) | The bundle configuration. An `%env()%` value is resolved at runtime: `process_timeout: '%env(int:SITE_BACKUP_PROCESS_TIMEOUT)%'` now gives its value (before 1.40 a compile-time cast gave 0, clamped to 30). The values are byte-for-byte the 1.39 ones. |
| `InstanceSettingsSiteBackupConfigProvider` | `runtime_settings.source: instance_settings` (needs `nowo-tech/instance-settings-bundle` ^1.25, registered) | The `site_backup` Instance Settings section, field by field over the configuration: an empty field keeps the configured value. A store that cannot be read (no database yet, a restore replacing it) logs a warning with the exception class only, on the `site_backup` channel, and the configuration applies. |
| your own service | alias the port in your `services.yaml` | Anything: `Nowo\SiteBackupBundle\Settings\SiteBackupConfigProviderInterface: '@App\Backup\MySettings'`. Return a `SiteBackupConfig`; do not memoize across requests, or reset with `kernel.reset`. |

The bundle validates every value it receives, whatever the provider (a provider is never trusted):

- `process_timeout` is clamped to 30–604800 and `stats_lock_wait_timeout` to 1–31536000. An unreadable value keeps the configured one. The rejected keys are logged; their values never are.
- The retention deletes backups, so it **fails closed**. A negative or unreadable `keep_last` / `max_age_days` turns the whole retention off for that backup, nothing is deleted, and `SiteBackup: backup.retention is invalid …; nothing was deleted.` is logged.

Values from a provider are bounded by the configuration (audits ZFL and ZFL-v). A bounded value is reported in the settings warning by its key:

- **`process_timeout`, every provider.** The value is capped at the env-only `runtime_settings.max_process_timeout`, which defaults to the configured `process_timeout`. This applies to the configured provider, Instance Settings and a host alias alike (`BoundedSiteBackupConfigProvider` decorates the port). So by default a provider can only lower the timeout.
- **Lock TTL.** The shared operation / setup lock TTL is computed at every acquire and refresh as max(4 × max(configured, ceiling) + 300 s, 4 × timeout in use + 300 s).
- **Stale-restore window.** It is computed from the configuration only, never from a store, as max(`restore.stale_after_seconds`, 2 × max(configured timeout, ceiling)). The restore gate runs on every request while the database is being replaced, so it must not read a store. An explicit window smaller than that is raised; `0` (never stale) is kept. No subprocess outlives its lock or its window.
- **`retention_keep_last` / `retention_max_age_days`, from a store.** These go through `SiteBackupConfig::with()`:
  - With a configured rule, a stored rule is raised to at least that rule, and at least 1. A store can only keep more.
  - With no configured rule (the default, which deletes nothing), a stored rule is ignored, unless the env-only `runtime_settings.allow_store_retention: true` is set. Only then can a store enable a retention, minimum 1, where 1 keeps only the newest backup.
- **`drill_stats_lock_wait_timeout`, from a store.** It is capped at the configured value (default 5 s). A store can shorten the table lock wait of the statistics, never lengthen the write stall (ZFF-L3).

**Env-only.** Every other setting is env-only and never comes from a database. This covers:

- the connection URLs and their credentials;
- the backup signing key;
- the panel password hash and the setup token. The panel and the setup wizard must work while the database is missing or being restored;
- every security switch: the password gate, the login throttle, the production guard and the extract limits;
- compile-time wiring: the dumper, the storage and work directories, the remote target and the locales;
- the setup-phase TTLs, which are needed before the database exists;
- `restore.stale_after_seconds`. The restore loading page reads it while the database is being replaced, so a database read there could hang on a table lock. The window is computed from the configuration only (an env placeholder is resolved at runtime), and it covers the timeout ceiling.

The Instance Settings section has no field for these settings, and the provider reads only the five runtime keys. A value stored under any other key is ignored.

**Outbound endpoints (rule 8).** No URL or host the bundle connects to can come from a database. The MySQL / MariaDB URLs and the Flysystem remote target are env-only. The URLs you configure are trusted as before, and there is no database-sourced endpoint to guard. A future runtime endpoint would get an env-only allowlist first.

**Secrets (rule 7).** No secret is served from a database. The secrets of the bundle (connection passwords, the signing key, the password hash, the setup token) stay in the environment. Archive passwords are per-operation input, never configuration. `SiteBackupConfig` holds no secret, so dumps, `json_encode()` and logs of it are safe.

The declared list below is also `Nowo\SiteBackupBundle\Settings\SiteBackupSettings::settings()` (key, type, default, secret, env-only, configuration path, environment variable), so a host can build a settings screen or seed values. A test keeps this table and the code in sync. For runtime settings, the key is the Instance Settings field (`site_backup.<key>`); for env-only settings, it is the configuration path.

| Key | Type | Default | Secret | Env-only | Config path | Env |
| --- | --- | --- | --- | --- | --- | --- |
| `process_timeout` | int | `600` | no | no | `process_timeout` | — |
| `retention_keep_last` | int | `null` | no | no | `backup.retention.keep_last` | — |
| `retention_max_age_days` | int | `null` | no | no | `backup.retention.max_age_days` | — |
| `drill_record_table_stats` | bool | `false` | no | no | `backup.drill.record_table_stats` | — |
| `drill_stats_lock_wait_timeout` | int | `5` | no | no | `backup.drill.stats_lock_wait_timeout` | — |
| `runtime_settings.source` | string | `config` | no | yes | `runtime_settings.source` | — |
| `runtime_settings.max_process_timeout` | int | `null` | no | yes | `runtime_settings.max_process_timeout` | — |
| `runtime_settings.allow_store_retention` | bool | `false` | no | yes | `runtime_settings.allow_store_retention` | — |
| `backup.database.url` | url | `%env(default::DATABASE_URL)%` | yes | yes | `backup.database.url` | `DATABASE_URL` |
| `backup.database.binlog_url` | url | `null` | yes | yes | `backup.database.binlog_url` | — |
| `backup.database.binlog_fallback_to_database_url` | bool | `false` | no | yes | `backup.database.binlog_fallback_to_database_url` | — |
| `backup.database.restore_url` | url | `null` | yes | yes | `backup.database.restore_url` | — |
| `backup.database.restore_fallback_to_database_url` | bool | `false` | no | yes | `backup.database.restore_fallback_to_database_url` | — |
| `backup.drill.database_url` | url | `null` | yes | yes | `backup.drill.database_url` | — |
| `backup.drill.skip_binlog` | bool | `false` | no | yes | `backup.drill.skip_binlog` | — |
| `backup.drill.tolerate_tables` | list | `[]` | no | yes | `backup.drill.tolerate_tables` | — |
| `backup.drill.remote.prefix` | string | `` | no | yes | `backup.drill.remote.prefix` | — |
| `backup.drill.remote.max_archive_bytes` | int | `53687091200` | no | yes | `backup.drill.remote.max_archive_bytes` | — |
| `backup.drill.remote.download_timeout` | int | `3600` | no | yes | `backup.drill.remote.download_timeout` | — |
| `backup.drill.remote.approval_max_ttl` | int | `900` | no | yes | `backup.drill.remote.approval_max_ttl` | — |
| `setup.cold_start.mysql_host` | string | `null` | no | yes | `setup.cold_start.mysql_host` | `MYSQL_HOST` |
| `setup.cold_start.mysql_port` | int | `3306` | no | yes | `setup.cold_start.mysql_port` | — |
| `setup.cold_start.mysql_user` | string | `null` | no | yes | `setup.cold_start.mysql_user` | `MYSQL_USER` |
| `setup.cold_start.mysql_password` | string | `null` | yes | yes | `setup.cold_start.mysql_password` | `MYSQL_PASSWORD` |
| `setup.cold_start.mysql_database` | string | `null` | no | yes | `setup.cold_start.mysql_database` | `MYSQL_DATABASE` |
| `backup.signing.secret_key` | string | `null` | yes | yes | `backup.signing.secret_key` | `SITE_BACKUP_SIGNING_KEY` |
| `backup.signing.key_id` | string | `default` | no | yes | `backup.signing.key_id` | `SITE_BACKUP_SIGNING_KEY_ID` |
| `backup.signing.public_keys` | map | `[]` | no | yes | `backup.signing.public_keys` | — |
| `backup.signing.required` | bool | `null` | no | yes | `backup.signing.required` | — |
| `security.password_hash` | string | `null` | yes | yes | `security.password_hash` | `SITE_BACKUP_PASSWORD_HASH` |
| `setup.setup_token` | string | `null` | yes | yes | `setup.setup_token` | `SITE_SETUP_TOKEN` |
| `security.password_protection` | bool | `true` | no | yes | `security.password_protection` | — |
| `security.allow_unauthenticated` | bool | `false` | no | yes | `security.allow_unauthenticated` | — |
| `security.login_throttle.enabled` | bool | `true` | no | yes | `security.login_throttle.enabled` | — |
| `security.login_throttle.limit` | int | `5` | no | yes | `security.login_throttle.limit` | — |
| `security.login_throttle.interval` | string | `15 minutes` | no | yes | `security.login_throttle.interval` | — |
| `security_guard.enabled` | bool | `false` | no | yes | `security_guard.enabled` | — |
| `security_guard.app_secret` | string | `null` | yes | yes | `security_guard.app_secret` | `APP_SECRET` |
| `security_guard.app_secret_min_length` | int | `16` | no | yes | `security_guard.app_secret_min_length` | — |
| `setup.allow_without_token` | bool | `false` | no | yes | `setup.allow_without_token` | — |
| `backup.extract_limits.max_bytes` | int | `107374182400` | no | yes | `backup.extract_limits.max_bytes` | — |
| `backup.extract_limits.max_entries` | int | `200000` | no | yes | `backup.extract_limits.max_entries` | — |
| `backup.extract_limits.max_ratio` | int | `200` | no | yes | `backup.extract_limits.max_ratio` | — |
| `restore.stale_after_seconds` | int | `null` | no | yes | `restore.stale_after_seconds` | — |
| `setup.progress_cache_ttl` | int | `86400` | no | yes | `setup.progress_cache_ttl` | — |
| `setup.worker_memo.schema_probe_ttl` | int | `60` | no | yes | `setup.worker_memo.schema_probe_ttl` | — |
| `setup.worker_memo.progress_ddl_ttl` | int | `3600` | no | yes | `setup.worker_memo.progress_ddl_ttl` | — |
| `bump_time_limit` | bool | `false` | no | yes | `bump_time_limit` | — |
| `bump_time_limit_seconds` | int | `null` | no | yes | `bump_time_limit_seconds` | — |
| `backup.database.dumper` | string | `command` | no | yes | `backup.database.dumper` | — |
| `backup.storage_dir` | string | `%kernel.project_dir%/var/site-backup/archives` | no | yes | `backup.storage_dir` | — |
| `backup.work_dir` | string | `%kernel.project_dir%/var/site-backup/work` | no | yes | `backup.work_dir` | — |
| `backup.remote.flysystem_storage` | string | `null` | no | yes | `backup.remote.flysystem_storage` | — |
| `setup.locale.enabled` | list | `["en"]` | no | yes | `setup.locale.enabled` | — |

```yaml
# Opt in to the database source (InstanceSettings bundle installed and registered):
nowo_site_backup:
    runtime_settings:
        source: instance_settings
```

## FormKit profile (REQ-TWIG-005)

The panel and setup wizard forms are Symfony Form Types built with FormKit (`#[FormKitConfig('site_backup')]`), rendered
with `form_start` / the `{% for child in form %}{% if not child.rendered %}{{ form_row(child) }}{% endif %}{% endfor %}`
loop / `form_end` — never raw `<form>` / `<input>` (keep it that way in overrides). Their field options come from the
FormKit profile `nowo_form_kit.profiles.site_backup`, which the bundle prepends when FormKitBundle is registered:

```yaml
nowo_form_kit:
    profiles:
        site_backup:
            alias: site_backup
            translation_domain: NowoSiteBackupBundle
            auto_placeholder: false   # the forms set their placeholders / help explicitly
            auto_help: false
```

Define `profiles.site_backup` in your own `nowo_form_kit` config to theme the forms (for example
`defaults: { attr: { class: 'form-control' } }` or `field_types`); the bundle then does not prepend its default. The
stock profile adds no classes: the host form theme and the UiKit scaffolds style the rows.

## Example

```yaml
nowo_site_backup:
    setup:
        durable_done:
            enabled: true
            redirect_target: '/'
        cold_start:
            enabled: true
            mysql_host: '%env(MYSQL_HOST)%'
            mysql_port: 3306
            mysql_user: '%env(MYSQL_USER)%'
            mysql_password: '%env(MYSQL_PASSWORD)%'
            mysql_database: '%env(MYSQL_DATABASE)%'
    process_timeout: 900
    backup:
        # Selective paths (default behaviour when the key is omitted):
        include_paths: [config, public/uploads, templates, src, composer.json]
        # Or back up the whole project and only skip noise:
        # include_paths: []
        # exclude_patterns: [tmp/*, .pnpm-store/*, .phpunit.cache/*, var/*]
        # Built-in dumper (DATABASE_URL, password via MYSQL_PWD):
        database_dump_command: 'php %kernel.project_dir%/bin/console nowo:site-backup:db-dump --no-debug'
    bump_time_limit: true          # setup + panel requests get set_time_limit(process_timeout)
    security_guard:
        enabled: true
        forbidden_setup_tokens: ['app-local-setup']           # the value in your .env.dist
        forbidden_password_hashes: ['$2y$12$…local-dev-hash…']
    restore:
        protected_paths: ['.env.local', 'var/site-backup', 'config/secrets']
    exclusions:
        paths: ['/health']
        path_prefixes: ['/api/health']
```
