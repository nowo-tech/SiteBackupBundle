# Feature Specification: Runtime settings through a provider port (REQ-RUNTIME-004)

**Feature Branch**: `feat/1.40.0-config-provider`  
**Created**: 2026-11-30  
**Status**: Implemented (Unreleased, planned 1.40.0)  
**Input**: REQ-RUNTIME-004 wave 1, "plus SiteBackup" (owner 2026-11-30 / 2026-12-02, the host application D-20261130-06). The bundle must serve its env-style settings from `.env` or the database through one provider port, without editing the bundle or rebuilding the container. The audit gaps G1–G9 are in `.uic-work/sweep-2026-11-29/audit/SiteBackupBundle.json`, and the open Info items are ZFF-v-I1..I4 and ZFJ-I1..I3.

**Related docs**: [`docs/CONFIGURATION.md`](../../docs/CONFIGURATION.md#runtime-settings-req-runtime-004), [`docs/USAGE.md`](../../docs/USAGE.md#ddd-host), [`docs/UPGRADING.md`](../../docs/UPGRADING.md#to-1400), [`docs/SECURITY.md`](../../docs/SECURITY.md#secrets--cryptography)

---

## User Scenarios & Testing

### User Story 1: An operator raises the dump timeout from the settings screen (Priority: P1)

As an instance admin, I lower the subprocess timeout, or keep more local backups, in the Instance Settings page. The next backup uses the new value, with no deploy and no worker restart.

A stored timeout can only be raised above the configured value up to the env-only `runtime_settings.max_process_timeout`. A deployer raises that ceiling; by default it equals the configured value. A stored retention can only keep more than a configured rule. With no configured rule, a stored rule is ignored unless the env-only `runtime_settings.allow_store_retention` is true (audits ZFL and ZFL-v).

**Independent Test**: `tests/Unit/Settings/ConfigProvidersTest`, `tests/Integration/Kernel/RuntimeSettingsKernelTest`.

1. **Given** `runtime_settings.source: instance_settings` and `site_backup.process_timeout` stored at or below the ceiling, **When** a subprocess runs, **Then** it uses the stored value. When the field is cleared, the configured value applies again.
2. **Given** the store cannot be read (no database yet, a restore replacing it), **Then** the configured values apply, and a warning is logged with the exception class only.

### User Story 2: A host serves the settings itself (Priority: P1)

1. **Given** a host service aliased to `SiteBackupConfigProviderInterface`, **Then** every subprocess runner, the manager (retention, table statistics default), the statistics collector and the time-limit subscriber read it on every use. A change is seen by the same service instances across worker requests.

### User Story 3: Nothing changes for current hosts (Priority: P1)

1. **Given** no new configuration, **Then** the values are those of 1.39.1. One thing is fixed: an `%env(int:…)%` value is now resolved at runtime instead of being cast to 0 at compile time.

### User Story 4: A database value can never weaken the bundle (Priority: P1)

1. **Given** values stored under env-only keys (connection URLs, password hash, signing key, setup token, security switches), **Then** they are never read.
2. **Given** an invalid retention value, **Then** nothing is deleted, and the warning names the key, not the value.
3. **Given** an out-of-range timeout, **Then** it is clamped.

## Requirements

- **FR-001** (rule 1): one port, `Settings\SiteBackupConfigProviderInterface::current(): Settings\SiteBackupConfig`, with no framework types.
- **FR-002** (rule 2): the default is `ConfiguredSiteBackupConfigProvider`, which reads the raw configuration. `runtime_settings.source: instance_settings` selects `InstanceSettingsSiteBackupConfigProvider` plus the `site_backup` section. That source fails at compile time without NowoInstanceSettingsBundle, and the bundle declares `conflict: <1.25`.
- **FR-003** (rule 3): the port is read on every use, and no provider memoizes across requests. Values derived from `process_timeout` (the lock TTL and the stale-restore window) use runtime factories when the value is an env placeholder.
- **FR-004** (rule 4): the port is a public alias, and a host alias wins.
- **FR-005** (rule 5): `SiteBackupSettings::SETTINGS` and the CONFIGURATION.md table list the same keys, types, secret flags, env-only flags and configuration paths. The defaults equal those of `Configuration`. Tests check both.
- **FR-006** (rule 6): these settings are env-only:
  - DSNs and credentials, the signing key, the password hash and the setup token, because the panel and the wizard must work without a database;
  - security switches;
  - compile-time wiring;
  - setup-phase TTLs;
  - `restore.stale_after_seconds`, which the loading page reads during a restore.
- **FR-007** (rule 7): no secret is served from a database. `SiteBackupConfig` holds no secret. Store errors are logged by exception class only.
- **FR-008** (rule 8): no outbound endpoint comes from a database. The MySQL URLs and the remote target are env-only. The configured URLs stay trusted.
- **FR-009** (rule 9): `SiteBackupConfig` validates and clamps every value. An invalid retention fails closed and deletes nothing.
- **FR-010** (Info items):
  - ZFF-v-I1: loopback spellings (`0.0.0.0`, IPv6 forms).
  - ZFF-v-I2: `describe()` refuses a malformed URL.
  - ZFF-v-I3: an UPGRADING sentence.
  - ZFF-v-I4: a statistics lock timeout keeps the dump, with a warning.
  - ZFJ-I1: a one-time info line when there is no dedicated restore / binlog URL.
  - ZFJ-I2: three binlog-check labels.
  - ZFJ-I3: the fallback notice goes to the `site_backup` channel.

- **FR-011** (pre-tag audit ZFL):
  - M1: the operation and setup lock TTL and a derived stale-restore window are computed at runtime from the timeout in use. A stored `process_timeout` is capped at the env-only `runtime_settings.max_process_timeout`, which defaults to the configured value.
  - L1: a stored retention keeps at least the configured rule, and at least 1.
  - L2: a stored statistics lock wait is capped at the configured value.
  - I1: `describe()` refuses an `@` in the query or fragment.
  - I2: inet_aton loopback shorthands count as loopback.

- **FR-012** (re-verification ZFL-v):
  - L1: with no configured retention rule, a stored rule is ignored unless the env-only `runtime_settings.allow_store_retention` is set.
  - L2: the stale window is computed from the configuration only. The restore gate never reads the port.
  - I3: `BoundedSiteBackupConfigProvider` caps every provider at the ceiling.
  - I4: the 11-digit octal loopback form is treated as loopback.

## Success Criteria

- Coverage at or above the 99 % gate, and every changed line covered.
- PHPStan, Rector, PHP-CS-Fixer and Igor clean.
- The tests use fixture values only, and no real database.
