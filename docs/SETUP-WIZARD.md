# Setup Wizard (cold start & post-restore)

## Table of contents

- [Problem](#problem)
- [Product idea](#product-idea)
- [Modes and site gate](#modes-and-site-gate)
  - [Progress storage](#progress-storage)
- [UI flows](#ui-flows)
  - [A — Fresh install (no DB)](#a--fresh-install-no-db)
  - [B — Post-restore (files OK, DB cold)](#b--post-restore-files-ok-db-cold)
  - [C — Headless / CI](#c--headless--ci)
  - [UI chrome (single composition)](#ui-chrome-single-composition)
- [Wizard engine](#wizard-engine)
  - [Contracts](#contracts)
- [Built-in step types](#built-in-step-types)
  - [Host step types (1.35+)](#host-step-types-135)
- [Tabs, checkers, and advance mode](#tabs-checkers-and-advance-mode)
  - [Reusable Twig (REQ-TWIG-001 / REQ-UI-001)](#reusable-twig-req-twig-001--req-ui-001)
- [Configuration (polyvalent)](#configuration-polyvalent)
  - [App-owned pieces (required for full wizard)](#app-owned-pieces-required-for-full-wizard)
- [Profiles](#profiles)
- [Security](#security)
- [Idempotency contract](#idempotency-contract)
- [Integration with backup / restore](#integration-with-backup--restore)
- [Locale-in-path (dual URLs)](#locale-in-path-dual-urls)
- [Twig overrides](#twig-overrides)
- [CLI](#cli)
- [Events](#events)
- [Implementation roadmap](#implementation-roadmap)
  - [Non-goals (keep polyvalent)](#non-goals-keep-polyvalent)

## Problem

Two situations leave the site **unusable** if you only show a static loading page:

1. **Fresh install** — no database (or empty schema), no admin user, no seed data.
2. **Restore from scratch** — files restored, but DB missing / dump not imported / migrations not applied.

Operators need a **guided UI** that can create the DB, run schema/migrations, load minimal SQL, run idempotent loaders, create a super-admin, and optionally load demo data — without SSH for every project.

## Product idea

Extend Site Backup with a **Setup Wizard** (same bundle, separate subsystem under `setup:`):

| Concern | UI | Goal |
| --- | --- | --- |
| **Restore** | Loading page (progress bar) | Don’t serve a half-restored app |
| **Setup** | Multi-step wizard | Bring an empty/broken DB to a bootable app |

One **site gate** decides what visitors see. The wizard is **declarative and pluggable** so each app defines its own pipeline (Doctrine, SQL files, custom commands, own User entity).

```mermaid
flowchart TD
  req[HTTP request] --> gate{Site gate}
  gate -->|restore active| load[Restore loading page 503]
  gate -->|setup required| wiz[Setup wizard /_setup]
  gate -->|ready| app[Normal application]
  wiz --> steps[Step pipeline]
  steps --> done[Write setup.done]
  done --> app
```

## Modes and site gate

Priority (first match wins):

1. **Restore mode** — `RestoreProgress.active` → restore loading page (existing behaviour).
2. **Setup mode** — any `SetupNeedDetectorInterface` says “needed” → wizard (until `setup.done` clears the gate).
3. **Ready** — normal kernel.

**Fast path (v1.13.7+):** when `setup.short_circuit_when_done: true` (default), `SetupNeedEvaluator` returns “not required” immediately if the `setup.done` file marker exists **or** `DurableSetupDoneStoreInterface::isDone()` is true — without calling detectors. That avoids repeated Doctrine / host catalog probes on every request after setup. Set `short_circuit_when_done: false` only when a host detector must re-open the gate after done (unusual).

**Re-open after done (v1.15+):** with `setup.reopen_when_detector_requires: true` (default `false`), the fast path no longer hides detectors. When `setup.done` or the durable store says complete **but** a tagged `SetupNeedDetectorInterface` still reports setup required (e.g. platform catalogs were wiped), `SetupNeedEvaluator` calls `SetupWizardReopener::reopen()`: it removes `setup.done`, calls `DurableSetupDoneStoreInterface::clearDone()` and resets persisted progress, then reports setup as required so the wizard can run again (no `/` ↔ `/setup` loop). This trades the fast path for **one detector pass per request**, so keep detectors cheap (the built-in Doctrine detectors reuse a healthy answer for `setup.worker_memo.schema_probe_ttl`, default 60 s; host detectors should do the same or rely on a cheap signal). `SetupWizardReopener` is a public service hosts can inject instead of copying the clear-done / reset-progress logic; host-owned flags outside SiteBackup must still be cleared by the host. **Guards (audit IN-L2, fixed in 1.32):** the flag now uses the 1.31 reopen guards below (site gate only, main `GET` / `HEAD` outside the setup, panel and excluded paths; a throwing detector counts as "not required" and is logged), and once setup is done `doctrine_connect` / `doctrine_schema_empty` are not reopen signals, so a database blip no longer re-opens a live wizard. Every other detector must follow the reopen detector contract while the flag is on; prefer `reopen: true` (v1.31) on the one detector that needs it.

**Per-detector re-open (v1.31+):** `#[AsSetupNeedDetector(priority: 50, reopen: true)]` (or the tag attribute `reopen: true` on `nowo.site_backup.setup_need_detector`) keeps that detector evaluated after setup is done while the others stay behind the fast path. When it reports setup required, the wizard is re-opened exactly as above. The cost is that one detector on every request, not a full pass.

Reopen detector contract (audit IN):

- **Never fail to `true`.** Return `false` when the detector cannot decide (database down, cold start, timeout). It runs on anonymous traffic of a live site; a fail-true detector turns a transient error into a durable reopen (cleared `setup.done`, cleared durable store, reset progress). A detector that throws is treated as "not required" and logged at warning level, so throwing is safe; returning `true` on error is not.
- **Only the site gate reopens**, and only on a main `GET` / `HEAD` request outside the setup path, the panel path and the `exclusions`. The wizard, the panel, `SetupDbDoneGuard` and the commands (`nowo:site-backup:setup-status`, `setup-token`) never evaluate reopen detectors.
- **A wizard step must clear the condition.** If no step can fix what the detector reports, every navigation after completion reopens the wizard again and resets progress (a loop). Pair each reopen detector with the step that fixes it (e.g. the catalogs seed).
- The tag attribute must be a boolean; `"true"` / `"false"` (XML) are normalised, any other value fails the container compilation.

**Re-opened wizard: missing steps only (v1.32+, audit IN-I1):** `SetupWizardReopener::reopen()` writes `setup.reopened` (`setup.reopened_marker_file`) before it clears `setup.done` / the durable store. While the marker exists, `SetupOrchestrator::getSteps()` and `advance()` leave out the initial-install-only steps (`InitialInstallOnlySteps`): `admin_user`, `database_url`, `bootstrap_mode` and `sql_file` (also when wrapped by `when_answer` / tab metadata), plus host steps that implement `InitialInstallOnlyStepInterface`. They are neither listed nor run, whatever the page POST, the JSON API or the CLI sends; the wizard template gets `reopened: true`. Other steps (migrations, seeds, cache clear…) run as usual, and the steps already satisfied are skipped by their own `isComplete()`. The marker is removed when the wizard completes, or by `nowo:site-backup:setup-reset --initial` (an operator who really wants a full install again, e.g. a new admin). The default marker path follows the directory of `done_marker_file`.

**Limits (audit IR):** the marker is a local file. A new node, an autoscaled container or a `var/` wipe while a reopen is open sees "not done, not reopened", which is an initial install with every step (IR-L1 b); keep `setup.done` and `setup.reopened` on shared or persistent storage. A durable reopened state is a follow-up. A plain `setup-reset` (without `--initial`) on an instance that was never reopened, or deleting `setup.done` by hand without a durable store, also gives a full install: that is an operator action, not reachable from HTTP (IR-I2). Host step services, `console` and `sample_data` steps still run on a reopen unless they implement `InitialInstallOnlyStepInterface` (IR-I3). If `reopen()` fails (the marker cannot be written), the site gate logs a warning and the instance stays done (IR-L2).

**Gate audience (v1.31+):** `setup.gate: guests_and_admins` redirects only guests and holders of `setup.gate_admin_role` (default `ROLE_ADMIN`) while setup is required; other signed-in users keep browsing and their requests skip the detectors. The listener then runs after the firewall (priority 7). Default `all`. See [SECURITY](SECURITY.md#gate-audience-setupgate-131). `gate_admin_role` is any `is_granted()` attribute and is not validated: a typo (`ROLE_ADMN`) or a role your users never get (not in their roles nor reachable through `role_hierarchy`) means admins are never redirected. Check it with `bin/console debug:config security role_hierarchy` and a signed-in admin.

```php
#[AsSetupNeedDetector(priority: 60, reopen: true)]
final class PlatformCatalogsSetupNeedDetector implements SetupNeedDetectorInterface { /* cheap check */ }
```

```yaml
nowo_site_backup:
    setup:
        gate: guests_and_admins
        gate_admin_role: ROLE_ADMIN
```

**Per-worker memo (v1.16+):** in FrankenPHP worker mode `kernel.reset` runs between requests, so a per-request flag does not save anything. `setup.worker_memo` keeps two TTL memos per worker that are **not** reset per request:

- `schema_probe_ttl` (default `60`): a *positive* answer from the cold-start checker (`MemoizedSchemaExistenceChecker` wraps `MysqlSchemaExistenceChecker`), `DoctrineConnectDetector` (DB reachable) and `DoctrineSchemaEmptyDetector` (tables present) is reused for the TTL. Negative answers (empty DB, wizard running) are never cached, so the gate reacts as soon as migrations create the schema. After dropping the schema on a running worker, the gate notices within the TTL.
- `progress_ddl_ttl` (default `3600`): `CREATE TABLE IF NOT EXISTS` for the Doctrine progress / step-journal tables runs at most once per worker and TTL (a dropped table is still re-created on the first failing query).

Set either to `0` to restore the pre-1.16 behaviour.

**Long requests:** with `bump_time_limit: true`, main requests under the setup prefix (and `/{locale}` variants) and the panel prefix call `set_time_limit(process_timeout)` (or `bump_time_limit_seconds`) at `kernel.request` priority 512, so automatic `advance` chains of migrate / seed subprocesses are not killed by a short prod `max_execution_time`.

Detectors (wired in `SetupNeedEvaluator` via tag `nowo.site_backup.setup_need_detector`; built-ins toggled under `setup.detectors`):

| Detector | When it triggers |
| --- | --- |
| `MarkerFileDetector` | `var/site-backup/setup.required` exists or `setup.done` missing (when `require_done_marker: true`) |
| `DoctrineConnectDetector` | DBAL cannot connect |
| `DoctrineSchemaEmptyDetector` | connected but no tables |
| `IncompleteSetupProgressDetector` | progress phase is `running` / `waiting_input` / `failed` (and `setup.done` is absent) — resumes mid-wizard even if markers/`var/` were wiped when using Doctrine/`chain` storage |
| **Custom (app)** | `#[AsSetupNeedDetector(priority: …)]` + `SetupNeedDetectorInterface` (same idea as tab `#[AsSetupTabChecker]`) |

**Gate detector ≠ tab checker.**

| Concern | API | Wired by |
| --- | --- | --- |
| Site gate “open setup?” | `SetupNeedDetectorInterface` + `#[AsSetupNeedDetector]` | Tag `nowo.site_backup.setup_need_detector` → `SetupNeedEvaluator` |
| Wizard tab needs input / blocked | `SetupTabCheckerInterface` + `#[AsSetupTabChecker]` | Profile YAML `checker: App\Setup\MenusTabChecker` |

Do not write `setup.required` from an app subscriber to encode app health — register a detector instead (avoids sticky markers across container recreates).

```php
use Nowo\SiteBackupBundle\Attribute\AsSetupNeedDetector;
use Nowo\SiteBackupBundle\Setup\SetupNeedDetectorInterface;

#[AsSetupNeedDetector(priority: 50)]
final class PlatformCatalogsSetupNeedDetector implements SetupNeedDetectorInterface
{
    public function isSetupRequired(): bool { /* menus / breadcrumbs missing? */ }

    public function getReason(): string { return 'platform catalogs missing'; }
}
```

Tab example (unchanged — not a gate detector):

```yaml
tabs:
  - type: custom
    id: menus
    label: setup.tab.custom
    checker: App\Setup\MenusTabChecker   # SetupTabCheckerInterface
    runner:
      type: console
      command: 'app:menus:sync'
```

### Progress storage

| `setup.progress_storage` | Behaviour |
| --- | --- |
| `filesystem` (default) | JSON at `setup.progress_file` (`var/site-backup/setup-progress.json`) |
| `doctrine` | Singleton row in DBAL table `setup.progress_table` (default `nowo_site_backup_setup_progress`); table auto-created on first write |
| `chain` | Write JSON **and** DB when possible; **load prefers DB** so wiping `var/` does not lose the current step |
| `cache` | PSR-6 pool (`setup.progress_cache_pool`, default `cache.app`) — no `var/` JSON |
| `cache_doctrine` | Cache + DB; **load prefers DB**; soft-fails Doctrine until schema exists |

**Cold-start (no migrations yet):** the first wizard steps often run **before** the host database exists or before Symfony Migrations have been applied. Progress/step tables are created with **runtime DDL** (`CREATE TABLE IF NOT EXISTS`, column types from the connection's DBAL platform: MySQL, MariaDB, PostgreSQL and SQLite since 1.37; only SQLite before) on first DBAL use — **never** via a Doctrine Migration shipped by this bundle. Until DBAL is usable, `chain` keeps filesystem JSON and `cache` / `cache_doctrine` keep the PSR-6 pool as the source of truth (soft-fail DB mirrors, with one warning per request on the `site_backup` channel since 1.37). With `cold_start.require_application_tables: true` (default), an empty MySQL schema stays cold until host migrations create non-`nowo_site_backup_*` tables.

**Per-step journal (doctrine / chain / cache_doctrine):** when `setup.progress_step_rows` is `true` (default), each save also upserts rows into `setup.progress_steps_table` (default `nowo_site_backup_setup_step`: `profile`, `step_id`, `status`, `finished_at`, …). Resume still uses `completed_step_ids` (merged from journal on load). Operators can query the last finished step without decoding the singleton JSON payload.

Progress payload includes `started_at`, `current_step_id`, `phase`, `percent`, `completed_at`, plus log/answers.

**Durable setup done (v1.12+):** file marker `setup.done` is ephemeral in container images. Host apps that persist completion in the database implement `DurableSetupDoneStoreInterface` and replace the default `NullDurableSetupDoneStore` alias. Enable `setup.durable_done.enabled: true` to register `SetupDbDoneRedirectSubscriber` (priority 3), which closes the wizard and heals markers/progress from the durable store when detectors no longer require setup. With `short_circuit_when_done` (default true), a durable `isDone()` also skips detectors on the site gate (same fast path as the file marker). Custom stores must implement `clearDone()` (v1.15+; no-op allowed) — it is invoked when `reopen_when_detector_requires` re-opens the wizard.

**Cold-start schema gate (v1.12+ / v1.13+):** when `setup.cold_start.enabled: true`, `ColdStartSchemaGateSubscriber` probes MySQL schema reachability (DBAL `SELECT 1` or `setup.cold_start.mysql_*` PDO fallback) and redirects other paths to the setup prefix until the schema exists. With `require_application_tables: true` (default since 1.13), an empty named schema is still treated as cold. Safe paths (`setup.cold_start.safe_path_prefixes`, default includes `/health/`, `/_wdt`, …) bypass the redirect; `stop_propagation` prevents lower-priority listeners from assuming a working schema.

After a successful wizard finish: write `setup.done`, remove `setup.required`, emit `SetupCompletedEvent`.

During setup, the gate **blocks** the rest of the site (503 or soft redirect to `/_setup`) except:

- wizard routes (`/_setup`, `/_setup/api/*`, and `/{_locale}/_setup…` when `setup.locale.in_path` is `always`/`both`)
- health exclusions
- optional restore panel (ops)

## UI flows

### A — Fresh install (no DB)

```
/_setup
  1. Welcome + requirements checklist (PHP ext, tar, writable var/)
  2. Bootstrap mode:
       • Guided — create admin later in the wizard
       • Full database — import a .sql dump (skips admin form if users exist)
  3. Database DSN form (optional; skip if DATABASE_URL already works)
  4. Create DB + cache clear
  5. If full database: import SQL (path or var/site-backup/full-import.sql)
  6. Migrations (idempotent) + optional app console/SQL loaders (menus, breadcrumbs, …)
  7. Create initial super-admin (form) — skipped when skip_if_admin_exists and users present
  8. Optional: “Load sample data?” (yes/no) when configured
  9. Done → link to login / homepage
```

Starting the wizard marks `setup.required` so visitors stay on `/_setup` until `setup.done` is written. For greenfield apps that must never serve the app before setup, set `require_done_marker: true`.

### B — Post-restore (files OK, DB cold)

Same wizard, **profile** `post_restore`:

- Prefer `import_sql` from `var/site-backup/last-restore-dump.sql` when present
- Then migrations (if dump was schema-only) or skip schema when dump is full
- Skip sample data by default
- Still offer “create admin” only if no users table row matches provisioner check

### C — Headless / CI

```bash
php bin/console nowo:site-backup:setup --profile=fresh_install --no-interaction \
  --admin-email=ops@example.com --admin-password=...
```

Same pipeline as the UI; interactive steps fail unless options are passed.

### UI chrome (single composition)

Public setup surface (not a dashboard of cards):

- Brand / app name (from config)
- One headline + one short line
- Step indicator (1…N)
- Main panel = current step only
- Footer: Back / Continue (or auto-advance on runner steps)

Templates under `@NowoSiteBackupBundle/setup/…` (REQ-TWIG-001 overridable).

Progress for long steps: poll `GET /_setup/api/progress` (same pattern as restore `progress.json`). It requires the setup token (`?token=` / `X-Setup-Token`: the static `setup_token` or the one-time token of `nowo:site-backup:setup-token`) and never returns `answers`. `POST /_setup/api/advance` answers 404 whenever setup is not required and always needs a token; `profile` in its payload is only honoured before a run started (afterwards the stored profile is used). A `GET /_setup` never starts or advances a run (1.27+): an idle run starts with the Continue POST.

## Wizard engine

### Contracts

```php
interface SetupStepInterface
{
    public function getId(): string;
    public function getLabel(): string;
    /** @return 'auto'|'form'|'confirm' */
    public function getUiKind(): string;
    public function isEnabled(SetupContext $ctx): bool;
    public function isComplete(SetupContext $ctx): bool; // idempotent skip
    public function run(SetupContext $ctx, SetupStepInput $input): SetupStepResult;
}

interface SetupNeedDetectorInterface  // site gate (tagged); not a tab checker
{
    public function isSetupRequired(): bool;
    public function getReason(): string;
}

interface AdminUserProvisionerInterface
{
    public function adminExists(): bool;
    /** @param array{email: string, password: string, roles?: list<string>} $data */
    public function createAdmin(array $data): void;
}
```

`SetupContext` holds: profile name, project dir, progress storage, bag of answers (DSN, flags), selected options (sample data yes/no).

`SetupOrchestrator`:

1. Resolve profile → ordered step ids
2. Skip steps where `isComplete()` is true
3. Run next step; persist progress JSON
4. On form steps, wait for POST input
5. On failure: mark failed, keep UI on that step with error (retryable)

Steps registered via:

- YAML declarations (built-in types), and/or
- Tagged services `nowo.site_backup.setup_step`

## Built-in step types

| Type | What it runs | Notes |
| --- | --- | --- |
| `requirements` | PHP version, extensions, writable dirs | Form = checklist UI only |
| `database_url` | Validate / optionally write `.env.local` | Never commit secrets; optional |
| `console` | `Process` → `php bin/console …` | Timeout = `process_timeout` |
| `database_create` | `doctrine:database:create --if-not-exists` | Shortcut over `console` |
| `cache_clear` | `cache:clear` | Always before schema when configured |
| `schema_update` | `doctrine:schema:update --force` | Mutually exclusive with migrate in same profile (or ordered explicitly) |
| `migrations` | `doctrine:migrations:migrate --no-interaction` | Preferred for apps that ship migrations |
| `sql_file` | Execute `.sql` paths (glob); honour answer `sql_import_path` | Seed / full dump import |
| `bootstrap_mode` | Form: `guided` \| `full_database` (+ optional path) | Sets answers for `when_answer` |
| `admin_user` | Calls `AdminAccountProvisionerInterface::createAdminAccount(AdminUserData)` (1.35+; the deprecated `AdminUserProvisionerInterface::createAdmin(array)` still works) | Skipped when admin exists |
| `sample_data` | Runs configured console commands | Only if user opted in |
| `marker` | Write/remove lock files | `setup.done`, clear `setup.required` |
| `custom` | App Twig + optional `runner` / `checker` | Declared under `profiles.*.tabs` |

**Database connection (1.35+).** `setup.dbal_connection` (default `doctrine.dbal.default_connection`) is the
connection of every DBAL use of the wizard: the progress storages (`doctrine`, `chain`, `cache_doctrine`), the
per-step journal, the `doctrine_connect` / `doctrine_schema_empty` detectors, the `sql_file` import (PDO importer)
and the cold-start schema gate. Pointing it at another connection moves all of them, so the SQL seeds are imported
into that connection's database. The `console` steps (`migrations`, `schema_update`, …) run the host's own commands
and keep the host's Doctrine configuration.

Generic **`console`** is the escape hatch: any idempotent app command (`app:load-taxonomy`, `app:seed-roles`, …).

### Host step types (1.35+)

A host service implementing `SetupStepInterface` becomes a step type with `#[AsSetupStep(type: 'seed_tenants')]` (or
the tag `nowo.site_backup.setup_step` with a `type` attribute) and is used like a built-in:
`- { type: seed_tenants }`. The `when_answer`, `checker`, `template`, `label_domain` and `description` keys wrap it
like any other tab.

- The type is lower-case letters, digits and `_`; a built-in type name (the table above, `custom` included) or a type
  registered twice fails the container build, so a host step never replaces the admin creation, the `.env.local`
  rewrite or the SQL import.
- A host step is one shared service with one step id: use its type at most once per profile (twice fails the build,
  and `SetupStepFactory::createAll()` refuses it at runtime).
- Implement `InitialInstallOnlyStepInterface` on a step that creates users, rewrites secrets or replaces data: a
  re-opened wizard skips it like the built-in initial-install steps.
- Steps run inside the wizard, behind the same setup access token and gating as the built-ins. Keep them stateless
  (FrankenPHP worker mode) and idempotent.

## Tabs, checkers, and advance mode

Prefer **`setup.profiles.<name>.tabs`** (ordered). When `tabs` is non-empty it replaces `steps` for that profile. Each tab may set:

| Field | Role |
| --- | --- |
| `label` / `description` | Translation ids (`label_domain` default `NowoSiteBackupBundle`) |
| `checker` | Service id / FQCN implementing `SetupTabCheckerInterface` (`ok` / `needs_input` / `blocked`) |
| `template` | Optional Twig body for `waiting_input` — prefer a **bundle** logical name (see below) |
| `runner` | Nested built-in step (e.g. `console`) when `type: custom` |

`#[AsSetupTabChecker]` tags the service; YAML still binds it with `checker: …`.

`advance_mode: automatic|manual` (global `setup.advance_mode` or per profile): automatic chains auto tabs until interaction; manual runs one auto tab per Continuar. Interactive tabs always pause. Headless CLI always behaves as automatic.

### Reusable Twig (REQ-TWIG-001 / REQ-UI-001)

Bundle templates are the **default product UI**. Apps should:

1. **Use the shipped wizard** (`@NowoSiteBackupBundle/setup/...`) so `composer update` keeps UX improvements without re-implementing screens.
2. **Customize only via overrides** under `templates/bundles/NowoSiteBackupBundle/<subpath>` (same relative path) — overrides always win; omit the file to fall back to the package.
3. Prefer **partials / blocks** over copying whole pages. For a `custom` tab, omit `template` (built-in Continuar) or point at a bundle partial, e.g. `@NowoSiteBackupBundle/setup/_continue_form.html.twig`. Avoid `@App/...` forks unless the host truly needs a one-off screen.

```yaml
# Good: checker + runner; UI stays in the bundle
- id: menus
  type: custom
  label: setup.tab.custom   # or app translation id + label_domain
  description: setup.check.needs_input
  checker: App\Setup\Checker\MenusReadyChecker
  runner: { type: console, command: 'app:menus:sync' }
  # template omitted → @NowoSiteBackupBundle/setup/_continue_form.html.twig via wizard
```

## Configuration (polyvalent)

```yaml
nowo_site_backup:
    setup:
        enabled: true
        path_prefix: '/_setup'
        # Optional locale-in-path (default never = bare /_setup)
        # locale:
        #     in_path: both          # never | always | both
        #     default: en
        #     enabled: [en, es]
        #     unlocalized: redirect  # serve | redirect
        # When true, missing setup.done forces wizard (good for fresh clones)
        require_done_marker: true
        brand_name: '%env(default:APP_NAME:APP_NAME)%'
        process_timeout: 600
        # App must bind a provisioner (or disable admin_user steps)
        admin_provisioner: App\Setup\AdminUserProvisioner
        # Survive wiping var/ (e.g. container rebuild) once DB exists:
        progress_storage: chain   # filesystem | doctrine | chain
        # progress_table: nowo_site_backup_setup_progress
        detectors:
            marker: true
            doctrine_connect: true
            doctrine_schema_empty: true
            incomplete_progress: true   # gate while wizard is mid-flight
        default_profile: fresh_install
        advance_mode: automatic   # or manual (one auto tab per Continuar in UI)
        profiles:
            fresh_install:
                # Prefer tabs when composing app-owned steps (checker/template/runner).
                # tabs: ...
                steps:
                    - { type: requirements }
                    - { type: bootstrap_mode }
                    - { type: database_url, optional: true }
                    - { type: database_create }
                    - { type: cache_clear }
                    - { type: migrations }          # or schema_update
                    - { type: sql_file, paths: ['%kernel.project_dir%/data/seed/minimal/*.sql'] }
                    - { type: console, command: 'app:seed-roles', idempotent: true }
                    - { type: admin_user, roles: ['ROLE_SUPER_ADMIN'] }
                    - { type: sample_data, when: 'opt_in', commands: ['app:load-fixtures --group=demo'] }
                    - { type: marker, write_done: true }
            post_restore:
                steps:
                    - { type: requirements }
                    - { type: database_create }
                    - { type: cache_clear }
                    - { type: sql_file, paths: ['%kernel.project_dir%/var/site-backup/last-restore-dump.sql'], if_exists: true }
                    - { type: migrations }          # no-op if already at latest
                    - { type: console, command: 'app:seed-roles', idempotent: true }
                    - { type: admin_user, skip_if_admin_exists: true }
                    - { type: marker, write_done: true }
            minimal:
                steps:
                    - { type: database_create }
                    - { type: migrations }
                    - { type: admin_user }
                    - { type: marker, write_done: true }
```

### App-owned pieces (required for full wizard)

1. **`AdminAccountProvisionerInterface`** (1.35+, typed `AdminUserData`; the array-based `AdminUserProvisionerInterface` is deprecated) — knows your User entity / hasher / roles.
2. **Idempotent console commands** — e.g. `app:seed-roles` upserts; safe to re-run.
3. **Optional SQL seeds** under `data/seed/minimal/`.
4. **Optional fixtures command** for sample data.

The bundle does **not** hardcode a User class (polyvalent).

## Profiles

| Profile | Typical use |
| --- | --- |
| `fresh_install` | Empty project / first deploy |
| `post_restore` | After Site Backup restore (auto-suggested when `last-restore-dump.sql` exists) |
| `minimal` | CI smoke / slim bootstrap |
| Custom | Apps add `profiles.my_cloud: …` |

Restore orchestrator can set `setup.required` + preferred profile `post_restore` when finishing a restore that left DB cold.

## Security

- Wizard routes are public **only while setup is required**; once `setup.done` exists, `/_setup` returns 404 or redirects home.
- **Default-deny (1.27+):** the wizard needs the **setup token** (`?token=` / env `SITE_SETUP_TOKEN`) or, without one, a one-time token from `php bin/console nowo:site-backup:setup-token [--open[=profile]]`; `setup.allow_without_token: true` is a dev-only (`kernel.debug`) opt-out. With `security_guard.enabled: true` (v1.16+) an empty or documented token (`forbidden_setup_tokens`) makes every non-local request / console command fail closed.
- Admin password never logged; CSRF on all POSTs.
- `database_url` step must not echo password back in HTML.
- `console` commands are **config-defined only** (no free-form HTTP command execution).
- Document in `docs/SECURITY.md` (attack surface: setup endpoints).

## Idempotency contract

Every auto step must be safe to retry:

| Step | Idempotent behaviour |
| --- | --- |
| `database_create` | `--if-not-exists` |
| `migrations` | migrate to latest; already-applied = success |
| `schema_update` | `--force` on empty/partial; prefer migrations when possible |
| `sql_file` | Prefer `INSERT … ON CONFLICT` / guarded inserts; or “run once” marker per file hash |
| `console` | App command must upsert; declare `idempotent: true` |
| `admin_user` | `skip_if_admin_exists` or provisioner `adminExists()` |
| `sample_data` | Fixtures purge+load only when opted in; loaders upsert |

Progress storage records `completed_steps[]` so a refresh resumes at the next incomplete step.

## Integration with backup / restore

```mermaid
sequenceDiagram
  participant Ops
  participant Restore as Restore loading UI
  participant Setup as Setup wizard
  participant App
  Ops->>Restore: restore archive
  Restore->>Restore: apply files + copy dump.sql
  Restore->>Setup: set setup.required + profile=post_restore
  Restore-->>Ops: restore completed
  Note over App: visitors still gated
  Ops->>Setup: open /_setup
  Setup->>Setup: import dump / migrate / roles / admin
  Setup->>App: setup.done
  App-->>Ops: site ready
```

Changes vs current restore behaviour:

- After restore, **do not** drop the gate immediately if detectors still say “not ready”.
- Transition: restore loading → (optional short message) → redirect to `/_setup?profile=post_restore`.

## Locale-in-path (dual URLs)

Setup wizard routes support an AuthKit-style `locale.in_path` mode for localized URLs. This is configured under `setup.locale`:

```yaml
nowo_site_backup:
    setup:
        locale:
            in_path: both          # never | always | both
            default: en
            enabled: [en, es]
            unlocalized: serve     # serve | redirect (only when both)
```

| Mode | Wizard URL | Done URL |
| --- | --- | --- |
| `never` (default) | `/_setup` | `/_setup/done` |
| `always` | `/{_locale}/_setup` | `/{_locale}/_setup/done` |
| `both` | `/{_locale}/_setup` + `/_setup` | `/{_locale}/_setup/done` + `/_setup/done` |

When `in_path: both`:

- **`unlocalized: redirect`** — bare `/_setup` redirects (302) to `/{default_locale}/_setup`.
- **`unlocalized: serve`** — bare `/_setup` renders normally with `_locale` defaulting to `locale.default`.

Localized setup URLs are automatically excluded from the restore/setup gate (no extra `exclusions.patterns` config needed). The `SetupRequestSubscriber` redirect target is locale-aware via `SetupPathPrefixResolver`.

Routes are registered by `SetupRouteLoader` (type `nowo_site_backup_setup`) instead of `#[Route]` attributes. The default mode `never` produces the same routes and paths as previous versions.

## Twig overrides

REQ-TWIG-005: bundle setup partials now use Symfony Forms end-to-end. If you override setup wizard partials or provide a custom waiting-input template, keep the form shell on `form_*` helpers and preserve the flat request field names expected by setup steps (`action`, `bootstrap_mode`, `database_url`, `email`, `password`, `sql_import_path`, ...).


**Layout and theme (1.21+, REQ-UI-003).** The wizard, done and token pages are UiKit scaffolds (`page/wizard`,
`page/auth`) on the **guest layout**: `nowo_ui_kit.layouts.guest` (default UiKit's own), or
`nowo_site_backup.web_ui.guest_layout_template` for a different one. The wizard renders before the application has a
database, schema or users — the guest layout must not need database services (the bundle's view classes use none).
Theme it once in `nowo_ui_kit.theme` (tokens, slot classes). `setup.layout_template` / `templates.setup_layout` are
deprecated aliases; a 1.x layout that only renders `nowo_site_backup_content` is wrapped by a deprecated bridge.

```yaml
nowo_ui_kit:
    layouts:
        guest: 'layouts/guest.html.twig'   # no DB-backed Twig here
```

| Template | Role |
| --- | --- |
| `setup/wizard.html.twig` | `page/wizard`: steps + "Done", data block `nowo_ui_wizard_step` (progress, reasons, error, step form, log) |
| `setup/_bootstrap_form.html.twig` | Guided vs full-database choice |
| `setup/_admin_form.html.twig` | Super-admin form |
| `setup/_sample_form.html.twig` | Sample-data opt-in |
| `setup/_database_form.html.twig` | DATABASE_URL form (hides Skip when connection failed) |
| `setup/_continue_form.html.twig` | Generic Continue (custom tabs without `template`) |
| `setup/done.html.twig` | `page/wizard` with the "Done" step current |
| `setup/token.html.twig` | `page/auth`: setup token gate (HTTP 403) |

A custom tab `template` is included inside `nowo_ui_wizard_step` with `form` (the step form) and the wizard context
(`progress`, `currentStep`, `reasons`, …); use the UiKit slots (`nowo_ui_class('form_actions')`, `btn_primary`…) in it.
Per-page overrides: `web_ui.templates.setup_wizard|setup_done|setup_token` — see [TEMPLATES.md](TEMPLATES.md).

See also [USAGE.md](USAGE.md#web-ui-on-the-uikit-page-contract-req-ui-003-121).


## CLI

| Command | Purpose |
| --- | --- |
| `nowo:site-backup:setup` | Run profile headless |
| `nowo:site-backup:setup-status` | Detectors + completed steps |
| `nowo:site-backup:setup-reset` | Remove `setup.done` (dev only; gated). `--initial` (1.32+) also removes `setup.reopened`, so the next run is an initial install |
| `nowo:site-backup:setup-token` | 1.27+: issue the one-time web wizard token (`--open[=profile]` also writes `setup.required`, `--revoke` deletes it) |

## Events

- `SetupStartedEvent`
- `SetupStepCompletedEvent`
- `SetupStepFailedEvent`
- `SetupCompletedEvent`

Apps can hook mailers, telemetry, or cache warmers.

## Implementation roadmap

| Phase | Deliverable | Status |
| --- | --- | --- |
| **P0** | Spec + config tree + detectors + gate + wizard shell | ✅ |
| **P1** | Built-in steps: `console`, `cache_clear`, `database_create`, `migrations` / `schema_update`, `sql_file`, `marker` | ✅ |
| **P2** | Interactive: `admin_user` + `sample_data` + progress API | ✅ |
| **P3** | Auto-link from restore completion → `post_restore` profile | ✅ |
| **P4** | Demo Symfony8 walks full wizard; expand coverage | Partial |

### Non-goals (keep polyvalent)

- Shipping a concrete User entity or Security firewall
- Replacing Doctrine Migrations with a proprietary migrator
- Remote agent installers / multi-tenant SaaS onboarding
- Free-form shell from the browser
