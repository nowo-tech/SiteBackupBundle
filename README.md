# Site Backup Bundle

[![CI](https://github.com/nowo-tech/SiteBackupBundle/actions/workflows/ci.yml/badge.svg)](https://github.com/nowo-tech/SiteBackupBundle/actions/workflows/ci.yml) [![Packagist Version](https://img.shields.io/packagist/v/nowo-tech/site-backup-bundle.svg?style=flat)](https://packagist.org/packages/nowo-tech/site-backup-bundle) [![Packagist Downloads](https://img.shields.io/packagist/dt/nowo-tech/site-backup-bundle.svg)](https://packagist.org/packages/nowo-tech/site-backup-bundle) [![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE) [![PHP](https://img.shields.io/badge/PHP-8.2%2B-777BB4?logo=php)](https://php.net) [![Symfony](https://img.shields.io/badge/Symfony-7.4%20%7C%208.0%20%7C%208.1%2B-000000?logo=symfony)](https://symfony.com) [![GitHub stars](https://img.shields.io/github/stars/nowo-tech/SiteBackupBundle.svg?style=social&label=Star)](https://github.com/nowo-tech/SiteBackupBundle) [![Coverage](https://img.shields.io/badge/Coverage-99.2%25-brightgreen)](#tests-and-coverage)

> ⭐ **Found this useful?** [Install from Packagist](https://packagist.org/packages/nowo-tech/site-backup-bundle) · Give it a **star** on [GitHub](https://github.com/nowo-tech/SiteBackupBundle) so more developers can find it.

**Site Backup Bundle** — Create an **integral website backup** (selected paths + optional DB dump + SHA-256 `MANIFEST.json`), restore it safely behind a **loading page UI**, and finish cold bootstrap with a **setup wizard** (DB, migrations, admin, sample data). Tested on Symfony **7.4**, **8.0**, and **8.1** · PHP 8.2+ (Symfony 8.x requires PHP 8.4+).

![FrankenPHP Friendly Worker Mode](docs/images/frankenphp-friendly.png)

This bundle is **FrankenPHP worker mode friendly**.

<table>
  <tr>
    <td align="center" width="50%">
      <img src="docs/images/demo/panel-archives.webp" alt="Backup panel listing two archives with Verify, Restore and Delete actions after a backup was created" />
      <br /><sub>Backup panel — archives with verify / restore / delete, UiKit page contract in the host layout</sub>
    </td>
    <td align="center" width="50%">
      <img src="docs/images/demo/panel-restore-confirm.webp" alt="Restore confirmation dialog asking to type the backup id" />
      <br /><sub>Type-to-confirm restore (CSRF-protected, no inline JavaScript)</sub>
    </td>
  </tr>
  <tr>
    <td align="center" colspan="2">
      <img src="docs/images/demo/setup-wizard.webp" alt="Setup wizard at the bootstrap step with steps indicator, setup reasons and log" width="60%" />
      <br /><sub>Cold-start setup wizard on the guest layout — renders before the app has a database schema or users</sub>
    </td>
  </tr>
</table>

## Features
- **Integral backup** — Configurable include paths, exclude patterns, optional `database_dump_command`, `.tar.gz` + sidecar metadata.
- **Integrity** — Per-file SHA-256 in `MANIFEST.json` plus archive SHA-256; `verify` before restore.
- **Safe restore** — Validate → extract to staging → apply with protected paths → progress JSON; `var/site-backup/` never overwritten mid-restore.
- **Incremental backups (1.36+, opt-in)** — chains of a full backup plus incrementals: the schema's own MySQL binary log events (filtered event by event on shared servers; captured with the Oracle `mysqlbinlog`, binlog coordinates recorded by the dump) and file deltas against a SHA-256 manifest; `restore-chain` restores to the head or to any second (`--until`), verifying the whole chain before touching anything; chain-aware retention — see [docs/USAGE.md](docs/USAGE.md#incremental-backups-136).
- **Loading page** — While restore is active, `kernel.request` returns **HTTP 503** with a progress UI (polls `/_site_backup/progress.json`); panel stays reachable.
- **Setup wizard** — Cold start / post-restore: bootstrap mode (guided vs full SQL), DB, migrations/schema, YAML **tabs** + checkers, `advance_mode`, idempotent loaders, super-admin, optional sample data; durable progress (`filesystem` / `doctrine` / `cache` / `cache_doctrine` / `chain`); MySQL **cold-start schema gate** (`setup.cold_start.require_application_tables`) — see [docs/SETUP-WIZARD.md](docs/SETUP-WIZARD.md).
- **Admin panel** — Create / verify / restore (type-to-confirm) / delete under `/_site_backup` (password gate + CSRF), on the [UiKit page contract](docs/TEMPLATES.md): themed once with `nowo_ui_kit`, rendered in your admin / guest layouts. Password attempts are rate-limited per client IP (`security.login_throttle`, on by default: friendly HTTP 429 + `Retry-After`) and the session id is rotated after login.
- **CLI** — `create`, `list`, `verify`, `restore`, `setup`, `setup-status`, `setup-reset`, `setup-token` (one-time web wizard token; the wizard is default-deny since 1.27), `hash-password`, `db-dump` (built-in `database_dump_command`: mysqldump from `DATABASE_URL`, password via `MYSQL_PWD`).
- **Worker-friendly performance** — per-worker TTL memos (`setup.worker_memo`) so schema probes and the progress-table DDL do not run on every FrankenPHP request; opt-in `bump_time_limit` for long setup / panel requests.
- **Production hardening** — opt-in `security_guard` refuses empty / placeholder setup token, panel hash and `APP_SECRET` outside dev/test; templates carry the request `csp_nonce` and use no inline event handlers.

## Installation
```bash
composer require nowo-tech/site-backup-bundle
```

With **Symfony Flex**, the recipe registers the bundle and config. Without Flex, see [docs/INSTALLATION.md](docs/INSTALLATION.md).

```yaml
# config/routes.yaml
nowo_site_backup:
    resource: '@NowoSiteBackupBundle/Resources/config/routes.yaml'
```

## Requirements
- PHP `>=8.2` (<8.7); **Symfony 8.0** and **8.1** require **PHP 8.4+**
- Symfony **7.4**, **8.0**, or **8.1** (`composer.json` requires `^7.4 || ^8.0`; Symfony 7.0–7.3 are no longer installable since v1.19)
- `tar` available on the host/container for archive create/extract
- Twig for the restore page, panel, and setup wizard templates

## Configuration
```yaml
nowo_site_backup:
    enabled: true
    backup:
        include_paths: [config, public, templates, src, composer.json, composer.lock]
        database_dump_command: 'php %kernel.project_dir%/bin/console nowo:site-backup:db-dump --no-debug'
    web_ui:
        path_prefix: '/_site_backup'
        # layout_template: null         # null = nowo_ui_kit.layouts.admin (panel pages)
        # guest_layout_template: null   # null = nowo_ui_kit.layouts.guest (sign-in + setup wizard; no DB-backed Twig)
    security:
        password_protection: true
        password_hash: '%env(SITE_BACKUP_PASSWORD_HASH)%'
        access_roles: [ROLE_ADMIN]
        # allow_unauthenticated: false
        # login_throttle: { enabled: true, limit: 5, interval: '15 minutes' }   # defaults (v1.17+)
    setup:
        admin_provisioner: App\Setup\AdminUserProvisioner
        # worker_memo: { schema_probe_ttl: 60, progress_ddl_ttl: 3600 }   # defaults
    # bump_time_limit: true        # set_time_limit(process_timeout) on setup + panel requests
    # security_guard: { enabled: true, forbidden_setup_tokens: ['app-local-setup'] }
```

## Usage
```bash
php bin/console nowo:site-backup:create -l "pre-deploy"
php bin/console nowo:site-backup:verify <id>
php bin/console nowo:site-backup:restore <id> -y
```

Open `/_site_backup` to manage backups from the UI. During restore, visitors see the loading page; the panel and progress endpoint keep working. For cold DB / post-restore, open `/_setup` (see [docs/SETUP-WIZARD.md](docs/SETUP-WIZARD.md)).

See [docs/USAGE.md](docs/USAGE.md).

## Demo
| Demo | Symfony | PHP | Default port |
| --- | --- | --- | --- |
| `demo/symfony8` | **8.1** | 8.5 | **8056** |

Runs **FrankenPHP + Caddy** (`FRANKENPHP_MODE=worker` by default). See [docs/DEMO-FRANKENPHP.md](docs/DEMO-FRANKENPHP.md).

```bash
make -C demo help
make -C demo up-symfony8
```

## Development
```bash
make up
make install
make test
make cs-check
make phpstan
make igor
make release-check
```

## Documentation

- [Installation](docs/INSTALLATION.md)
- [Configuration](docs/CONFIGURATION.md)
- [Usage](docs/USAGE.md) — including [Standard host and DDD host](docs/USAGE.md#standard-host-and-ddd-host)
- [Contributing](docs/CONTRIBUTING.md)
- [Code of Conduct](CODE_OF_CONDUCT.md)
- [Changelog](docs/CHANGELOG.md)
- [Upgrading](docs/UPGRADING.md)
- [Release](docs/RELEASE.md)
- [Security](docs/SECURITY.md)
- [Engram](docs/ENGRAM.md)
- [Spec-driven development](docs/SPEC-DRIVEN-DEVELOPMENT.md)
- [GitHub Spec Kit](docs/SPEC-KIT.md)

### Additional documentation

- [PSR evaluation (REQ-CS-007)](docs/PSR.md)
- [Templates (UiKit page contract)](docs/TEMPLATES.md)
- [Setup Wizard (cold start & post-restore)](docs/SETUP-WIZARD.md)
- [Concurrency (locks, 409 answers, several servers)](docs/CONCURRENCY.md)
- [Demo (FrankenPHP)](docs/DEMO-FRANKENPHP.md)
- [GitHub CI notes](docs/GITHUB_CI.md)

## Tests and coverage
- Tests: PHPUnit (PHP)
- PHP: **99.14%** Lines (11734/11836; 2105 PHPUnit tests, 1.42.0 branch head, local run 2026-12-13; v1.41.1 CI: 99.18%; gate ≥ **99%** via `make coverage-check`)
- Residual OS/defensive branches: see [docs/COVERAGE.md](docs/COVERAGE.md)

## License and author
MIT · [Nowo.tech](https://nowo.tech)
