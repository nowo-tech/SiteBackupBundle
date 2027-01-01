# Usage

## Table of contents

- [Create an integral backup](#create-an-integral-backup)
- [Verify integrity](#verify-integrity)
- [Restore without breaking the site](#restore-without-breaking-the-site)
  - [Exclude routes during restore](#exclude-routes-during-restore)
- [Admin panel](#admin-panel)
  - [Login throttle and session rotation](#login-throttle-and-session-rotation)
- [Setup wizard](#setup-wizard)
- [Twig helpers](#twig-helpers)
- [Web UI on the UiKit page contract (REQ-UI-003, 1.21+)](#web-ui-on-the-uikit-page-contract-req-ui-003-121)
  - [Overriding a page](#overriding-a-page)
  - [Translations](#translations)
- [Backup options, formats and table rules (1.28+)](#backup-options-formats-and-table-rules-128)
  - [Host cron recipe](#host-cron-recipe)
  - [Messenger recipe](#messenger-recipe)
  - [Retention](#retention)
    - [Suspending the retention (1.44+)](#suspending-the-retention-144)
  - [Large databases](#large-databases)
  - [Restore drill (1.29+)](#restore-drill-129)
    - [Statistics of the dump snapshot (1.42+)](#statistics-of-the-dump-snapshot-142)
  - [Remote restore drill (1.41+)](#remote-restore-drill-141)
- [Incremental backups (1.36+)](#incremental-backups-136)
  - [Prerequisites](#prerequisites)
  - [Accounts and MySQL grants](#accounts-and-mysql-grants)
  - [Capture modes: filtered (default) and raw](#capture-modes-filtered-default-and-raw)
  - [Taking a chain](#taking-a-chain)
  - [Chain restore](#chain-restore)
  - [Import, retention and remote copies](#import-retention-and-remote-copies)
- [Built-in database dumper](#built-in-database-dumper)
- [Database import note](#database-import-note)
- [Standard host and DDD host](#standard-host-and-ddd-host)
  - [Standard host](#standard-host)
  - [DDD host](#ddd-host)

## Create an integral backup

```bash
php bin/console nowo:site-backup:create -l "before-release"
```

The archive contains:

1. Files under configured `include_paths` (minus excludes)
2. Optional `database/dump.sql` when `database_dump_command` is set
3. `MANIFEST.json` with SHA-256 per file

Sidecar metadata: `var/site-backup/archives/<id>.meta.json`.

## Verify integrity

```bash
php bin/console nowo:site-backup:verify <id>
```

Checks archive SHA-256 and every MANIFEST entry after a temp extract.

## Restore without breaking the site

```bash
php bin/console nowo:site-backup:restore <id> -y
```

Flow:

1. Mark restore **active** (progress JSON) → visitors see the **loading page** (HTTP 503)
2. Verify integrity
3. Extract to a staging directory
4. Apply files with near-atomic replace; skip `protected_paths` and `var/site-backup/`
5. Copy DB dump (if any) to `var/site-backup/last-restore-dump.sql` for a controlled import
6. Mark restore **completed**

The loading page is rendered from **bundle Twig templates** and polls `/_site_backup/progress.json`, so a mid-restore filesystem swap does not blank the UI.

### Exclude routes during restore

```php
use Nowo\SiteBackupBundle\Attribute\ExcludeFromRestore;

#[ExcludeFromRestore]
class HealthController
{
}
```

Or configure `exclusions.paths` / `path_prefixes` / `routes` / `ips`.

## Admin panel

Open `/_site_backup`. By default the panel requires Symfony Security (`access_roles: [ROLE_ADMIN]`) unless `security.allow_unauthenticated: true` (demos only). The ops **password gate** is an **additional** layer when `password_protection` is true.

```yaml
nowo_site_backup:
    security:
        access_roles: [ROLE_ADMIN]
        access_checker: null
        allow_unauthenticated: false
        password_protection: true
        password_hash: '%env(SITE_BACKUP_PASSWORD_HASH)%'
        login_throttle:            # v1.17+, defaults shown
            enabled: true
            limit: 5
            interval: '15 minutes'
            policy: fixed_window
            limiter: null          # or a host limiter, e.g. limiter.site_backup_login
            cache_pool: null       # null = cache.rate_limiter, else cache.app
```

Create, verify, restore, delete, and view history from the UI.

### Login throttle and session rotation

Every `SiteBackupAccessGateInterface` (the default password gate or your `security.access_gate`) is wrapped by `ThrottledSiteBackupAccessGate` (service `nowo_site_backup.access_gate`, the target of the interface alias):

- while `isProtectionEnabled()` is true, each password attempt consumes one token of a per-client-IP limiter; once exhausted the gate throws `TooManyRequestsHttpException` and the panel re-renders the login page with HTTP **429**, a `Retry-After` header and the translated `panel.login.too_many_attempts` message (the template also gets `throttled: true`);
- a successful login resets the limiter for that IP and rotates the session id (`migrate(true)`).

To reuse a limiter you already declare under `framework.rate_limiter`, set `login_throttle.limiter: limiter.<name>`. Host decorators of `SiteBackupAccessGateInterface` keep working (they decorate the wrapper); a decorator that only throttles and migrates the session can be removed.

## Setup wizard

When `var/site-backup/setup.required` exists (written automatically after restore, or via CLI), visitors are redirected to `/_setup`.

```bash
php bin/console nowo:site-backup:setup-reset --mark-required=fresh_install -y
php bin/console nowo:site-backup:setup --profile=fresh_install \
  --admin-email=admin@example.com --admin-password='change-me'
php bin/console nowo:site-backup:setup-status
```

Bind your app’s admin provisioner (a service implementing `Setup\AdminAccountProvisionerInterface`, 1.35+):

```yaml
nowo_site_backup:
    setup:
        admin_provisioner: App\Setup\AdminUserProvisioner
```

```php
use Nowo\SiteBackupBundle\Setup\AdminAccountProvisionerInterface;
use Nowo\SiteBackupBundle\Setup\AdminUserData;

final readonly class AdminUserProvisioner implements AdminAccountProvisionerInterface
{
    public function __construct(private UserRepository $users, private UserPasswordHasherInterface $hasher) {}

    public function adminExists(): bool
    {
        return $this->users->count([]) > 0;
    }

    public function createAdminAccount(AdminUserData $admin): void
    {
        $user = new User($admin->email, $admin->roles);
        $user->setPassword($this->hasher->hashPassword($user, $admin->plainPassword()));
        $this->users->save($user);
    }
}
```

Host step types: `#[AsSetupStep(type: '…')]` on a `SetupStepInterface` service (1.35+, see
[SETUP-WIZARD.md](SETUP-WIZARD.md#host-step-types-135)).

See [SETUP-WIZARD.md](SETUP-WIZARD.md) for profiles, step types, and security.

## Twig helpers

Panel and setup bundle templates now render POST actions via Symfony Forms (`form_start`, `form_widget`, `form_end`) instead of raw HTML `<form>` tags. When you override these templates, keep using Symfony Form Types and preserve the legacy flat field names (`action`, `backup_id`, `label`, `database_url`, ...) for controller compatibility.

Every UI form (bundle views and the demo) is a PHP Symfony Form Type rendered with `form_start`, the REQ-TWIG-003 child loop (`{% for child in form %}{% if not child.rendered %}{{ form_row(child) }}{% endif %}{% endfor %}`) and `form_end`; submit buttons may stay outside the loop. Host overrides and demos must not reintroduce raw `<form>` / `<input>` / `<textarea>` / `<select>` markup — `make check-no-raw-html-form` (part of `release-check`) fails when they appear (REQ-TWIG-005).


```twig
{% if nowo_site_backup_is_restoring() %}
  {# optional banner when not fully intercepted #}
{% endif %}
```

## Web UI on the UiKit page contract (REQ-UI-003, 1.21+)

The panel and setup pages are **UiKit page scaffolds** (`@NowoUiKit/page/{list,form,confirm,auth,wizard}`) rendered
inside your layouts. Theme them **once for every Nowo bundle** in `nowo_ui_kit` instead of per bundle:

```yaml
nowo_ui_kit:
    layouts:
        admin: 'layouts/admin.html.twig'   # panel: archives, history, create, confirm pages
        guest: 'layouts/guest.html.twig'   # panel sign-in, setup wizard, setup token
    theme:
        tokens: { primary: '#0f766e', radius: '0.5rem' }
        classes: { table: 'data-table' }
        bundles:
            NowoSiteBackupBundle: { classes: { card: 'shadow-sm' } }   # only for this bundle
```

- A host layout (or a one-file bridge into your base layout) renders the UiKit canonical blocks — see UiKit
  `docs/PAGE_CONTRACT.md#example-host-integration` or this bundle's `demo/symfony8/templates/layouts/`. Load
  `nowo-ui.css`, `nowo_ui_tokens()` and the UiKit scripts (`nowo-ui-confirm.js` drives the restore / delete dialogs).
- **The guest layout renders the setup wizard before the application has a database, a schema or users**: keep it
  free of database-backed Twig (current user menus, DB-driven navigation). UiKit's own guest layout qualifies.
- `nowo_site_backup.web_ui.layout_template` / `guest_layout_template` give these pages another layout than the UiKit
  ones (null by default).
- Page → scaffold, data blocks, view-model fields and per-page overrides: [TEMPLATES.md](TEMPLATES.md).
- Destructive actions keep CSRF: **restore** is type-to-confirm (type the backup id in the UiKit confirm dialog),
  **delete** opens the confirm dialog; without JavaScript the row actions link to full-page confirmations
  (`GET {path_prefix}/restore/{id}`, `GET {path_prefix}/delete/{id}`).
- The panel area navigation (Backups | History) is published to the UiKit area-nav registry as area `site_backup`
  (`nowo_ui_area_nav('site_backup', {current: path(…)})`, DashboardMenu).

### Overriding a page

Prefer theming UiKit (slots, partials, scaffold overrides in `templates/bundles/NowoUiKitBundle/page/`) — it applies to
every bundle. For a genuinely bundle-specific change point `web_ui.templates.<page>` at a thin template:

```yaml
nowo_site_backup:
    web_ui:
        templates:
            history: 'site_backup/history.html.twig'
```

```twig
{# templates/site_backup/history.html.twig #}
{% extends '@!NowoSiteBackup/panel/history.html.twig' %}
{% block nowo_ui_list_after %}<p>{{ 'site_backup.history_retention'|trans }}</p>{% endblock %}
```

The public **restore loading page** (`restore/page.html.twig`, `web_ui.templates.restore_page`) stays a self-contained
HTML document: it is served to every URL while the restore overwrites templates, config and assets.

### Translations

Every user-facing string of the panel, the setup screens and the restore page goes through the `NowoSiteBackupBundle`
domain (`en`, `es`, `fr`, `it`, `pt`, `de`, `nl`); form labels / help / placeholders are keys of the same domain in the
form types. Override wording with `translations/NowoSiteBackupBundle.<locale>.yaml` (e.g. `panel.login.heading`,
`setup.token.lead`) instead of forking templates. Controller messages fall back to English without a translator.

## Backup options, formats and table rules (1.28+)

`SiteBackupManagerInterface::createBackup()` (implemented by `SiteBackupManager`) takes a `BackupOptions` (use named arguments). The 1.27 call
`createBackup($label, $createdBy)` keeps working and uses `defaultOptions()` (`backup.default_format`,
`backup.compression_level`, configured paths and dump).

```php
use Nowo\SiteBackupBundle\Enum\ArchiveFormat;
use Nowo\SiteBackupBundle\Enum\TableRule;
use Nowo\SiteBackupBundle\Model\BackupOptions;
use Nowo\SiteBackupBundle\Model\BackupProgress;

$artifact = $manager->createBackup(new BackupOptions(
    includeFiles: false,                                    // database only
    format: ArchiveFormat::Zip,                             // tar.gz | zip | sql.gz
    compressionLevel: 6,
    tableRules: [
        'event_log'          => TableRule::StructureOnly,  // CREATE TABLE without rows
        'messenger_messages' => TableRule::StructureOnly,
        'cache_items'        => TableRule::Skip,           // not in the dump at all
    ],
    label: 'Nightly',
    createdBy: 'scheduler',
    heartbeat: static fn (BackupProgress $p) => $lock->refresh(),   // every ~2 s and on each phase
));
```

- **No HTTP / session access** inside: call it from a controller, a console command or a Messenger handler. Options
  cannot be serialised; put ids in messages and build the options in the handler.
- **Formats.** `tar.gz` and `zip` hold the files, `database/dump.sql` and `MANIFEST.json` (SHA-256 per file). `sql.gz`
  holds the SQL only; the SHA-256 of the SQL is in the sidecar (`plaintext_sha256`). `zip` needs ext-zip.
  `nowo:site-backup:verify`, the panel and `nowo:site-backup:restore` handle all three.
- **Table rules** need `backup.database.dumper: builtin`. They are checked against the live schema before anything is
  dumped:
  - an unknown table, a view, a table in `backup.database.required_tables` and the migrations table are refused;
  - `Skip` is refused for a table that a foreign key of another table references, or that a view reads
    (`allowUnsafeTableRules: true` turns these two into warnings);
  - `StructureOnly` on a referenced table only warns (`$artifact->getWarnings()`): the referencing rows point at
    missing ids after a restore.

  **Prefer structure only.** After a restore into an empty database, a skipped table is missing (and migrations will
  not recreate it, because they are recorded as done). After a restore over an existing database, a skipped table
  keeps its current rows, mixing two points in time.
- **Secrets never enter an archive** (`.env*`, `config/secrets/**`, `var/secrets/**`, `config/jwt/**`, `*.key`,
  `*.pem`, …; see [CONFIGURATION.md](CONFIGURATION.md#secrets-floor-128)). Skipped paths are counted in the warnings.
  Keep keys and passwords in your deploy / key escrow.
- **Events:** `BackupStartedEvent` → `BackupCreatedEvent` or `BackupFailedEvent` (same `getOperationId()`). See
  `SiteBackupEvents`.
- **Concurrency:** one backup / delete / restore at a time (`BackupAlreadyRunningException`, exit code 75 for
  `nowo:site-backup:create`).

### Host cron recipe

```bash
php bin/console nowo:site-backup:create --no-files --format=sql.gz --structure-only=event_log --json
```

Options: `--format`, `--level`, `--no-database`, `--no-files`, `--path` (repeatable), `--skip-table`,
`--structure-only`, `--allow-unsafe-table-rules`, `--json`, `--label`, `--actor`.

### Messenger recipe

The message carries a plan id; the handler loads its settings, builds `BackupOptions` and calls `createBackup()`.
Turn Messenger's own retry off for that message when the host has its own retry policy; catch
`BackupAlreadyRunningException` and re-dispatch with a delay.

### Retention

`backup.retention.keep_last` / `max_age_days` prune `storage_dir` after each successful backup. For remote copies,
call `RetentionPlanner::plan($items, new RetentionPolicy(keepLast: 7), $justCreatedId, $now)`: a pure function that
never returns the backup just created or the newest successful one, and returns nothing when the run failed. It also
supports daily / weekly / monthly buckets (`keepDaily`, `keepWeekly`, `keepMonthly`). `plan()` never asks the retention
hook: when you delete what it returns yourself, call `RetentionSuspensionInterface::suspended()` before each delete and
stop when it answers `true` or throws (see below). It only knows the items you pass: when they are a subset (for example
one plan), check yourself that no other backup depends on an id before you delete it. 1.44.3+: an id given several times
(copies of one backup) counts once.

1.44.3+: when `storage_dir` holds chains and a `.meta.json` file there is damaged, or its chain fields have a wrong type, the
local retention deletes nothing: that backup may be an incremental that needs one of the others. The warning
`SiteBackup: local sidecar unreadable; retention skipped.` names the files in `sidecars`. Repair the file from its own
copy, or move it and its archive away.
`deleteBackup()` does not make this check: with such a file, look before you delete a full backup by hand.

#### Suspending the retention (1.44+)

Alias `Nowo\SiteBackupBundle\Contract\RetentionSuspensionInterface` to your service to suspend the retention, for
example while an instance-wide legal hold is active. `suspended(): bool` is asked during each run and the answer is
never kept (worker-safe):

- **Local retention.** After a backup, and only when the policy would delete something, the hook is asked once, under
  the operation lock the backup holds. While it answers `true`, nothing is deleted. One `info` line,
  `SiteBackup: retention suspended.`, carries `kept` (the number of backups the policy dropped) and `backup_id`.
- **Remote prune.** `RemoteBackupPublisher::prune()` asks before **each** archive it deletes (the sidecar goes with its
  archive). Once suspended it deletes nothing more, logs the same line and returns `PruneReport::$kept`, the archives
  it would still have deleted; `$deletedKeys` lists those already gone. It holds **no** operation lock.
  An archive kept for another reason is in `$errors`, never in `kept`.
- **Manual delete.** `SiteBackupManagerInterface::deleteBackup()` (the panel's Delete) asks after it takes the
  operation lock. While suspended it throws `Exception\BackupDeletionRefusedException`. Its message is neutral and
  never gives the reason. The panel shows "This backup cannot be deleted right now. Nothing was changed." with HTTP
  403, so map it to your own wording.
- **Fail closed.** If the hook throws, the run counts as suspended. One warning names the exception class only.
- **No hook.** The default, `Retention\NeverSuspendedRetention`, is never suspended, so the behaviour is the same as
  in 1.43. A `RemoteBackupPublisher` you build by hand has no hook either unless you pass `$retentionSuspension`:
  pass it, or ask the hook yourself before you call `prune()`.

**The window that remains.** The answer and the delete that follows are not one atomic step. A hold placed in between
does not save the archive a remote prune is deleting at that moment (one per running prune), nor the backups of a
local retention run that already has its answer. Place the hold first, then wait until the running backups and prunes
have ended before you rely on it. The local runs hold the operation lock; the remote prune does not, so the lock says
nothing about it.

**Outside the suspension.** The hook only covers deletes made by the bundle: not a lifecycle or expiry rule of the
bucket, not what you delete yourself (for example the result of `orphans()`), and not files removed by hand. See
[REMOTE-TARGETS.md](REMOTE-TARGETS.md#suspended-retention-144).

When the hook answers `false` again, the next run prunes as usual. Nothing is migrated or kept between runs. The
plaintext copies of imported archives (`delete_after_restore`) are still removed after their restore, because they are
transient copies and not retained backups. An imported copy that was **never restored** is not removed, and it cannot
be deleted by hand during a hold: `deleteBackup()` refuses it like any other backup, so the plaintext stays in
`storage_dir` until the hold ends. An import can also be the only copy left when its source archive is gone: check
that the source still exists before you restore it, or import it with `--keep-after-restore`
(`ImportOptions::$deleteAfterRestore = false`).

```php
use Nowo\SiteBackupBundle\Contract\RetentionSuspensionInterface;

final readonly class InstanceHoldRetentionSuspension implements RetentionSuspensionInterface
{
    public function __construct(private LegalHoldReader $holds) {} // your application port

    public function suspended(): bool
    {
        return $this->holds->holdsEverything(); // read now, never cached
    }
}
```

```yaml
# config/services.yaml
Nowo\SiteBackupBundle\Contract\RetentionSuspensionInterface: '@App\Infrastructure\Kit\InstanceHoldRetentionSuspension'
```

### Large databases

- `backup.database.dumper: builtin` writes the dump straight to the staging file (no PHP in the pipe).
- `backup.work_dir` must have room for the staging copy and the archive (about 2× the archive); avoid a tmpfs.
- Restore: use `importer: client` on the `sql_file` step, or `nowo:site-backup:db-import <file> --force`; both stream
  the dump through the `mysql` client.

### Restore drill (1.29+)

`nowo:site-backup:drill <id> [--schema=nowo_backup_drill]` loads the backup's dump into a throwaway schema, compares row
counts and `CHECKSUM TABLE` values with the `table_stats` recorded at backup time (`recordTableStats: true`), and always
drops the schema. Exit 0 when the drill passes, 1 when tables differ, 2 on errors.

- **Record the statistics when the backup is created (1.39+).** From the CLI:
  `bin/console nowo:site-backup:create --record-table-stats`. As the default of the create command and the panel:
  `backup.drill.record_table_stats: true` (then `--no-record-table-stats` opts out of one run). A scheduled backup plan
  of the host passes `recordTableStats: true` in its `BackupOptions`. A backup without them is refused by the drill
  with a message that names these three ways.
- **Cost.** The statistics are exact, not `information_schema` estimates: one `SELECT COUNT(*)` per base table (one
  `UNION ALL` query) and one `CHECKSUM TABLE` over all of them, run on the live database right after the dump. Both are
  full reads of every table, so the cost grows with the data size. Measured on MySQL 9.7.2 (2.25 M rows, 735 MB of
  InnoDB data): counts 0.9–1.2 s, checksums 2.4–2.6 s, the dump itself 10.9 s; the estimates would take 0.1 s but
  cannot prove that a restore brought every row back. That is why recording stays opt-in. 1.42+: the statistics are
  read twice (before and after the dump) and the rows are also counted in the dump file, so rows written during the
  backup no longer show up as differences (see [Statistics of the dump snapshot](#statistics-of-the-dump-snapshot-142)).
- **Locks.** `CHECKSUM TABLE` takes a read lock on each live table while it reads it: **writes to that table wait**
  until it is done. Every statistics query runs with `SET SESSION lock_wait_timeout` =
  `backup.drill.stats_lock_wait_timeout` (default 5 s), so a table held by a long transaction or a schema change fails
  the statistics (and the backup) with a clear message instead of stalling the writes behind it.

- **Use a restricted account: `backup.drill.database_url`.** Grant it only on the drill schema(s), for example:

  ```sql
  CREATE USER 'drill'@'%' IDENTIFIED BY '…';
  CREATE DATABASE nowo_backup_drill_home;  -- the database named in the URL
  GRANT ALL ON `nowo\_backup\_drill%`.* TO 'drill'@'%';  -- covers it and the drill schemas
  ```

  The dump is checked first (statements that switch or create databases, and statements aimed at `other_db.table`,
  are refused) and the client runs with `--one-database`, but that scan is best effort: names qualified inside a
  statement body (views, triggers, routines, sub-queries) are not parsed. Only the restricted account guarantees that
  a hostile dump cannot write to live data.
- **It is required for archives from elsewhere (EO-R1).** Drilling an imported archive (`importArchive()`, meta
  `imported_from`) without `backup.drill.database_url` is refused. Archives this site created itself can still be
  drilled with the live account.
- **From an env var (1.39+).** `database_url: '%env(default::BACKUP_DRILL_DATABASE_URL)%'` is resolved at runtime:
  with the variable empty, blank or unset the drill uses the live account (and refuses imported archives), exactly as
  without the setting; set, it uses the restricted account. A URL with the same account as `backup.database.url` is the live account:
  the same user on the same host, port (3306 by default) and socket, whatever the database and query parameters
  (`localhost`, `127.0.0.0/8`, `::1` and a socket count as one host). Give the drill its own user: two names of one
  remote server (a service name and its IP) cannot be told apart.
- **The database named in the URL must already exist**: the client connects to it before it creates the drill
  schema, and a missing one fails with `ERROR 1049`. Point the URL at an existing database the account may use
  (`mysql://drill:…@db/nowo_backup_drill_home` above); the drill schema itself must not exist (it is created, never
  reused). **Never name the drill schema in the URL** (`…/nowo_backup_drill`): while it does not exist the client
  fails with `ERROR 1049`, and once created by hand the drill fails with "cannot be created" (it never reuses a
  schema). The URL names a permanent home database, the `--schema` a throwaway one.
- **No global privilege for the drill account (1.42+).** `ALL` on the drill prefix is all it needs. The first
  production drill failed with `ERROR 1227` on two kinds of dump statements; from 1.42 on, drill imports (and only
  them) stream the dump through a filter (`sed -E`, see `DumpImporter::DRILL_FILTER`) instead of asking for more
  privileges:
  - `DEFINER=<user>@<host>` clauses of views, triggers, routines and events are removed, so the drill account itself
    owns them. **Never grant `SET_ANY_DEFINER`** (or `SET_USER_ID`, `SET USER`, `SUPER`) to the drill account: it
    would let a hostile dump create objects that run with the rights of another user (the app user, root) on the
    live schemas, which defeats the restricted account.
  - `SET @@SESSION.SQL_LOG_BIN` lines (dumps taken with GTIDs on: `mysqldump --set-gtid-purged=AUTO|ON|COMMENTED`,
    a custom `database_dump_command`) are dropped, so `SESSION_VARIABLES_ADMIN` is not needed either. 1.43: every
    spelling is matched, whatever the case (`SET SQL_LOG_BIN`, `SET SESSION sql_log_bin`, `SET @@LOCAL.…`), and
    mysqldump's `SET @MYSQLDUMP_TEMP_LOG_BIN = …` too. To keep the drill out of the binary log instead, see
    `backup.drill.skip_binlog` below.
  - 1.43: `SET @@GLOBAL.GTID_PURGED = …` (mysqldump with GTIDs on, including the `/*!80000 '+'*/` form and a GTID
    set spread over several lines), `SET GLOBAL gtid_slave_pos = …` (mariadb-dump `--gtid --master-data=1`) and
    `CHANGE MASTER TO …` / `CHANGE REPLICATION SOURCE TO …` (`--master-data=1` / `--source-data=1`) are dropped. The
    commented forms (`--set-gtid-purged=COMMENTED`, `--master-data=2`) are comments and pass unchanged.
  - 1.43: none of these lines is dropped inside `DELIMITER ;;` … `DELIMITER ;` blocks: routine, trigger and event
    bodies reach the drill byte for byte (only `DEFINER=` clauses are removed).
  - 1.43: the **statement scan** refuses a drill import, before anything is imported, when the dump still holds a
    binary log, GTID, replication or dynamic SQL statement (`GTID_NEXT`, `binlog_format`, `PREPARE` / `EXECUTE`,
    `SET GLOBAL`, `PURGE BINARY LOGS`, …), anywhere: versioned comments and routine bodies included, row data
    excluded. Real dumps never hold them; routines that use dynamic SQL are refused too. So are `sql_mode` and client
    character set changes other than the forms dumps write (drill imports start with `SET NAMES utf8mb4`). See
    [SECURITY.md](SECURITY.md#restore-drills-and-the-binary-log-backupdrillskip_binlog).

  **Keeping drills out of the binary log (`backup.drill.skip_binlog`, 1.43).** With binary logging on, everything
  a drill does (create the drill schema, import every table, drop the schema) is written to the binary log and, with
  GTIDs on, to the GTID stream: binlog incrementals then carry it, and replicas replay it. 1.41 avoided this only
  when the dump held `SET @@SESSION.SQL_LOG_BIN= 0;`; 1.42.0 dropped that line. Set `backup.drill.skip_binlog: true`
  (env-only, default `false`) and:
  every drill session (create, import and drop of the drill schema) starts with `SET SESSION sql_log_bin = 0` (the
  client's `--init-command`), so dumps with or without their own `SQL_LOG_BIN` lines (`--set-gtid-purged=OFF`, the
  built-in dumper) are covered alike. The dump's `SQL_LOG_BIN` lines are dropped either way.

  It needs `SESSION_VARIABLES_ADMIN` on the drill account; without it every drill fails with `ERROR 1227` before it
  writes anything (the error names the grant). **That grant is wide**: it lets a dump set any restricted session
  variable, `gtid_next` included (errant GTIDs on the production server). Read
  [SECURITY.md](SECURITY.md#restore-drills-and-the-binary-log-backupdrillskip_binlog) before enabling it, and enable it
  only to drill your own archives: **imported archives are refused** with `skip_binlog`, so are **remote archives
  whose signature is not verified** (without a verification key, every remote drill with it is refused before the
  approval token is spent), and so are **MariaDB
  servers** (there it would need `BINLOG ADMIN`, which can purge the binary logs: never grant it). It only affects the
  drill's own sessions: restores, imports and the live database are binlogged as before. It is **not** a replacement
  for `log_bin_trust_function_creators`: MySQL checks that setting whenever binary logging is on, even in a session
  with `sql_log_bin = 0`, so triggers and stored functions still need it (next paragraph).

  ```sql
  GRANT SESSION_VARIABLES_ADMIN ON *.* TO 'drill'@'%';   -- MySQL only, only with backup.drill.skip_binlog: true
  ```

  **Triggers and stored functions with binary logging on (host choice).** On MySQL and on MariaDB with binary
  logging on, an account without `SUPER` cannot create triggers or stored functions (`ERROR 1419`) unless the server
  has `log_bin_trust_function_creators = ON`. That setting is server-wide: it loosens the binary-log and replication
  safety checks for every account on that server, not only the drill account, so it is the host's decision. The
  alternative is to run drills on a server without binary logging, or on a replica (or a dedicated drill server)
  where that setting does not matter. The bundle never changes it.

  The `DEFINER=` clauses are removed only on the lines where dumps write them: lines starting with a versioned
  comment (`/*!50013 DEFINER=…`, `/*!50003 CREATE*/ /*!50017 DEFINER=…`) or with `CREATE` / `ALTER`. Row data is never
  rewritten, neither `INSERT` lines nor the one-tuple-per-line rows of mariadb-dump 11.x. A clause the filter does
  not strip still fails with `ERROR 1227`, which is the safe outcome. `sed` must be on the PATH of the PHP process (it
  is on every common image); a missing or failing `sed` fails the drill with "the drill filter (sed -E, must be on
  the PATH) failed".

#### Statistics of the dump snapshot (1.42+)

The 1.29 statistics (`table_stats`) are read on the live database right after the dump. `mysqldump
--single-transaction` reads every table in one snapshot, but MySQL and MariaDB cannot share a snapshot with another
session, so rows written while the backup runs (logs, queues, telemetry, counters) differ from the dump: the first
production remote drill restored 439 tables, 431 identical and 8 "mismatches", all hot tables, and exited 1 although
the archive was fine.

From 1.42 on, a backup with `recordTableStats` also stores `table_stats_snapshot` in its MANIFEST:

- **rows**: the rows of every table counted in the dump file itself (a streaming read of its `INSERT` statements):
  exactly the snapshot's rows, whatever happened on the live database meanwhile;
- **unstable**: the tables whose live statistics changed between a read **before** the dump and the read after it
  (written during the backup), or whose live row count differs from the dump.

The drill then compares the restored schema with the snapshot. Tables nobody wrote during the backup are compared with
the live statistics, rows and `CHECKSUM TABLE` (as in 1.41: if the dump holds another row count for such a table, a
filter in the dump options or a dump problem, the backup warns and the drill fails on it). Tables written during the
backup are compared with the dump's own row count (exact, so an incomplete import still fails) and without a checksum. The JSON report says `"stats_in_snapshot": true` and lists the others in `written_during_backup`. A clean
drill of a busy database exits 0.

- **What it proves for written tables.** For a table written during the backup, the drill proves that the import
  restored every row of the dump, not that the dump holds the right rows: their content has no checksum (the live
  table had already changed). The archive's SHA-256 and signature still prove the dump is the one taken.
- **Tolerated tables** never cover a table missing from the restore, and a pattern of wildcards only (`*`) is refused.
- **Cost.** The live statistics are read twice (before and after the dump) instead of once, and the dump file is read
  once more (about the speed of a SHA-256 of it). `CHECKSUM TABLE` blocks writes to the table it reads, as before.
- **Fallback.** When the dump cannot be read as `mysqldump` / `mariadb-dump` output (a custom `database_dump_command`
  with another format, `NO_BACKSLASH_ESCAPES` dumps, a table of the statistics missing from the dump), or the statistics
  before the dump hit the lock wait, the backup keeps only `table_stats`, as in 1.41.
- **Older archives** (before 1.42) have no `table_stats_snapshot`: they are compared exactly as in 1.41. For their hot
  tables use `backup.drill.tolerate_tables` (or `--tolerate-table`, repeatable): the differences of matching tables
  are reported in `tolerated` (and as warnings on the console) and do not fail the drill. `--row-tolerance` still
  accepts a row difference on every table (and skips all checksums).
- **Engines.** The bundle dumps MySQL and MariaDB only (`mysqldump` / `mariadb-dump`, `CHECKSUM TABLE`). PostgreSQL
  and SQLite databases are not dumped by it, so there is nothing to drill there (a PostgreSQL port would use
  `pg_export_snapshot()` to share the dump's snapshot).

```bash
# Archives made before 1.42: tolerate the hot telemetry tables, progress on stderr, the JSON report alone on stdout.
bin/console nowo:site-backup:drill run-118 --run --escrow --json \
  --tolerate-table='http_log*' --tolerate-table=messenger_processed_messages --tolerate-table='perf_*' \
  < token.txt > report.json
```

**Progress (1.42+).** With `--json` (or `-v`), the drill prints its phases to stderr, one line per phase and at most
one per second within it: `[drill] download 52.4 / 104.0 MB`, `[drill] verify (size, SHA-256, signature)`,
`[drill] decrypt and extract`, `[drill] import 120/439 tables` (tables created in the drill schema, polled every 5 s),
`[drill] compare 0/439 tables`. stdout holds the JSON report only; on an error (exit 2) it holds `{"error": "…"}`
and the message goes to stderr. From PHP, pass a
`Drill\DrillProgressInterface` as the `$tick` of `RestoreDrill::run()` or `RemoteRestoreDrillInterface::drill()`.

### Remote restore drill (1.41+)

Production plans usually keep their encrypted archives on a remote target, with the archive password in a key escrow.
The remote drill fetches such an archive, checks it, restores it into the throwaway schema, compares the table
statistics and removes everything again. Exit codes are those of the local drill (0 passed, 1 tables differ, 2 refused
or failed). The JSON report is the local one plus four fields: `drill_id`, `remote_key`, `signature_verified` and
`escrow_used`. It never holds a secret. 1.42+: the local report has three more fields, `tolerated`,
`written_during_backup` and `stats_in_snapshot` (see
[Statistics of the dump snapshot](#statistics-of-the-dump-snapshot-142)); `--tolerate-table` and progress on stderr
work for remote drills too (`RemoteDrillRequest::$tolerateTables`).

**It always runs on `backup.drill.database_url`** (owner decision 2026-12-01). The drill never uses the live account,
whether the archive is signed or not. A host that sets `backup.drill.remote.prefix`, or aliases one of the ports
below, without a drill account fails at container build. An env placeholder is checked again at run time.

**Throwaway schema.** The default is `nowo_backup_drill` (`RemoteDrillRequest::DEFAULT_SCHEMA`); `--schema` on the
console, or `schema:` in the request, overrides it. Grant the drill account only that prefix, for example
``GRANT ALL ON `nowo\_backup\_drill%`.* TO 'drill'@'%'``, so it can create and drop the drill schemas and touch
nothing else. A second drill on the same schema fails cleanly before it spends a token. The `DROP DATABASE` advice in
that error is given only for an existing schema (MySQL error 1007) whose name starts with `nowo_backup_drill`.

```bash
# A bundle backup id under backup.drill.remote.prefix on the configured remote target:
bin/console nowo:site-backup:drill 20261201-030000-1a2b3c4d --remote --json
# The archive password from stdin (never argv or env):
printf '%s\n' "$ARCHIVE_PASSWORD_FROM_YOUR_VAULT" | bin/console nowo:site-backup:drill 20261201-030000-1a2b3c4d --remote --password-stdin
# A host plan run, with the escrowed password once the host's approval token (first stdin line) is consumed:
printf '%s\n' "$APPROVAL_TOKEN" | bin/console nowo:site-backup:drill run-8812 --run --tenant=acme --operator=ops@example.test --escrow
```

From PHP (the host's "Drill this run" action, a Messenger handler…), inject `Drill\Remote\RemoteRestoreDrillInterface`:

```php
$result = $drill->drill(
    new RemoteDrillRequest(operator: $userId, runId: $runId, tenantId: $tenantId),
    approvalToken: $token,          // or: $password (an ArchivePassword), never both
);
$result->toArray();                 // same JSON as nowo:site-backup:drill --remote --json
$result->drillId;                   // correlates the audit events
```

**Ports.** The bundle keeps no plan, run, tenant or password. It asks three ports. Each has a fail-closed default;
alias the interface to your service to replace it.

| Port | Default | Host obligations |
|---|---|---|
| `RemoteDrillSourceResolverInterface::resolve(RemoteDrillRequest): RemoteDrillSource` | `ConfiguredRemoteDrillSourceResolver`: bundle backup ids under `backup.drill.remote.prefix` on `BackupRemoteTargetInterface`; refuses run ids and tenants | authorise the operator for that run **and tenant** (throw `RemoteDrillDeniedException`); return the run's target and key, and the same run, backup and tenant ids |
| `DrillApprovalGateInterface::consume(string $token, RemoteDrillRequest): DrillApproval` | `DenyAllDrillApprovalGate`: refuses every token | validate **and** consume the token atomically (single use, also across workers); keep it short lived and bound to `$request->subject()` and `$request->operator`; store a hash only |
| `ArchivePasswordEscrowInterface::release(RemoteDrillSource, DrillApproval): ArchivePassword` | `NoArchivePasswordEscrow`: refuses | return the run's archive password; audit the read |

**What the drill enforces, in this order:**

1. It dispatches `RemoteDrillRequestedEvent`. It checks the schema name and requires the drill account. The resolver
   authorises the request; its answer must name the requested run, backup and tenant, and a key under its prefix.
2. One drill per run. It takes a lock on `<backup.lock.key>.drill.<hash of tenant + run>`: the symfony/lock store when
   installed, else `flock()` on `storage_dir/.drill-<hash>.lock`. A second drill of the same run gets
   `BackupAlreadyRunningException` (retry after 60 s); other runs are not blocked. The lock files stay in `storage_dir`
   (one small file per run ever drilled), and it is safe to delete them while no drill runs.
3. **Before any token is spent or the escrow is read**:
   - The archive's `.backup.json` sidecar must record its size and SHA-256 and match the object (size, `nowo-sha256`,
     `nowo-backup-id`, the requested id).
   - The size must be ≤ `backup.drill.remote.max_archive_bytes`.
   - The work directory must have 2 × that size free, for the download and its decrypted copy. An unknown free space
     fails too.
   - The throwaway schema is created. A schema in use by another drill, or left behind by a killed one, fails here.
4. Only with a token: the gate consumes it. The drill checks the approval again: same subject and operator, not
   expired, not issued in the future, lifetime ≤ `backup.drill.remote.approval_max_ttl`. It then dispatches
   `RemoteDrillApprovedEvent` and reads the escrow.
5. It dispatches `RemoteDrillStartedEvent`. The download streams into a fresh `0700` directory under
   `backup.work_dir`, into a `0600` file, within `backup.drill.remote.download_timeout` (1.44.3+: counted from before the
   storage client opens the archive, see [REMOTE-TARGETS.md](REMOTE-TARGETS.md#remote-restore-drill-141)). Size and SHA-256 are compared
   **before** anything is decrypted, then the signature when `backup.signing` requires it.
6. Decryption and extraction use the import guards: zip slip, links, secret paths, extraction limits and MANIFEST
   checksums. Before anything is extracted, the decompressed size (measured or declared) must fit in the free space
   left. The dump is then restored into the throwaway schema and compared.
7. In `finally`: the escrowed password is wiped, the schema dropped and the directory removed. Then the drill
   dispatches `RemoteDrillFinishedEvent`, or `RemoteDrillFailedEvent` with a redacted message and the exception class.
   Events carry ids only: never a password, a token, an escrow reference or a DSN.

The heartbeat (your `$tick`) runs during the download, decryption, extraction and import. The lock is refreshed at
most every 30 s.

**Password handling.** There is no `--password` option, and `--password-env` is refused for remote drills. The password
comes from `--password-stdin` (never echoed) or from the escrow. It is never written to argv, the environment,
temporary files, exceptions, logs, events or the JSON report.

**What the checks prove.**
- The sidecar's SHA-256 detects corruption and truncation only. Anyone who can write the archive can rewrite its
  sidecar too.
- Authenticity comes from the archive's own encryption: zip AES-256 authenticates every entry, and age decryption fails
  on modified data with the escrowed password. A signature (`backup.signing`) also proves authenticity. An unencrypted, unsigned archive has none.
- The signed fields (`id`, `sha256`, format, sizes, checksums digest) do not include the remote key, the tenant or the
  run. A signed archive copied under another run's key still verifies. The resolver's mapping of run to key is what
  binds them: keep it on data the operator cannot change.

**The CLI `--operator` is self-asserted.** On the console, whoever holds a valid approval token can name themselves.
The escrow path trusts the token, not the operator name. Issue tokens to a person, and restrict who can run the
console.

**After a crash.** A killed process leaves its owner-tagged directory (`nowo-site-backup-drill-remote-*`), and the next
`nowo:site-backup:cleanup` removes it. It may also leave the throwaway schema. The next drill on that schema then fails
before it spends a token, with a message naming it. Drop it on the drill account:

```sql
DROP DATABASE `nowo_backup_drill`;
```

## Incremental backups (1.36+)

A **chain** is one full backup followed by incrementals. The database part of an incremental is the MySQL binary log
events written since the previous backup; its file part is the files that changed (size, mtime, SHA-256) plus a
deletion list. A chain restores to its head or to any second in between (`--until`). Everything is opt-in: backups
that do not ask for it are exactly as before.

**Assume a shared MySQL server.** Binary logs are per server, not per schema: they carry every schema's rows, every
DDL and every account statement (`CREATE USER … AS '<hash>'`). The bundle therefore archives, by default, **only the
backed-up schema's events** (`backup.database.binlog_capture: filtered`, see below) and refuses at restore time any
event that is not the schema's.

### Prerequisites

GTID is optional: chains use file + position coordinates only; the chain's dump asks for the GTID set
(`--set-gtid-purged=COMMENTED`) only when `gtid_mode` is ON, and a dump that reports an error or holds no table is
refused even when `mysqldump` exits 0 (one exception: MySQL 9.x mysqldump reports "Error … when trying to dump
masking policies" when the account cannot read `performance_schema.column_masking_policy`; the dump is otherwise
whole — every table, row, view and trigger — and the backup gets a warning in the CLI output, the panel and the
history row; only the masking policy definitions are missing, see [Accounts and MySQL grants](#accounts-and-mysql-grants)). A chain cannot start on a schema without tables (clear error: create the schema first) (`gtid_mode=OFF` is tested in CI, together with small
`max_binlog_size` values so that one incremental spans several rotated logs).

- **MySQL 8.0.26+** (8.4 LTS, 9.x) with `log_bin` on and **`binlog_format=ROW`** (required: MIXED / STATEMENT are
  refused at capture time), `binlog_row_image=FULL` (recommended), and `binlog_expire_logs_seconds` comfortably longer
  than the interval between two backups (a log that expires before the next incremental makes that run a gap).
  MariaDB servers are not supported for incrementals.
- **The Oracle MySQL client tools 8.0.26+**: `mysqldump` (`backup.database.binary`), `mysql`
  (`backup.database.client_binary`) and `mysqlbinlog` (`backup.database.mysqlbinlog_binary`). The MariaDB client
  cannot read MySQL binlog coordinates nor binary logs: hosts that only take full backups may keep it. On the official
  `mysql` server images `mysqlbinlog` is missing: install the `mysql-community-client` package (or copy its
  `mysqlbinlog`).
- `backup.database.dumper: builtin` (the dumper's URL is the database of the chain), and `backup.work_dir` (default
  `var/site-backup/work`): captures, option files and staging live there in owner-only directories tagged with the
  owner process, so a killed worker's leftovers are removed by the next backup or `nowo:site-backup:cleanup`.
- Check it all with `bin/console nowo:site-backup:binlog-check` (exit 0 when nothing fails; warnings are allowed). It
  checks `backup.work_dir` (1.38.2+: created `0700` when missing; "missing / not writable" with the path otherwise),
  and also warns when the backup account holds `ALL` / `SUPER` / `SYSTEM_VARIABLES_ADMIN` on `*.*`, and reports other
  application schemas on the server (a warning with `binlog_capture: raw`). 1.39+: two rows show the effective
  account of captures (`binlog_url`) and of chain restores (`restore_url`) as `user@host:port`, never the password.
  1.39.1+: `refused: not configured (…)` (WARN) when the URL resolves empty, blank or unset and the matching
  `*_fallback_to_database_url` flag is off; `fallback: app account (user@host:port)` when the account of
  `backup.database.url` is used (a literal `null` / `''`, or a flag on).

Credentials: the binlog tools read them from an option file (`--defaults-file`, mode 0600, in a private directory
under `backup.work_dir`, deleted in a `finally`), never from argv. The `--ssl-*` / `--tls-*` entries of
`backup.database.extra_options` are written to that file too. The dump keeps using `MYSQL_PWD` as before.

### Accounts and MySQL grants

`backup.database.url` is usually the application's own runtime account. Do not widen it: give captures and restores
their own accounts (least privilege, PP-M4):

```yaml
nowo_site_backup:
    backup:
        database:
            dumper: builtin
            url: '%env(DATABASE_URL)%'                          # the app's account, unchanged
            binlog_url: '%env(BACKUP_BINLOG_DATABASE_URL)%'     # binlog coordinates + captures (and the coordinate dumps)
            restore_url: '%env(BACKUP_RESTORE_DATABASE_URL)%'   # chain restores (dump import + replay)
```

1.39.1+: when one of these env vars resolves empty, blank or unset (for example `BACKUP_RESTORE_DATABASE_URL=` in
`.env.dist` on a host without the restricted account), the matching work is **refused** before any client process
starts: `restore account not configured: set backup.database.restore_url or enable
backup.database.restore_fallback_to_database_url` (or `binlog …` for captures and coordinate dumps). To use the
application account instead, opt in per account; a notice (`user@host:port`, no password) is logged once per process:

```yaml
nowo_site_backup:
    backup:
        database:
            binlog_fallback_to_database_url: false    # default; '%env(bool:…)%' allowed
            restore_fallback_to_database_url: false   # default; true = chain restores with backup.database.url
```

Leaving `binlog_url` / `restore_url` out (literal `null`) still means `backup.database.url`, as since 1.36.

```sql
-- binlog_url: reads the binary logs and dumps the schema with its coordinates
CREATE USER 'backup'@'%' IDENTIFIED BY '…';
GRANT RELOAD, REPLICATION CLIENT, REPLICATION SLAVE ON *.* TO 'backup'@'%';
GRANT SELECT, SHOW VIEW, TRIGGER, LOCK TABLES, EVENT ON app.* TO 'backup'@'%';
GRANT SHOW_ROUTINE ON *.* TO 'backup'@'%';   -- only with --routines / dumpRoutines (8.0.20+)
GRANT SELECT ON performance_schema.column_masking_policy TO 'backup'@'%';   -- MySQL Enterprise 9.7+ with masking policies (see below)

-- restore_url: re-creates the schema, imports the dump, replays the events
CREATE USER 'restore'@'%' IDENTIFIED BY '…';
GRANT ALL ON app.* TO 'restore'@'%';
GRANT REPLICATION_APPLIER, SESSION_VARIABLES_ADMIN ON *.* TO 'restore'@'%';
```

**Column masking policies (MySQL 9.7+).** Oracle `mysqldump` 9.7 also dumps the column masking policies of MySQL
Enterprise Dynamic Data Masking (`--masking-policies`, on by default): it runs
`SELECT policy_name FROM performance_schema.column_masking_policy`. An account without `SELECT` on that table gets
"mysqldump: Error: 'SELECT command denied … for table 'column_masking_policy'' when trying to dump masking policies";
mysqldump still exits 0 and the bundle turns it into a warning:

- **What is not lost: the data.** Every table, row, view and trigger is in the dump. Checked on MySQL 9.7.2: the dump
  is byte-identical (apart from the `-- Dump completed` timestamp) with and without the grant.
- **What is lost: the masking policies** (`CREATE MASKING POLICY` statements and the column assignments). A restore of
  such a dump shows masked columns unmasked until the policies are re-created.
- **Only that error, and only on a whole dump (1.39+).** Only the "SELECT command denied … for table
  'column_masking_policy'" line is a warning (in both spellings, "masking policies" and "masking polciies"); any other
  error in the masking step still fails the dump. When it was turned into a warning, the dump must also end with
  mysqldump's `-- Dump completed` trailer, else the backup fails: do not put `--skip-comments` or `--compact` in
  `backup.database.extra_options` on such a server.
- **Which servers.** Only Oracle mysqldump 9.7+ asks for them. MySQL 8.0 / 8.4 and MariaDB (`mariadb-dump`) have no
  masking policies and never print the error.
- **The grant.** On MySQL Enterprise with the masking component installed (the table exists):
  `GRANT SELECT ON performance_schema.column_masking_policy TO 'backup'@'%';` (not verified on an Enterprise server
  by the bundle's CI; the manual keeps the definitions in `mysql.column_masking_policies`, so if the warning remains,
  also grant `SELECT ON mysql.column_masking_policies`). On MySQL Community (and Enterprise
  without the component) the table does not exist: that grant fails with `ERROR 1146`, there are no policies to lose,
  and the warning can be ignored. To silence it there anyway, `GRANT SELECT ON performance_schema.* TO 'backup'@'%';`
  (read-only server instrumentation; check that this is acceptable for your server). The `mysql.column_masking_policy`
  table named in docs before 1.39 does not exist.

Views, triggers, stored routines and events carry the account that created them (`DEFINER`). When that is not the
restore account (the usual case: the app creates them), the dump import and the replay need `SET_ANY_DEFINER` (8.2+;
`SET_USER_ID` on 8.0) on the restore account — otherwise they stop with `ERROR 1227`:

```sql
GRANT SET_ANY_DEFINER ON *.* TO 'restore'@'%';   -- only when the schema has views / triggers / routines / events
```

A `DEFINER` that holds `SYSTEM_USER` (such as `root`) can only be re-created by an account that also holds
`SYSTEM_USER` (`ERROR 1227` otherwise): keep the schema's objects defined by the application's account.

**Triggers and stored functions on a target with binary logging.** With `log_bin` on and
`log_bin_trust_function_creators` OFF (the MySQL default), only an account with `SUPER` may create triggers and stored
functions (`ERROR 1419`). A chain restore whose dump or events create them checks this first and refuses before
touching anything; set `SET GLOBAL log_bin_trust_function_creators = ON` on the target server for the restore (an
administrator; the variable is deprecated but still enforced in 9.7), or restore with an account that has `SUPER`.

`SYSTEM_VARIABLES_ADMIN` is **not** needed (verified against MySQL 9.7). Keep the restore account limited to the
chain's schema: replays never need another one. `REPLICATION SLAVE` is spelled `REPLICATION REPLICA` from 8.0.26 on
(same privilege). Both URLs must name the same database as `backup.database.url`.

### Capture modes: filtered (default) and raw

- **`filtered` (default, shared servers).** The capture copies the closed binary logs into its private directory,
  decodes them (`mysqlbinlog --skip-gtids`, no `--database`), and keeps, event by event:
  row events whose tables are in the schema (`Table_map`), and statements whose target is in the schema (qualified
  `app.t`, or unqualified under `app` as default database). Other schemas' rows and statements and server-level
  statements (accounts, grants, tablespaces…) are dropped. **Anything that cannot be attributed with certainty fails
  the capture** (`BinlogFilterException`, nothing archived): an unknown statement, one statement touching several
  schemas, `DROP DATABASE app`, a view / trigger / routine body or an unqualified foreign key issued under another
  default database. Only `.nowo-site-backup/binlog/events.sql` (the schema's decoded events, base64 row images
  included) is archived; the raw logs never leave the capture directory. The meta records `binlog_capture: filtered`,
  `binlog_events` (path, SHA-256, size, dropped events) and the source logs (`binlog_files`: names and sizes).
- **`raw` (opt-in, dedicated servers only).** The closed binary log files are archived verbatim
  (`.nowo-site-backup/binlog/<file>`). **They hold every schema on the server and every account statement**: use it
  only on a server dedicated to this application, and encrypt the archives. A raw chain restore decodes the logs and
  refuses the whole restore if any event belongs to another schema.

Changing `binlog_capture` starts a new chain (a chain restore refuses mixed modes).

**Other tenants are untrusted** (PP delta 1). On a shared server another application can write anything into its own
schema, including string literals shaped like `mysqlbinlog` output. The filter therefore never trusts the decoded
text for structure:

- **Event boundaries come from the binary logs themselves.** The capture indexes every event of the copied logs (the
  v4 headers: start and end position) and accepts a `# at N` line only at the next real event start, an event header
  only right after it with the indexed end position, and `# End of log file` only once every event was seen. A literal
  holding `# at …` lines, a header-looking line or a fake trailer makes the boundaries disagree and **fails the
  capture** (`BinlogFilterException`, nothing archived). The boundaries of the filtered events are recorded in
  `.nowo-site-backup/binlog/events.idx` (covered by the archive checksums) and checked again at restore time; raw
  captures are re-indexed from the archived logs.
- **One statement per event.** A statement event may hold `use`, session settings, then exactly one statement; anything
  after it fails closed.
- **Cross-schema statements fail closed:** `RENAME TABLE` and `ALTER TABLE … RENAME TO` are classified on every table
  they touch (a rename into or out of the schema is refused), and a statement of the schema that names another
  database after `FROM`, `JOIN`, `LIKE`, `REFERENCES`, `INTO` or `UPDATE` (a view or trigger body, `CREATE TABLE …
  LIKE`, a foreign key) is refused: such a replay would stop half-way under the restore account. Triggers whose body
  writes only the schema, and `CREATE` / `DROP TRIGGER` on it, are kept.
- **XA transactions fail closed** (`XA START` / `END` / `PREPARE` / `COMMIT`, whoever runs them): another tenant's
  prepared XA would stop a replay half-way (`XAER_DUPID`), and an XA transaction cannot be split across links. Keep XA
  off servers whose schemas use incrementals, or take full backups only.
- **Clearly-other DDL is dropped, not refused** (PP-D2-L1): a `CREATE …` whose first statement targets another
  database with certainty (its target precedes any literal or comment) is dropped whole even when its text holds
  `/*!*/;`, so a tenant's comment does not force full backups. Anything else ambiguous (an `ALTER`, a target in the
  schema, a savepoint name) still fails closed, and so does every boundary mismatch.
- **Transaction compression** (`binlog_transaction_compression=ON`) is not supported: its payload events do not follow
  the expected structure and the capture fails closed. Keep it off on servers that use incrementals.

A tenant can therefore still make some captures fail (start a new chain), never get its events into the archive or
the replay.

**Needs a full backup: exit 3 and a machine-readable reason.** `nowo:site-backup:create` exits **3** on a gap or a
refused event and prints `reason: <code>` (with `--json`: `{"error": "needs_full_backup", "reason": "<code>"}`); the
history gets a `create_needs_full` row with `context.reason`. Codes: `filter_mismatch` (`BinlogFilterException`),
`gap_expired`, `server_changed`, `gap_position_invalid`, `chain_closed_by_restore` (`BinlogGapException`).

### Taking a chain

```php
// Full backup that starts a chain: binlog coordinates of the dump's snapshot + the file manifest.
$full = $manager->createBackup(new BackupOptions(recordBinlogCoordinates: true, recordFileManifest: true));

// Later: the next incremental after the head of the chain (format, password, label come from $base).
$next = $manager->incrementalOptions($head->getId(), new BackupOptions(format: ArchiveFormat::TarGz));
try {
    $head = $manager->createBackup($next);
} catch (BinlogGapException $e) {
    // $e->getReason(): gap_expired | server_changed | gap_position_invalid | chain_closed_by_restore — take a full backup.
} catch (BinlogFilterException $e) {
    // An event that cannot be attributed to the schema: nothing was archived; take a full backup.
    // $e->getReason() === 'filter_mismatch'.
}
```

```bash
bin/console nowo:site-backup:create --record-binlog --record-file-manifest
bin/console nowo:site-backup:create --incremental-of=<head id>   # exit 3 = binlog gap or refused event: take a full backup
bin/console nowo:site-backup:create --record-binlog --routines   # opt-in: stored routines and events in the chain's dump
```

- **Triggers** are always in the chain's full dump (`mysqldump` keeps them by default) and are re-created by the dump
  import; the pre-flight does not count the schema's triggers that the dump re-creates. Triggers created later travel
  in the incrementals (`CREATE` / `DROP TRIGGER`).
- **Stored routines and events** are dumped only on request: `BackupOptions(recordBinlogCoordinates: true,
  dumpRoutines: true)` / `--routines` runs the chain's dump with `--routines --events` (meta `dump_routines`). The
  dump account (`binlog_url`) needs `EVENT` on the schema and the global `SHOW_ROUTINE` (8.0.20+): without it
  `mysqldump` silently leaves out the routines another account created, and the restore pre-flight then refuses the
  schema (or `--recreate-database` drops them). The restore account needs `SET_ANY_DEFINER` when another account
  created them.

- `recordBinlogCoordinates` runs the dump with `--source-data=2` (and `--set-gtid-purged=COMMENTED`, 8.0.32+) with the
  `binlog_url` account and records `binlog_file`, `binlog_position`, `gtid_executed`, `server_uuid`,
  `binlog_database` and `snapshot_at` (taken right after the dump: a point in time before it cannot be restored). It
  cannot be combined with table rules (a replay needs every table).
- An incremental runs `FLUSH BINARY LOGS` and captures every closed binary log from where the parent ends to the log
  just closed; its meta records `binlog_from`, the end coordinates, `binlog_files` and the first / last event time
  (of the kept events).
- The file part compares every collected file with the parent's manifest: same size and mtime = unchanged (not read);
  otherwise it is hashed and archived only when the content changed. Files modified within two seconds of the start
  are marked untrusted (mtime `-1`) and re-hashed next time. A file rewritten with the same size and a restored mtime
  (`cp -p`, `rsync -a`, `touch -r`) is not seen: start a new chain after such a deployment. Paths of the parent missing
  now go to `.nowo-site-backup/DELETED.json`.
- Project files at a path the archive reserves (`MANIFEST.json`, `database/dump.sql`, `.nowo-site-backup/…`) are not
  collected by chain backups (a warning says how many).
- The include paths and exclude patterns must be the ones of the full backup (`incrementalOptions()` reuses its include
  paths; a changed `exclude_patterns` is refused: start a new chain).
- **One chain, one format and key**: an incremental keeps its full backup's format (`sql.gz` continues as `tar.gz`),
  encryption and `key_id`; a different one is refused at capture time and at restore time — start a new chain to
  change the format or rotate the key.
- One incremental per parent: `incrementalOptions()` refuses a parent that already has one (continue from the head).

Meta of a chain backup (besides the usual keys): `type` (`full` / `incremental`), `chain_id`, `parent_id`,
`file_manifest` (`{"scope": …, "entries": {"path": [size, mtime, sha256]}}`), `file_manifest_sha256`,
`base_manifest_sha256`, `files_changed`, `files_deleted`, `binlog_*`, `gtid_executed`, `server_uuid`, `snapshot_at`.

### Chain restore

```bash
bin/console nowo:site-backup:restore-chain <head id> --check                            # metadata only, changes nothing
bin/console nowo:site-backup:restore-chain <head id> --force                            # into an empty schema / server
bin/console nowo:site-backup:restore-chain <head id> --until="2026-11-14 09:30:00" --force   # UTC unless an offset is given
bin/console nowo:site-backup:restore-chain <head id> --force --recreate-database        # onto the live schema (rollback)
```

1. **Verify, touching nothing.** Every parent present, every link of the same chain, one capture mode, one format and
   key, binary logs contiguous from the full backup's coordinates on one `server_uuid`, manifest links, `--until` not
   before the full backup's snapshot, every archive's SHA-256 / signature / MANIFEST, the binlog hashes, the
   configured databases = the chain's database.
2. **Prepare, touching nothing.** Extract every archive, re-hash what will be used, fold the file deltas and check the
   final file set against the last applied manifest, **compare the target schema with the dump** (PP-H1: a table, view
   or trigger the dump does not re-create — any object created after the full backup, a migration — refuses the
   restore, naming the objects; stored routines and events count as such unless the full backup was taken with
   `--routines`), assemble the events (filtered captures concatenated and checked against their recorded boundaries;
   raw captures decoded in full and checked against the archived logs' structure; both cut at `--until`) and **check
   every event against the schema** (any other schema's event refuses the restore).
3. **Apply.** Create the schema if it does not exist (with `--recreate-database`: drop and re-create it first, keeping
   its character set and collation; routines and events are dropped with it), import the dump, replay the events
   (`mysql --binary-mode`, no `--database` filter), write the files (through fresh random temp files, never through a
   link), delete the deleted ones (protected paths, runtime state and the secrets floor are never touched).

A failure in 1–2 is a `ChainBrokenException`: nothing changed. A failure in 3 is a `ChainRestoreException` whose
report (also printed by the command) lists every step as applied, failed (may be partly applied), not applied or
skipped: the site is then **not** consistent; restore again before serving it. Files that could not be written (a link
or directory in the way, a parent leaving the project) leave the files step **incomplete**: the report is not
complete and the command exits 1.

**Point in time.** The output always states both instants: "Database at <instant>" and "Files as of <instant>".

- The database is restored to `--until`, inclusive (to the end of that second). Transactions are cut at commit time:
  one that started before `--until` and committed after it is excluded entirely, never half-applied.
- The files are restored as of the **last incremental taken at or before `--until`** (not at `--until`). Files
  created later stay on disk: a restore never deletes files outside what the chain recorded as deleted.
- An imported chain keeps the original creation times; the full backup's `snapshot_at` bounds `--until` on both paths.

After a restore: clear the cache and restart the PHP workers.

**A restore closes every chain taken before it.** The restore itself is written to the server's binary log, so an
incremental of an older chain would carry the restore's writes (and its replay fails with duplicate keys). Before a
restore (`restoreChain()`, `restore()`, the commands and the panel) — and before `nowo:site-backup:db-import` or a
`sql_file` setup step imports anything — touches anything, the bundle records its instant
in `<storage_dir>/.nowo-site-backup-restored.json`; an incremental whose parent's capture ended at or before that
instant is refused with `BinlogGapException` reason `chain_closed_by_restore` (`nowo:site-backup:create` exits **3**, like
any gap): take a new full backup. The marker is written even when the restore is then refused, and a full backup
taken in the same second as a restore counts as closed (wait a second). **Restores done outside the bundle** (a DBA
loading a dump, another instance with another `storage_dir`) are not seen: take a new full backup after them (or
write the marker yourself: `{"restored_at": "<ATOM date>"}` in that file). The panel restores single backups only (chains: CLI).
`restore()` / `nowo:site-backup:restore` refuse an incremental alone, and `deleteBackup()` refuses a backup that an
incremental depends on (delete chains from their head).

### Import, retention and remote copies

- `nowo:site-backup:import <full> <inc1> <inc2> …` (or `importArchive([$full, $inc1, …])`, `importChain()`) imports a
  chain made elsewhere, oldest first: each link must continue the previous one, the parents are relinked to the new
  ids, and the chain is verified; on any problem every archive of that call is removed again. An incremental imported
  alone is refused. Chains need `tar.gz` / `zip` archives (the `MANIFEST.json` carries the chain metadata).
- `RetentionPlanner` prunes whole chains: a kept backup keeps its whole chain and every ancestor, so a full backup a
  kept incremental depends on is never deleted. **A chain is never pruned while any member is kept: start a new full
  backup regularly** (e.g. weekly), or the chain grows forever. `backup.retention` deletes chains newest first (other
  hosts keep the 1.35 order).
- Remote sidecars of chain backups carry a small `chain` block (ids, coordinates, `file_manifest_sha256`, manifest
  entries / bytes, format, encryption, key id — never the manifest itself) and the archive object carries
  `nowo-chain-id`. `RemoteBackupPublisher::prune()` never skips a sidecar silently: an unreadable or oversized one is
  reported in `PruneReport::$errors` and logged; its chain (from the object metadata) is kept, and without that
  metadata nothing is pruned in that run. 1.44.1+: an incremental that `$filter` rejects also keeps the backups it
  depends on, reported as `DependentNotDeleted`. A prefix without any chain sidecar prunes as in 1.35 (the unreadable
  sidecar is still reported). `orphans()` leaves out an archive named as a parent, and one
  carrying `nowo-chain-id` when `list()` returns the metadata; otherwise check `head()` before you delete an orphan.
- To continue a chain whose parent exists only remotely, download the parent archive and call
  `incrementalOptionsFromArchive($path, $password, $base)`: it verifies the archive and reads the manifest from its
  `MANIFEST.json`.

## Built-in database dumper

`nowo:site-backup:db-dump` (v1.16+) streams a MySQL / MariaDB dump of `DATABASE_URL` to stdout, so `backup.database_dump_command` does not need a hand-written `mysqldump` line:

```yaml
nowo_site_backup:
    backup:
        database_dump_command: 'php %kernel.project_dir%/bin/console nowo:site-backup:db-dump --no-debug'
        # MariaDB client against a MySQL server with a self-signed certificate on a private network:
        # database_dump_command: 'php %kernel.project_dir%/bin/console nowo:site-backup:db-dump --no-debug --skip-ssl-verify-server-cert'
```

- **Connection** comes from `DATABASE_URL` (the URL Doctrine uses), or `--url=`. Supported schemes: `mysql`, `mysql2`, `mariadb`, `pdo-mysql`; `?unix_socket=` becomes `--socket=`.
- **Password** travels in the `MYSQL_PWD` environment variable, never in argv (not visible in `ps`).
- **Flags:** `--single-transaction` (consistent InnoDB snapshot, no table locks) and `--no-tablespaces` (the app user usually lacks the `PROCESS` privilege; not needed to restore one schema).
- **No `--routines`:** the setup wizard / restore replays the file through PDO, which cannot parse `DELIMITER` blocks. If your schema has stored routines, write your own dump command and restore it with the `mysql` client.
- **`--skip-ssl-verify-server-cert`** is a **MariaDB client** option (Debian/Alpine images ship `mariadb-client`, whose `mysqldump` is MariaDB's). It keeps TLS but skips CA verification — use it only on a private network. The MariaDB 11+ client verifies server certificates by default, so a MySQL 8 server with its auto-generated self-signed certificate fails with `SSL certificate validation failure` without it. The Oracle MySQL client does not know this flag (use `-o=--ssl-mode=REQUIRED` instead).
- **Client / server mismatch:** the MariaDB client dumping a MySQL 8 server works for plain tables (`--no-tablespaces` avoids the `PROCESS` privilege error). The opposite mismatch — Oracle `mysqldump` 8 against MariaDB or MySQL 5.7 — needs `-o=--column-statistics=0`.
- `--binary=mariadb-dump` picks another binary; `-o=<option>` (repeatable) appends raw mysqldump options. Only SQL goes to stdout; diagnostics go to stderr. The exit code of mysqldump is propagated. Timeout: `process_timeout`.
- Use an absolute console path: `BackupArchiver` runs the command with the PHP process working directory (under FrankenPHP that is often `public/`).

## Database import note

Automatic SQL import during HTTP **restore** is **not** performed by default (it would risk locking/breaking the live connection). The dump is copied to `var/site-backup/last-restore-dump.sql`.

For cold bootstrap (no DB / empty schema / after restore), use the **Setup Wizard** — see [SETUP-WIZARD.md](SETUP-WIZARD.md) — which can import that dump, run migrations, seed roles, create a super-admin, and optionally load sample data through a declarative, idempotent pipeline.

## Standard host and DDD host

SiteBackupBundle is infrastructure: an operational bounded context (backup, restore, setup wizard) with its own small
model (`BackupArtifact`, `BackupOptions`, `BackupHistoryEntry`, `RestoreProgress`, `SetupProgress`) and its own storage
(files under `var/site-backup`, optional DBAL tables `nowo_site_backup_setup_progress` and
`nowo_site_backup_setup_step` that it creates itself). It has no Doctrine ORM mapping and never references your
entities; the database is backed up physically (`mysqldump` or the built-in dumper on `DATABASE_URL`).

### Standard host

Zero config beyond what the sections above describe: install, import the routes, set `security.password_hash` and
`security.access_roles`, bind `setup.admin_provisioner`. Inject `Service\SiteBackupManagerInterface` in a controller
or command to create backups. Hosts written before 1.35 on `SiteBackupAccessGateInterface`, `ActorResolverInterface`
or `AdminUserProvisionerInterface` keep working unchanged; the container build reports one deprecation per such
service (see [UPGRADING](UPGRADING.md#to-1360)).

### DDD host

Nothing in your domain needs to know about the bundle. Put the code that talks to it in your infrastructure layer and
implement only the framework-free ports; none of their signatures carries a Symfony or Doctrine type:

| Port (config key) | Use it to |
|---|---|
| `Security\PanelAccessGateInterface` (`security.access_gate`) | the ops gate of the panel: `isAuthenticated()`, `authenticate()`, `logout()` take a `Security\PanelRequestContext` (client IP, user identifier, `PanelSessionInterface` session); always wrapped by the login throttle and the session id rotation |
| `Security\PanelActorResolverInterface` (`security.actor_resolver`) | the actor recorded for panel create / delete / restore, from a `PanelRequestContext` |
| `Setup\AdminAccountProvisionerInterface` (`setup.admin_provisioner`) | create your User aggregate from a typed `Setup\AdminUserData` (email, sensitive plain password, roles) |
| `Setup\SetupStepInterface` + `#[AsSetupStep(type: …)]` | your own setup step types |
| `setup.dbal_connection` | a separate connection for the bundle's setup tables and probes |
| `Settings\SiteBackupConfigProviderInterface` (alias it; 1.40+) | serve the runtime settings (`process_timeout`, local retention, table statistics) from your own store; return a `Settings\SiteBackupConfig` |
| `Drill\Remote\RemoteDrillSourceResolverInterface`, `DrillApprovalGateInterface`, `ArchivePasswordEscrowInterface` (alias them; 1.41+) | the remote restore drill: locate and authorise a plan run per tenant, your owner approval step, your key escrow (see [Remote restore drill](#remote-restore-drill-141)) |
| `Contract\RetentionSuspensionInterface` (alias it; 1.44+) | suspend the retention and refuse manual deletes, e.g. under an instance-wide legal hold (see [Suspending the retention](#suspending-the-retention-144)) |

```php
use Nowo\SiteBackupBundle\Security\PanelAccessGateInterface;
use Nowo\SiteBackupBundle\Security\PanelRequestContext;

final readonly class OpsVaultGate implements PanelAccessGateInterface
{
    public function __construct(private OpsSecretVerifier $verifier) {} // your application port

    public function isAuthenticated(PanelRequestContext $context): bool
    {
        return $context->session?->get('ops_ok') === true;
    }

    public function authenticate(PanelRequestContext $context, #[\SensitiveParameter] string $password): bool
    {
        if ($context->session === null || !$this->verifier->verify($password)) {
            return false; // deny by default
        }
        $context->session->set('ops_ok', true);

        return true;
    }

    public function logout(PanelRequestContext $context): void
    {
        $context->session?->remove('ops_ok');
    }

    public function isProtectionEnabled(): bool { return true; }

    public function isMisconfigured(): bool { return !$this->verifier->isConfigured(); }
}
```

- *Triggering backups from your application layer*: define your own port and implement it with
  `Service\SiteBackupManagerInterface` (autowired to the `final` `SiteBackupManager`); double the interface in your
  infrastructure tests. A host alias or decorator of the interface also drives the restore lock page and the setup
  subscriber, so it must delegate `isRestoreActive()` / `getRestoreProgress()` unchanged:

  ```php
  // Application layer
  interface SiteSnapshotter { public function snapshot(string $reason): string; }

  // Infrastructure layer
  final class SiteBackupSnapshotter implements SiteSnapshotter
  {
      public function __construct(private SiteBackupManagerInterface $manager) {}

      public function snapshot(string $reason): string
      {
          return $this->manager->createBackup($reason, 'app')->getId();
      }
  }
  ```

  For Messenger, send ids/labels in the message and build `BackupOptions` in the handler (`BackupOptions` refuses
  serialisation on purpose).

- *Reacting to backups*: subscribe to the events in `Nowo\SiteBackupBundle\Event\SiteBackupEvents`
  (`BackupCreatedEvent`, `BackupFailedEvent`, `RestoreCompletedEvent`, `RestoreFailedEvent`, `RemoteBackupUploadedEvent`,
  `SetupCompletedEvent`, …) and translate them into your own notifications or audit records.
  `DatabaseImportedEvent` (1.44+) is dispatched when the bundle ran a database import: `restoreChain()` and
  `nowo:site-backup:restore-chain` (source `restore_chain`, reference: the head backup id),
  `nowo:site-backup:db-import` (`db_import`, reference: the dump's basename) and the setup wizard's `sql_file` step
  (`setup_sql_file`, reference: the step id; once per run, not once per file). It is also dispatched when the import
  stopped after the client started (`isPartial()`: a client error, a timeout, a lost operation lock, a killed client).
  It is not dispatched when the database was not touched: a chain without a dump or binary logs, a missing file,
  a refused client or an invalid URL. A few limits:
  - a chain restore whose client is refused in its database step is announced as partial;
  - nothing is sent when the PHP process itself is killed (SIGTERM, SIGKILL): invalidate by hand after such a stop;
  - `isPartial()` means "may have changed": a connection the server refused is announced too;
  - `restore_chain` and `setup_sql_file` are sent while the operation lock is held: a backup started by the listener is
    refused (and only logged), so queue it instead.

  A listener that throws changes nothing in the result of the import, its history or
  its clean-up; the failure is logged with the exception class only (listeners after it may not run).
  Listen to it to invalidate caches over the database. The event only reaches the listeners of **its own process**:
  `db-import` and `restore-chain` are CLI processes, so a listener that clears a variable, a static or APCu there does
  not reach the FrankenPHP workers. Write a shared version or marker (a row, a Redis key, a file) that the workers
  compare before they use their snapshot. The full restore
  (`restore()`) does not write the database: it leaves the dump for the `sql_file` step, which dispatches the event.
  The `bootstrap_mode` step only records the choice.
  Failure events carry a redacted, capped message (`BackupFailedEvent::getMessage()`, `RestoreFailedEvent::getError()`,
  `SetupStepFailedEvent::getError()`): forward that one. `RestoreFailedEvent::getException()` is the raw throwable for
  in-memory use only; it may quote the database password, so never persist or forward it.

- *Other ports*: `Security\SiteBackupAccessCheckerInterface` (`security.access_checker`, panel authorisation, receives
  the token user or `null`); `Storage\BackupHistoryStorageInterface`, `Storage\RestoreProgressStorageInterface`,
  `Setup\Storage\SetupProgressStorageInterface`, `Setup\DurableSetupDoneStoreInterface` (the bundle's own state);
  `Remote\BackupRemoteTargetInterface` (or `backup.remote.flysystem_storage`), `Crypto\ArchiveEncryptorInterface`;
  `Setup\SetupNeedDetectorInterface` with `#[AsSetupNeedDetector]`, `Setup\SetupTabCheckerInterface` with
  `#[AsSetupTabChecker]`.
- *Runtime settings from your own store (1.40+, REQ-RUNTIME-004)*: implement
  `Settings\SiteBackupConfigProviderInterface` in your infrastructure layer and alias the port. The bundle asks it on
  every use and validates what it returns (timeouts clamped, an invalid retention deletes nothing). Do not memoize across
  requests. Connection URLs, keys, the password hash and security switches are env-only and not on the port. Or use the
  built-in Instance Settings source (`runtime_settings.source: instance_settings`): see
  [CONFIGURATION](CONFIGURATION.md#runtime-settings-req-runtime-004).

  ```php
  use Nowo\SiteBackupBundle\Settings\SiteBackupConfig;
  use Nowo\SiteBackupBundle\Settings\SiteBackupConfigProviderInterface;

  final readonly class OpsBackupSettings implements SiteBackupConfigProviderInterface
  {
      public function __construct(
          private OpsSettingsRepository $settings, // your application port
          private SiteBackupConfigProviderInterface $configured, // Nowo\...\ConfiguredSiteBackupConfigProvider
      ) {}

      public function current(): SiteBackupConfig
      {
          return $this->configured->current()->with(
              processTimeout: $this->settings->int('backup.process_timeout'),
              retentionKeepLast: $this->settings->int('backup.keep_last'),
          );
      }
  }
  ```

  ```yaml
  # config/services.yaml
  App\Infrastructure\Backup\OpsBackupSettings:
      arguments: { $configured: '@Nowo\SiteBackupBundle\Settings\ConfiguredSiteBackupConfigProvider' }
  Nowo\SiteBackupBundle\Settings\SiteBackupConfigProviderInterface: '@App\Infrastructure\Backup\OpsBackupSettings'
  ```

- Mark controllers that must stay reachable during a restore with `#[ExcludeFromRestore]`.
- Gates, resolvers, provisioners and steps must be stateless (FrankenPHP worker mode, kernel reset false): keep the
  authenticated flag in the session, never in a property.
- The test suite boots such a host (`tests/Integration/Kernel/DddHostKernel.php`, adapters under
  `tests/Support/Ports/` with no Symfony import) and checks its gate answers exactly like a standard host's.

**Known limitations.** Database dump/import supports MySQL/MariaDB only.
