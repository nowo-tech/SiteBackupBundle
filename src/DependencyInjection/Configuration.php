<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\DependencyInjection;

use DateTimeImmutable;
use InvalidArgumentException;
use Nowo\SiteBackupBundle\Drill\Remote\RemoteRestoreDrill;
use Nowo\SiteBackupBundle\Drill\RestoreDrill;
use Nowo\SiteBackupBundle\View\SetupTokenGate;
use Nowo\SiteBackupBundle\View\SiteBackupView;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Throwable;

use function array_diff;
use function array_key_exists;
use function array_keys;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function preg_match;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function str_starts_with;

/**
 * Bundle configuration tree under alias `nowo_site_backup`.
 */
final class Configuration implements ConfigurationInterface
{
    public const ALIAS = 'nowo_site_backup';

    /** @var list<string> */
    public const CSS_FRAMEWORKS = ['bootstrap', 'bootstrap4', 'bootstrap5', 'tailwind', 'foundation', 'custom', 'tabler', 'none'];

    /** @var list<string> */
    public const ROW_ACTIONS_DISPLAYS = ['text', 'icon', 'icon_text', 'kit'];

    private const DEPRECATION_PACKAGE = 'nowo-tech/site-backup-bundle';

    private const DEPRECATION_VERSION = '1.21';

    /**
     * Deprecated 1.x templates.* key => web_ui.templates page id (REQ-UI-003).
     *
     * @var array<string, string>
     */
    public const LEGACY_TEMPLATE_PAGES = [
        'restore_page'  => 'restore_page',
        'panel_index'   => 'index',
        'panel_login'   => 'login',
        'panel_history' => 'history',
        'setup_wizard'  => 'setup_wizard',
        'setup_done'    => 'setup_done',
        'setup_token'   => 'setup_token',
    ];

    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder(self::ALIAS);
        /** @var ArrayNodeDefinition $rootNode */
        $rootNode = $treeBuilder->getRootNode();

        $rootNode
            ->info('Nowo Site Backup Bundle configuration.')
            ->beforeNormalization()
                ->always(static fn (mixed $v): mixed => is_array($v) ? self::mapLegacyKeys($v) : $v)
            ->end()
            ->validate()
                ->always(static function (array $v): array {
                    // Internal readers keep using panel.enabled / panel.path_prefix (synced from the canonical keys).
                    $v['panel']['enabled']     = $v['web_ui']['enabled'];
                    $v['panel']['path_prefix'] = $v['web_ui']['path_prefix'];

                    return $v;
                })
            ->end();
        $this->addEnabledToBumpTimeLimitSecondsSections($rootNode);
        $this->addSecurityGuardSection($rootNode);
        $this->addCssFrameworkAndFollowingSections($rootNode);
        $this->addBackupSection($rootNode);
        $this->addRestoreToExclusionsSections($rootNode);
        $this->addSecurityToStorageSections($rootNode);
        $this->addTemplatesSection($rootNode);
        $this->addSetupSection($rootNode);

        return $treeBuilder;
    }

    /**
     * Adds the `enabled` to `bump_time_limit_seconds` settings.
     */
    private function addEnabledToBumpTimeLimitSecondsSections(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->booleanNode('enabled')
                    ->info('Master switch: when false the restore loading page is never shown.')
                    ->defaultTrue()
                ->end()
                ->scalarNode('default_message')
                    ->info('Translation id (domain NowoSiteBackupBundle) or literal for the public restore loading page, rendered as its lead text above the current step (v1.19+). Default: restore.page.message.')
                    ->defaultValue('restore.page.message')
                ->end()
                ->integerNode('status_code')
                    ->info('HTTP status code while restore mode is active.')
                    ->defaultValue(503)
                    ->min(400)
                    ->max(599)
                ->end()
                ->integerNode('subscriber_priority')
                    ->info('kernel.request listener priority (default 31: after router).')
                    ->defaultValue(31)
                ->end()
                ->integerNode('process_timeout')
                    ->info('Timeout in seconds for tar / dump subprocesses (REQ-RUNTIME-001).')
                    ->defaultValue(600)
                    ->min(30)
                ->end()
                ->arrayNode('runtime_settings')
                    ->info('1.40 (REQ-RUNTIME-004): where the runtime settings (process_timeout, backup.retention.keep_last / max_age_days, backup.drill.record_table_stats / stats_lock_wait_timeout) come from. Env-only: compile-time wiring. Connection URLs, keys, the password hash, the setup token and security switches are always env-only.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->enumNode('source')
                            ->info('config = bundle configuration and env, the 1.39 behaviour; instance_settings = the "site_backup" section of nowo-tech/instance-settings-bundle over the bundle configuration. A host can also alias Nowo\\SiteBackupBundle\\Settings\\SiteBackupConfigProviderInterface to its own provider.')
                            ->values(['config', 'instance_settings'])
                            ->defaultValue('config')
                        ->end()
                        ->integerNode('max_process_timeout')
                            ->info('1.40 (audit ZFL-M1), env-only: the highest process_timeout a store (instance_settings) may set. null = process_timeout (a store can only lower it). The operation / setup lock TTL and the stale-restore window cover this ceiling.')
                            ->defaultNull()
                            ->min(30)
                            ->max(604800)
                        ->end()
                        ->booleanNode('allow_store_retention')
                            ->info('1.40 (audit ZFL-v-L1), env-only: with no backup.retention rule configured (nothing is deleted), may a store (instance_settings) enable a local retention? false = a stored retention is ignored. With a configured rule a store can only keep more, whatever this flag.')
                            ->defaultFalse()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('conflict_response')
                    ->info('1.37+ (REQ-RUNTIME-003): answer of the bundle\'s own routes (panel, setup wizard) when another backup / restore / setup run holds the lock. Nothing was done: Retry-After and X-Conflict-Code: CONFLICT_001 are always sent. See docs/CONCURRENCY.md.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->enumNode('status')
                            ->info('409 Conflict (default) or 503 Service Unavailable for hosts that keep the pre-1.37 retry handling on 503.')
                            ->values([409, 503])
                            ->defaultValue(409)
                        ->end()
                    ->end()
                ->end()
                ->booleanNode('bump_time_limit')
                    ->info('When true (v1.16+), main requests under the setup path (incl. /{locale} variants) and the backup panel path call set_time_limit(bump_time_limit_seconds ?? process_timeout) so FrankenPHP workers / short prod max_execution_time do not kill dump, restore, migrate subprocesses mid-pipe. Default false (BC).')
                    ->defaultFalse()
                ->end()
                ->integerNode('bump_time_limit_seconds')
                    ->info('Seconds passed to set_time_limit() when bump_time_limit is true. null = process_timeout; 0 = unlimited.')
                    ->defaultNull()
                    ->min(0)
                ->end()
            ->end();
    }

    /**
     * Adds a part of the tree.
     */
    private function addSecurityGuardPart(ArrayNodeDefinition $securityGuard): void
    {
        $securityGuard
            ->children()
                ->booleanNode('enabled')->defaultFalse()->end()
                ->arrayNode('local_environments')
                    ->info('kernel.environment values where the guard is skipped.')
                    ->scalarPrototype()->end()
                    ->defaultValue(['dev', 'test'])
                ->end()
                ->booleanNode('require_setup_token')
                    ->info('Require a non-empty setup.setup_token when the setup wizard is enabled.')
                    ->defaultTrue()
                ->end()
                ->arrayNode('forbidden_setup_tokens')
                    ->info('Documented / local setup tokens that must never reach production (e.g. the value in your .env.dist).')
                    ->scalarPrototype()->end()
                    ->defaultValue([])
                ->end()
                ->booleanNode('require_panel_password')
                    ->info('Require a non-empty security.password_hash when the panel and password_protection are enabled (ignored with a custom access_gate).')
                    ->defaultTrue()
                ->end()
                ->arrayNode('forbidden_password_hashes')
                    ->info('Documented / local panel password hashes that must never reach production.')
                    ->scalarPrototype()->end()
                    ->defaultValue([])
                ->end()
                ->booleanNode('check_app_secret')->defaultTrue()->end()
                ->scalarNode('app_secret')
                    ->info('Value checked as APP_SECRET. null = %env(default::APP_SECRET)%.')
                    ->defaultNull()
                ->end()
                ->arrayNode('forbidden_app_secrets')
                    ->info('Placeholder APP_SECRET values that must never reach production.')
                    ->scalarPrototype()->end()
                    ->defaultValue(['ThisTokenIsNotSoSecretChangeIt', 'ChangeMe', '!ChangeMe!', 'ChangeMePleaseUseARealSecret'])
                ->end()
                ->integerNode('app_secret_min_length')->defaultValue(16)->min(0)->end()
                ->arrayNode('skip_console_commands')
                    ->info('Console commands that skip the guard (image builds warm the cache without runtime secrets; hash-password generates the hash).')
                    ->scalarPrototype()->end()
                    ->defaultValue(['cache:clear', 'cache:warmup', 'assets:install', 'nowo:site-backup:hash-password'])
                ->end()
                ->booleanNode('check_password_hash_shape')
                    ->info('v1.20+: refuse a panel password_hash that password_get_info() does not recognise (e.g. a bcrypt hash cut by Docker Compose "$" interpolation).')
                    ->defaultTrue()
                ->end()
                ->arrayNode('extra_secrets')
                    ->info('v1.20+: more app secrets checked outside local environments (empty = skipped unless required).')
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('label')->isRequired()->cannotBeEmpty()->end()
                            ->scalarNode('value')->info('Usually an env placeholder, e.g. %env(default::MERCURE_JWT_SECRET)%.')->defaultNull()->end()
                            ->integerNode('min_length')->defaultValue(0)->min(0)->end()
                            ->arrayNode('forbidden')->scalarPrototype()->end()->defaultValue([])->end()
                            ->booleanNode('required')->defaultFalse()->end()
                        ->end()
                    ->end()
                    ->defaultValue([])
                ->end()
            ->end();
    }

    /**
     * Adds the `dsn_credentials` section.
     */
    private function addSecurityGuardDsnCredentialsSection(ArrayNodeDefinition $securityGuard): void
    {
        $securityGuard
            ->children()
                ->arrayNode('dsn_credentials')
                    ->info('v1.20+: DSNs (Redis, AMQP, …) that must carry a password and no documented default credentials outside local environments; other schemes are skipped.')
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('label')->isRequired()->cannotBeEmpty()->end()
                            ->scalarNode('value')->info('Usually an env placeholder, e.g. %env(default::MESSENGER_TRANSPORT_DSN)%.')->defaultNull()->end()
                            ->arrayNode('schemes')->scalarPrototype()->end()->defaultValue(['redis', 'rediss', 'amqp', 'amqps'])->end()
                            ->arrayNode('forbidden_credentials')->info('"user:password" pairs, e.g. guest:guest.')->scalarPrototype()->end()->defaultValue(['guest:guest'])->end()
                            ->scalarNode('password_fallback')->info('A non-empty value here also satisfies the password check (e.g. %env(default::REDIS_PASSWORD)% when REDIS_URL is built without it).')->defaultNull()->end()
                        ->end()
                    ->end()
                    ->defaultValue([])
                ->end()
            ->end();
    }

    /**
     * Adds the `security_guard` section; its large children have their own methods.
     */
    private function addSecurityGuardSection(ArrayNodeDefinition $rootNode): void
    {
        $securityGuard = $rootNode->children()->arrayNode('security_guard');
        $securityGuard
            ->info('Opt-in production safety guard (v1.16+): outside local_environments, refuse to serve HTTP / run console commands while the setup token, panel password hash or APP_SECRET are empty or documented placeholders.')
            ->addDefaultsIfNotSet();
        $this->addSecurityGuardPart($securityGuard);
        $this->addSecurityGuardDsnCredentialsSection($securityGuard);
    }

    /**
     * Adds the `css_framework` to `node` settings.
     */
    private function addCssFrameworkAndFollowingSections(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->enumNode('css_framework')
                    ->info('Deprecated since 1.21: set nowo_ui_kit.css_framework. When set here (and not on UiKit) it is still seeded into nowo_ui_kit.css_framework / icon_set. null = UiKit decides.')
                    ->values([...self::CSS_FRAMEWORKS, null])
                    ->defaultNull()
                    ->setDeprecated(self::DEPRECATION_PACKAGE, self::DEPRECATION_VERSION, 'The "%path%.%node%" option is deprecated, set "nowo_ui_kit.css_framework" instead.')
                ->end()
                ->append($this->webUiNode())
            ->end();
    }

    /**
     * Adds the `include_paths` to `lock` settings.
     */
    private function addBackupIncludePathsToLockSections(ArrayNodeDefinition $backup): void
    {
        $backup
            ->children()
                ->arrayNode('include_paths')
                    ->info('Paths relative to kernel.project_dir to include. Empty list or "." = entire project (minus exclude_patterns). Omitting the key keeps the selective defaults below.')
                    ->scalarPrototype()->end()
                    ->defaultValue(['config', 'public', 'templates', 'translations', 'src', 'migrations', 'composer.json', 'composer.lock'])
                    ->validate()
                        ->ifTrue(static fn (mixed $paths): bool => is_array($paths) && array_filter($paths, static fn (mixed $p): bool => !is_string($p) || str_starts_with($p, '/') || in_array('..', explode('/', str_replace('\\', '/', $p)), true)) !== [])
                        ->thenInvalid('backup.include_paths entries must be project-relative paths without "..".')
                    ->end()
                ->end()
                ->arrayNode('exclude_patterns')
                    ->info('Finder notPath / fnmatch patterns to skip inside includes.')
                    ->scalarPrototype()->end()
                    ->defaultValue(['var/cache/*', 'var/log/*', 'var/site-backup/*', 'vendor/*', 'node_modules/*', '.git/*'])
                ->end()
                ->scalarNode('storage_dir')
                    ->info('Directory where .tar.gz + .meta.json artifacts are stored.')
                    ->defaultValue('%kernel.project_dir%/var/site-backup/archives')
                ->end()
                ->scalarNode('database_dump_command')
                    ->info('Shell command that writes SQL to stdout (e.g. mysqldump …, or the built-in "php bin/console nowo:site-backup:db-dump"). Empty = no DB dump. Used when database.dumper is "command".')
                    ->defaultNull()
                ->end()
                ->arrayNode('forbidden_paths')
                    ->info('1.28+: more project-relative fnmatch patterns that never enter an archive nor are written by a restore. Added to the fixed secrets floor (.env*, config/secrets/**, var/secrets/**, config/jwt/**, *.key, *.pem, …), which cannot be removed.')
                    ->scalarPrototype()->end()
                    ->defaultValue([])
                ->end()
                ->scalarNode('work_dir')
                    ->info('1.28+: root of the owner-only (0700) staging directories (plaintext dump, file copies, the archive being built). Each run removes its own directory in a finally; leftovers of killed runs are removed by the next backup. Avoid a tmpfs: a large dump would sit in RAM.')
                    ->defaultValue('%kernel.project_dir%/var/site-backup/work')
                    ->cannotBeEmpty()
                ->end()
                ->enumNode('default_format')
                    ->info('1.28+: format of backups created without explicit options (panel, CLI without --format).')
                    ->values(['tar.gz', 'zip', 'sql.gz'])
                    ->defaultValue('tar.gz')
                ->end()
                ->integerNode('compression_level')
                    ->info('1.28+: default compression level (1-9; 0 = store for tar.gz / zip).')
                    ->defaultValue(6)
                    ->min(0)
                    ->max(9)
                ->end()
                ->arrayNode('extract_limits')
                    ->info('1.28+: limits applied before extracting an archive (verify, restore, import): total size, entry count and compression ratio (checked above 64 MiB).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('max_bytes')->defaultValue(107_374_182_400)->min(1)->end()
                        ->integerNode('max_entries')->defaultValue(200_000)->min(1)->end()
                        ->integerNode('max_ratio')->defaultValue(200)->min(1)->end()
                    ->end()
                ->end()
                ->booleanNode('preflight_disk_check')
                    ->info('1.28+: refuse to start when work_dir or storage_dir has less than about 3x the size of the last archive free.')
                    ->defaultTrue()
                ->end()
                ->arrayNode('retention')
                    ->info('1.28+: local retention of storage_dir, applied after each successful backup. Empty = keep everything (1.27 behaviour).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('keep_last')->info('Keep the newest N backups (0 = only the one just created).')->defaultNull()->min(0)->end()
                        ->integerNode('max_age_days')->info('Also keep backups younger than N days.')->defaultNull()->min(0)->end()
                    ->end()
                ->end()
                ->arrayNode('lock')
                    ->info('1.28+: one backup / delete / restore at a time. Uses the lock.factory service when available (use a shared store with several app containers), else an flock() in storage_dir.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('key')->defaultValue('nowo_site_backup.operation')->cannotBeEmpty()->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Adds the `encryption` to `remote` settings.
     */
    private function addBackupEncryptionToRemoteSections(ArrayNodeDefinition $backup): void
    {
        $backup
            ->children()
                ->arrayNode('encryption')
                    ->info('1.29+: archive passwords. zip uses AES-256 in ext-zip; tar.gz / sql.gz use the age binary (>= 1.3 with age-plugin-batchpass) on PATH.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->arrayNode('age')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->scalarNode('binary')->info('age binary: an absolute path is recommended (a bare name is resolved once on PATH when the service is built). age-plugin-batchpass must sit next to it.')->defaultValue('age')->cannotBeEmpty()->end()
                                ->integerNode('work_factor')->info('scrypt log2(N) when encrypting (10-22).')->defaultValue(18)->min(10)->max(22)->end()
                                ->integerNode('max_work_factor')->info('Highest scrypt log2(N) accepted when decrypting (protects against hostile files): 20 = 1 GiB of scrypt memory at most.')->defaultValue(20)->min(10)->max(22)->end()
                                ->scalarNode('plugin')->info('Absolute path of age-plugin-batchpass; it must sit next to the age binary (null = <dir of binary>/age-plugin-batchpass).')->defaultNull()->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('signing')
                    ->info('1.29+: optional Ed25519 signature of each backup (off by default). The secret key comes from the environment, never from the project.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('secret_key')->info('base64 32-byte seed or 64-byte secret key, e.g. %env(default::SITE_BACKUP_SIGNING_KEY)% (nowo:site-backup:signing-keygen). null = no signing.')->defaultNull()->end()
                        ->scalarNode('key_id')->defaultValue('default')->cannotBeEmpty()->end()
                        ->booleanNode('required')->info('Refuse unsigned / wrongly signed sidecars in verify, import and prune. null = true whenever a verification key (secret or public) is configured.')->defaultNull()->end()
                        ->arrayNode('public_keys')
                            ->info('key id => base64 Ed25519 public key, used to verify signatures (the own key is added automatically).')
                            ->useAttributeAsKey('key_id')
                            ->scalarPrototype()->end()
                            ->defaultValue([])
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('drill')
                    ->info('1.29+: restore drill. database_url = an account granted only on the drill schemas, whose URL database already exists (else ERROR 1049). Required to drill imported archives; recommended always: a hostile dump then cannot touch the live database.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('database_url')->info('1.39+: resolved at runtime; an env var that is empty or unset (%env(default::BACKUP_DRILL_DATABASE_URL)%) means "not set": the drill uses the live account.')->defaultNull()->end()
                        ->booleanNode('record_table_stats')->info('1.39+: record table statistics (COUNT(*) + CHECKSUM TABLE per table, a full read of every table before and after the dump, 1.42+, and the rows counted in the dump file) on the backups built from the defaults: nowo:site-backup:create (--no-record-table-stats opts out) and the panel. Needed by nowo:site-backup:drill.')->defaultFalse()->end()
                        ->arrayNode('tolerate_tables')
                            ->info('1.42+: table patterns (fnmatch: *, ?, [...]) whose drill differences are warnings, not failures (e.g. hot telemetry tables of archives made before 1.42, whose statistics were read outside the dump snapshot). Env-only. nowo:site-backup:drill --tolerate-table adds more.')
                            ->scalarPrototype()
                                ->validate()
                                    ->ifTrue(static fn (mixed $v): bool => !is_string($v) || preg_match(RestoreDrill::TOLERATE_PATTERN, $v) !== 1 || preg_match('/^[*?]+$/', $v) === 1)
                                    ->thenInvalid('backup.drill.tolerate_tables entries are table names with fnmatch() wildcards: [A-Za-z0-9_$*?[]!-]{1,128}, not wildcards only.')
                                ->end()
                            ->end()
                            ->defaultValue([])
                        ->end()
                        ->booleanNode('skip_binlog')->info('1.43: keep restore drills of your own archives out of the binary log / GTID stream (binlog incrementals, replicas): every drill session (create, import, drop of the drill schema) starts with SET SESSION sql_log_bin = 0. The drill account needs SESSION_VARIABLES_ADMIN, which widens what a dump can do (see docs/SECURITY.md); refused on MariaDB servers and for imported archives. It does not replace log_bin_trust_function_creators for triggers and stored functions. Env-only.')->defaultFalse()->end()
                        ->integerNode('stats_lock_wait_timeout')->info('1.39+ (ZFF-L3): seconds each table statistics query waits for a table lock (SET SESSION lock_wait_timeout). CHECKSUM TABLE blocks writes to the table it reads; a table held by a long transaction or a DDL makes the statistics fail after this wait instead of queueing writes behind it.')->defaultValue(5)->min(1)->max(31536000)->end()
                        ->arrayNode('remote')
                            ->info('1.41+: remote restore drill (nowo:site-backup:drill --remote|--run, RemoteRestoreDrillInterface). Env-only security limits.')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->scalarNode('prefix')
                                    ->info('Where the built-in resolver looks for a backup id on the remote target: \'\' or a prefix ending with "/". Hosts that drill plan runs alias RemoteDrillSourceResolverInterface instead.')
                                    ->defaultValue('')
                                    ->validate()
                                        ->ifTrue(static fn (mixed $v): bool => !is_string($v) || ($v !== '' && !str_ends_with($v, '/')) || str_starts_with($v, '/') || str_contains('/' . $v, '/../'))
                                        ->thenInvalid('backup.drill.remote.prefix must be empty or a relative prefix ending with "/" (no "..").')
                                    ->end()
                                ->end()
                                ->integerNode('max_archive_bytes')->info('Largest remote archive the drill downloads (default 50 GiB). The work directory needs 2 × the archive size free before the download, and the decompressed size before extraction.')->defaultValue(RemoteRestoreDrill::DEFAULT_MAX_ARCHIVE_BYTES)->min(1)->end()
                                ->integerNode('download_timeout')->info('Seconds the whole download may take (also the stream read timeout).')->defaultValue(RemoteRestoreDrill::DEFAULT_DOWNLOAD_TIMEOUT)->min(1)->max(86400)->end()
                                ->integerNode('approval_max_ttl')->info('Longest lifetime (expires_at - issued_at) of a drill approval the bundle accepts before it reads the escrowed archive password.')->defaultValue(RemoteRestoreDrill::DEFAULT_APPROVAL_MAX_TTL)->min(30)->max(3600)->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('remote')
                    ->info('1.29+: optional built-in remote target.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('flysystem_storage')->info('Service id of a League\\Flysystem\\FilesystemOperator: registers FlysystemRemoteTarget (needs league/flysystem).')->defaultNull()->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Adds the `database` section.
     */
    private function addBackupDatabaseSection(ArrayNodeDefinition $backup): void
    {
        $backup
            ->children()
                ->arrayNode('database')
                    ->info('1.28+: database dump settings.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->enumNode('dumper')
                            ->info('"command" (1.27): backup.database_dump_command. "builtin": mysqldump runs directly into the staging file (no shell, no buffered copy); needed for table rules.')
                            ->values(['command', 'builtin'])
                            ->defaultValue('command')
                        ->end()
                        ->scalarNode('url')
                            ->info('Database URL for the builtin dumper, the schema inspection and the mysql client importer.')
                            ->defaultValue('%env(default::DATABASE_URL)%')
                        ->end()
                        ->scalarNode('binary')->info('mysqldump / mariadb-dump binary.')->defaultValue('mysqldump')->cannotBeEmpty()->end()
                        ->scalarNode('client_binary')->info('mysql / mariadb client binary (schema inspection, sql_file importer: client, nowo:site-backup:db-import).')->defaultValue('mysql')->cannotBeEmpty()->end()
                        ->scalarNode('mysqlbinlog_binary')->info('1.36+: Oracle mysqlbinlog 8.0.26+ (binary log incrementals: capture and point-in-time replay). Only used by chain backups.')->defaultValue('mysqlbinlog')->cannotBeEmpty()->end()
                        ->scalarNode('binlog_url')->info('1.36+: a dedicated account for binlog coordinates and captures (RELOAD, REPLICATION CLIENT, REPLICATION SLAVE on *.*; SELECT, SHOW VIEW, TRIGGER, LOCK TABLES on the schema). Null or \'\' = backup.database.url. 1.39.1+: an env placeholder that resolves empty, blank or unset (or a blank literal) refuses captures unless binlog_fallback_to_database_url is true. Same server and database.')->defaultNull()->end()
                        ->booleanNode('binlog_fallback_to_database_url')->info('1.39.1+: when binlog_url is an env placeholder that resolves empty, blank or unset, use backup.database.url (a notice is logged once per process) instead of refusing. Decided at runtime; %env(bool:...)% allowed.')->defaultFalse()->end()
                        ->scalarNode('restore_url')->info('1.36+: a dedicated account for chain restores (ALL on the schema, REPLICATION_APPLIER, SESSION_VARIABLES_ADMIN). Null or \'\' = backup.database.url. 1.39.1+: an env placeholder that resolves empty, blank or unset (or a blank literal) refuses chain restores unless restore_fallback_to_database_url is true. Same database.')->defaultNull()->end()
                        ->booleanNode('restore_fallback_to_database_url')->info('1.39.1+: when restore_url is an env placeholder that resolves empty, blank or unset, use backup.database.url (a notice is logged once per process) instead of refusing. Decided at runtime; %env(bool:...)% allowed.')->defaultFalse()->end()
                        ->enumNode('binlog_capture')->info('1.36+: "filtered" (default) archives only the schema\'s events (decoded, attributed event by event, fail closed); "raw" archives the binary log files of the whole server (dedicated servers only: they hold every schema and account statement).')->values(['filtered', 'raw'])->defaultValue('filtered')->end()
                        ->integerNode('binlog_min_expiry_seconds')->info('1.36+: nowo:site-backup:binlog-check warns when binlog_expire_logs_seconds is below this (default 7 days).')->defaultValue(604800)->min(3600)->end()
                        ->booleanNode('skip_ssl_verify_server_cert')->info('MariaDB client only: keep TLS but skip server certificate verification.')->defaultFalse()->end()
                        ->arrayNode('extra_options')
                            ->info('Extra mysqldump long options (e.g. --column-statistics=0). Options that write elsewhere or read credentials are refused.')
                            ->scalarPrototype()->end()
                            ->defaultValue([])
                        ->end()
                        ->arrayNode('required_tables')
                            ->info('Tables a table rule may never skip nor dump without rows (the migrations table is always required).')
                            ->scalarPrototype()->end()
                            ->defaultValue([])
                        ->end()
                        ->scalarNode('migrations_table')->defaultValue('doctrine_migration_versions')->cannotBeEmpty()->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Adds the `backup` section; its large children have their own methods.
     */
    private function addBackupSection(ArrayNodeDefinition $rootNode): void
    {
        $backup = $rootNode->children()->arrayNode('backup');
        $backup
            ->info('What is included in an integral backup.')
            ->addDefaultsIfNotSet();
        $this->addBackupIncludePathsToLockSections($backup);
        $this->addBackupEncryptionToRemoteSections($backup);
        $this->addBackupDatabaseSection($backup);
    }

    /**
     * Adds the `restore` to `exclusions` settings.
     */
    private function addRestoreToExclusionsSections(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('restore')
                    ->info('Safe restore options.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('progress_file')
                            ->info('JSON progress file used by the loading UI (keep outside overwritten paths if possible).')
                            ->defaultValue('%kernel.project_dir%/var/site-backup/restore-progress.json')
                        ->end()
                        ->arrayNode('protected_paths')
                            ->info('Relative paths never overwritten during apply (in addition to var/site-backup/).')
                            ->scalarPrototype()->end()
                            ->defaultValue(['.env.local', 'var/site-backup'])
                        ->end()
                        ->integerNode('stale_after_seconds')
                            ->info('v1.19+: an active restore whose progress was not updated for this many seconds is treated as abandoned (dead worker / killed process): the loading page stops being served and a new restore may start. null = 2 × process_timeout; 0 = never (pre-1.19 behaviour).')
                            ->defaultNull()
                            ->min(0)
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('panel')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')
                            ->info('Deprecated alias of web_ui.enabled.')
                            ->setDeprecated(self::DEPRECATION_PACKAGE, self::DEPRECATION_VERSION, 'The "%path%.%node%" option is deprecated, use "nowo_site_backup.web_ui.enabled" instead.')
                        ->end()
                        ->scalarNode('path_prefix')
                            ->info('Deprecated alias of web_ui.path_prefix.')
                            ->setDeprecated(self::DEPRECATION_PACKAGE, self::DEPRECATION_VERSION, 'The "%path%.%node%" option is deprecated, use "nowo_site_backup.web_ui.path_prefix" instead.')
                        ->end()
                        ->scalarNode('layout_template')
                            ->info('Deprecated alias of web_ui.layout_template.')
                            ->setDeprecated(self::DEPRECATION_PACKAGE, self::DEPRECATION_VERSION, 'The "%path%.%node%" option is deprecated, use "nowo_site_backup.web_ui.layout_template" (null = nowo_ui_kit.layouts.admin) instead.')
                        ->end()
                        ->enumNode('row_actions_display')
                            ->info('Deprecated since 1.21: archive row actions follow nowo_ui_kit.row_actions_display. text | icon | icon_text still force a display on the Verify / Restore / Delete actions; kit / null = UiKit.')
                            ->values([...self::ROW_ACTIONS_DISPLAYS, null])
                            ->defaultNull()
                            ->setDeprecated(self::DEPRECATION_PACKAGE, self::DEPRECATION_VERSION, 'The "%path%.%node%" option is deprecated, set "nowo_ui_kit.row_actions_display" instead.')
                        ->end()
                        ->arrayNode('extra_classes')
                            ->info('Deprecated since 1.21: bridged into nowo_ui_kit.theme.bundles.NowoSiteBackupBundle.classes (card → card, table → table, input → input, button → btn_primary, btn_secondary and action).')
                            ->setDeprecated(self::DEPRECATION_PACKAGE, self::DEPRECATION_VERSION, 'The "%path%.%node%" option is deprecated, use "nowo_ui_kit.theme.bundles.NowoSiteBackupBundle.classes" (UiKit theme slots) instead.')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->scalarNode('card')->defaultValue('')->end()
                                ->scalarNode('table')->defaultValue('')->end()
                                ->scalarNode('button')->defaultValue('')->end()
                                ->scalarNode('input')->defaultValue('')->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('exclusions')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->arrayNode('paths')->scalarPrototype()->end()->defaultValue([])->end()
                        ->arrayNode('path_prefixes')->scalarPrototype()->end()->defaultValue([])->end()
                        ->arrayNode('routes')->scalarPrototype()->end()->defaultValue([])->end()
                        ->arrayNode('patterns')->scalarPrototype()->end()->defaultValue([])->end()
                        ->arrayNode('ips')->scalarPrototype()->end()->defaultValue([])->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Adds the `security` to `storage` settings.
     */
    private function addSecurityToStorageSections(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('security')
                    ->info('REQ-UI-002 roles + optional ops password gate. Password gate is additional to access_roles.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->arrayNode('access_roles')
                            ->info('Symfony roles granted access to the panel (at least one). Empty list is fail-closed (deny via access checker). Use allow_unauthenticated for demos only.')
                            ->scalarPrototype()->end()
                            ->defaultValue(['ROLE_ADMIN'])
                        ->end()
                        ->scalarNode('access_checker')
                            ->info('Optional service id implementing SiteBackupAccessCheckerInterface. null = role-based default (or AllowAll when allow_unauthenticated).')
                            ->defaultNull()
                        ->end()
                        ->scalarNode('actor_resolver')
                            ->info('Service id implementing PanelActorResolverInterface (1.35+) or the deprecated ActorResolverInterface: the actor recorded for panel create / delete / restore (history, events, backup created-by). null = "panel"; Nowo\\SiteBackupBundle\\Security\\SecurityTokenActorResolver = the logged-in user identifier.')
                            ->defaultNull()
                        ->end()
                        ->booleanNode('allow_unauthenticated')
                            ->info('DEV/DEMO only: skip Symfony Security role check (password gate may still apply). Never true in production.')
                            ->defaultFalse()
                        ->end()
                        ->booleanNode('password_protection')->defaultTrue()->end()
                        ->scalarNode('password_hash')->defaultNull()->end()
                        ->scalarNode('access_gate')
                            ->info('Optional service id implementing PanelAccessGateInterface (1.35+) or the deprecated SiteBackupAccessGateInterface; always wrapped by the login throttle. null = the password gate.')
                            ->defaultNull()
                        ->end()
                        ->arrayNode('login_throttle')
                            ->info('v1.17+: per-client-IP rate limit of panel password attempts (HTTP 429 + Retry-After when exceeded; reset on success). Only applies while the gate reports isProtectionEnabled(). The session id is always rotated after a successful login.')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->booleanNode('enabled')->defaultTrue()->end()
                                ->integerNode('limit')
                                    ->info('Maximum failed + successful attempts per client IP within interval.')
                                    ->defaultValue(5)
                                    ->min(1)
                                ->end()
                                ->scalarNode('interval')
                                    ->info('Window length, any relative date format (e.g. "15 minutes", "1 hour").')
                                    ->defaultValue('15 minutes')
                                    ->cannotBeEmpty()
                                    ->validate()
                                        ->ifTrue(static fn (mixed $v): bool => !is_string($v) || !self::isValidInterval($v))
                                        ->thenInvalid('Invalid login_throttle.interval %s (use e.g. "15 minutes").')
                                    ->end()
                                ->end()
                                ->enumNode('policy')
                                    ->values(['fixed_window', 'sliding_window'])
                                    ->defaultValue('fixed_window')
                                ->end()
                                ->scalarNode('limiter')
                                    ->info('Optional host RateLimiterFactoryInterface service id (e.g. "limiter.site_backup_login"). When set, limit/interval/policy/cache_pool are ignored.')
                                    ->defaultNull()
                                ->end()
                                ->scalarNode('cache_pool')
                                    ->info('PSR-6 cache pool service id for the built-in limiter storage. null = "cache.rate_limiter", else "cache.app".')
                                    ->defaultNull()
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('storage')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('history_file')
                            ->defaultValue('%kernel.project_dir%/var/site-backup/history.jsonl')
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Adds the `templates` section.
     */
    private function addTemplatesSection(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('templates')
                    ->info('Deprecated since 1.21: per-page templates moved to web_ui.templates.<page>, layouts to web_ui.layout_template / guest_layout_template.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('restore_page')
                            ->defaultNull()
                            ->setDeprecated(self::DEPRECATION_PACKAGE, self::DEPRECATION_VERSION, 'The "%path%.%node%" option is deprecated, use "nowo_site_backup.web_ui.templates.restore_page" instead.')
                        ->end()
                        ->scalarNode('panel_layout')
                            ->defaultNull()
                            ->setDeprecated(self::DEPRECATION_PACKAGE, self::DEPRECATION_VERSION, 'The "%path%.%node%" option is deprecated, use "nowo_site_backup.web_ui.layout_template" instead.')
                        ->end()
                        ->scalarNode('panel_index')
                            ->defaultNull()
                            ->setDeprecated(self::DEPRECATION_PACKAGE, self::DEPRECATION_VERSION, 'The "%path%.%node%" option is deprecated, use "nowo_site_backup.web_ui.templates.index" instead.')
                        ->end()
                        ->scalarNode('panel_login')
                            ->defaultNull()
                            ->setDeprecated(self::DEPRECATION_PACKAGE, self::DEPRECATION_VERSION, 'The "%path%.%node%" option is deprecated, use "nowo_site_backup.web_ui.templates.login" instead.')
                        ->end()
                        ->scalarNode('panel_history')
                            ->defaultNull()
                            ->setDeprecated(self::DEPRECATION_PACKAGE, self::DEPRECATION_VERSION, 'The "%path%.%node%" option is deprecated, use "nowo_site_backup.web_ui.templates.history" instead.')
                        ->end()
                        ->scalarNode('setup_wizard')
                            ->defaultNull()
                            ->setDeprecated(self::DEPRECATION_PACKAGE, self::DEPRECATION_VERSION, 'The "%path%.%node%" option is deprecated, use "nowo_site_backup.web_ui.templates.setup_wizard" instead.')
                        ->end()
                        ->scalarNode('setup_layout')
                            ->defaultNull()
                            ->setDeprecated(self::DEPRECATION_PACKAGE, self::DEPRECATION_VERSION, 'The "%path%.%node%" option is deprecated, use "nowo_site_backup.web_ui.guest_layout_template" instead.')
                        ->end()
                        ->scalarNode('setup_admin')
                            ->defaultNull()
                            ->setDeprecated(self::DEPRECATION_PACKAGE, self::DEPRECATION_VERSION, 'The "%path%.%node%" option is deprecated, it has no effect (the setup steps render inside setup/wizard.html.twig).')
                        ->end()
                        ->scalarNode('setup_sample')
                            ->defaultNull()
                            ->setDeprecated(self::DEPRECATION_PACKAGE, self::DEPRECATION_VERSION, 'The "%path%.%node%" option is deprecated, it has no effect (the setup steps render inside setup/wizard.html.twig).')
                        ->end()
                        ->scalarNode('setup_database')
                            ->defaultNull()
                            ->setDeprecated(self::DEPRECATION_PACKAGE, self::DEPRECATION_VERSION, 'The "%path%.%node%" option is deprecated, it has no effect (the setup steps render inside setup/wizard.html.twig).')
                        ->end()
                        ->scalarNode('setup_done')
                            ->defaultNull()
                            ->setDeprecated(self::DEPRECATION_PACKAGE, self::DEPRECATION_VERSION, 'The "%path%.%node%" option is deprecated, use "nowo_site_backup.web_ui.templates.setup_done" instead.')
                        ->end()
                        ->scalarNode('setup_token')
                            ->defaultNull()
                            ->setDeprecated(self::DEPRECATION_PACKAGE, self::DEPRECATION_VERSION, 'The "%path%.%node%" option is deprecated, use "nowo_site_backup.web_ui.templates.setup_token" instead.')
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Adds a part of the tree.
     */
    private function addSetupPart(ArrayNodeDefinition $setup): void
    {
        $setup
            ->children()
                ->booleanNode('enabled')->defaultTrue()->end()
                ->enumNode('lock_fallback_local')
                    ->info('1.37+: when the shared lock store (lock.factory) fails, may the setup lock use its local lock file? cold_only (default): only before the first install completes (no setup.done, not re-opened, durable store not done); always: any time (one server only); never: answer 503. See docs/CONCURRENCY.md.')
                    ->values(['cold_only', 'always', 'never'])
                    ->defaultValue('cold_only')
                ->end()
                ->scalarNode('path_prefix')->defaultValue('/_setup')->cannotBeEmpty()->end()
                ->scalarNode('layout_template')
                    ->info('Deprecated alias of web_ui.guest_layout_template.')
                    ->setDeprecated(self::DEPRECATION_PACKAGE, self::DEPRECATION_VERSION, 'The "%path%.%node%" option is deprecated, use "nowo_site_backup.web_ui.guest_layout_template" (null = nowo_ui_kit.layouts.guest) instead.')
                ->end()
                ->booleanNode('require_done_marker')
                    ->info('When true, missing setup.done forces the wizard (fresh clones). Default false so adding the bundle does not lock existing apps.')
                    ->defaultFalse()
                ->end()
                ->booleanNode('short_circuit_when_done')
                    ->info('When true (default), SetupNeedEvaluator skips all detectors if setup.done exists or DurableSetupDoneStoreInterface::isDone() is true. Set false if a host detector must re-open the gate after done.')
                    ->defaultTrue()
                ->end()
                ->enumNode('gate')
                    ->info('Who the site gate sends to the wizard while setup is required (v1.31+): all (default, every visitor) or guests_and_admins (signed-in users without setup.gate_admin_role keep browsing; the gate then runs at kernel.request priority 7, after the firewall, and needs symfony/security-bundle — without it everyone counts as a guest).')
                    ->values(['all', 'guests_and_admins'])
                    ->defaultValue('all')
                ->end()
                ->scalarNode('gate_admin_role')
                    ->info('With gate: guests_and_admins, the role (or any is_granted() attribute) whose holders are still sent to the wizard (v1.31+).')
                    ->defaultValue('ROLE_ADMIN')
                    ->cannotBeEmpty()
                ->end()
                ->booleanNode('reopen_when_detector_requires')
                    ->info('When true (v1.15+), short_circuit_when_done no longer hides detectors: if setup.done / the durable store says complete but a tagged SetupNeedDetector still requires setup, setup.done and the durable store are cleared and progress is reset so the wizard can run again (SetupWizardReopener). Default false (BC). Costs one detector pass per request (the Doctrine detectors reuse a healthy answer for setup.worker_memo.schema_probe_ttl). Since 1.32 (IN-L2, fixed): same guards as reopen: true (only the site gate on a main GET/HEAD re-opens; a throwing detector counts as not required and is logged) and doctrine_connect / doctrine_schema_empty never re-open a done instance. Other detectors must never fail true; prefer reopen: true on the one detector that needs it (v1.31).')
                    ->defaultFalse()
                ->end()
                ->arrayNode('worker_memo')
                    ->info('Per-worker TTL memos (v1.16+) that survive kernel.reset in FrankenPHP worker mode, so schema probes and the progress-table DDL do not run on every request.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('schema_probe_ttl')
                            ->info('Seconds a positive answer (schema exists / DB reachable / tables present) from the cold-start checker and the doctrine_connect / doctrine_schema_empty detectors is reused. Negative answers are never cached. 0 = probe every time.')
                            ->defaultValue(60)
                            ->min(0)
                        ->end()
                        ->integerNode('progress_ddl_ttl')
                            ->info('Seconds the Doctrine progress / step-journal "CREATE TABLE IF NOT EXISTS" is remembered across requests (a dropped table is still re-created on the first failing query). 0 = once per request (pre-1.16 behaviour).')
                            ->defaultValue(3600)
                            ->min(0)
                        ->end()
                    ->end()
                ->end()
                ->scalarNode('brand_name')->defaultValue('Site Setup')->end()
                ->scalarNode('setup_token')
                    ->info('Shared secret for /_setup (?token= or X-Setup-Token). 1.27+: when null, the wizard only accepts a one-time token issued on the server by nowo:site-backup:setup-token (default-deny).')
                    ->defaultNull()
                ->end()
                ->booleanNode('allow_without_token')
                    ->info('DEV/DEMO only (1.27+): when true and no setup_token is set, the wizard page opens without a token (the JSON API still needs one). Literal boolean, refused unless kernel.debug is true. Never true in production.')
                    ->defaultFalse()
                ->end()
                ->scalarNode('access_token_file')
                    ->info('Where nowo:site-backup:setup-token stores the SHA-256 hash (0600) of the one-time setup token (1.27+).')
                    ->defaultValue('%kernel.project_dir%/var/site-backup/setup.token')
                    ->cannotBeEmpty()
                ->end()
            ->end();
    }

    /**
     * Adds the `token_gate` to `reopened_marker_file` settings.
     */
    private function addSetupTokenGateToReopenedMarkerFileSections(ArrayNodeDefinition $setup): void
    {
        $setup
            ->children()
                ->arrayNode('token_gate')
                    ->info('Setup-token gate page (v1.22+): optional illustration above the auth panel and the how-to steps of its <details> disclosure.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->arrayNode('illustration')
                            ->info('Asset path of the illustration (string shorthand = src), rendered as <picture>: WebP source + PNG/JPEG fallback <img> with width/height. Null = no illustration.')
                            ->beforeNormalization()
                                ->ifString()
                                ->then(static fn (string $v): array => ['src' => $v])
                            ->end()
                            ->beforeNormalization()
                                ->ifTrue(static fn (mixed $v): bool => $v === null || $v === false || $v === '')
                                ->thenUnset()
                            ->end()
                            ->canBeUnset()
                            ->children()
                                ->scalarNode('src')
                                    ->info('Fallback image asset path (PNG / JPEG), resolved with asset(), e.g. illustrations/error-403.png.')
                                    ->isRequired()
                                    ->cannotBeEmpty()
                                ->end()
                                ->scalarNode('webp')
                                    ->info('WebP <source>: an asset path, true = src with a .webp extension, null / false (default) = none (1.22.1: no longer derived by default).')
                                    ->defaultNull()
                                ->end()
                                ->integerNode('width')->info('Intrinsic width in pixels (reserves the layout box).')->defaultNull()->min(1)->end()
                                ->integerNode('height')->info('Intrinsic height in pixels (reserves the layout box).')->defaultNull()->min(1)->end()
                                ->scalarNode('alt')
                                    ->info('Alt text: translation key (or text) of token_gate.translation_domain.')
                                    ->defaultValue(SetupTokenGate::DEFAULT_ILLUSTRATION_ALT)
                                ->end()
                            ->end()
                        ->end()
                        ->arrayNode('howto_steps')
                            ->info('How-to steps (translation keys or translated texts of token_gate.translation_domain, %path% = <setup prefix>?token=…). Empty list = no how-to disclosure.')
                            ->scalarPrototype()->end()
                            ->defaultValue(SetupTokenGate::DEFAULT_HOWTO_STEPS)
                        ->end()
                        ->scalarNode('translation_domain')
                            ->info('Translation domain of the illustration alt text and the how-to steps.')
                            ->defaultValue(SiteBackupView::BUNDLE)
                            ->cannotBeEmpty()
                        ->end()
                    ->end()
                ->end()
                ->scalarNode('progress_file')
                    ->defaultValue('%kernel.project_dir%/var/site-backup/setup-progress.json')
                ->end()
                ->enumNode('progress_storage')
                    ->values(['filesystem', 'doctrine', 'chain', 'cache', 'cache_doctrine'])
                    ->info('filesystem = JSON in var/; doctrine = DBAL; chain = JSON+DB; cache = PSR-6 pool; cache_doctrine = cache+DB (prefer DB on load).')
                    ->defaultValue('filesystem')
                ->end()
                ->scalarNode('progress_table')
                    ->info('DBAL table name when progress_storage is doctrine, chain, or cache_doctrine.')
                    ->defaultValue('nowo_site_backup_setup_progress')
                ->end()
                ->booleanNode('progress_step_rows')
                    ->info('When true (default) and progress_storage uses Doctrine, upsert per-step rows (runtime DDL — not Symfony migrations; safe before host schema exists).')
                    ->defaultTrue()
                ->end()
                ->scalarNode('progress_steps_table')
                    ->info('DBAL table for per-step journal when progress_step_rows is true.')
                    ->defaultValue('nowo_site_backup_setup_step')
                ->end()
                ->scalarNode('progress_cache_pool')
                    ->info('PSR-6 cache pool service id when progress_storage is cache or cache_doctrine (default cache.app).')
                    ->defaultValue('cache.app')
                ->end()
                ->scalarNode('progress_cache_key')
                    ->defaultValue('nowo_site_backup.setup_progress')
                ->end()
                ->integerNode('progress_cache_ttl')
                    ->info('TTL seconds for cache / cache_doctrine progress (default 86400).')
                    ->defaultValue(86400)
                    ->min(60)
                ->end()
                ->scalarNode('required_marker_file')
                    ->defaultValue('%kernel.project_dir%/var/site-backup/setup.required')
                ->end()
                ->scalarNode('done_marker_file')
                    ->defaultValue('%kernel.project_dir%/var/site-backup/setup.done')
                ->end()
                ->scalarNode('reopened_marker_file')
                    ->info('1.32+ (IN-I1): written when SetupWizardReopener re-opens a done instance; while it exists the wizard leaves out admin creation, database_url and the SQL import. Removed on completion or by nowo:site-backup:setup-reset --initial. Default null: setup.reopened in the directory of done_marker_file (IR-L1). Keep it on the same shared / persistent storage as setup.done.')
                    ->defaultNull()
                ->end()
            ->end();
    }

    /**
     * Adds the `durable_done` to `advance_mode` settings.
     */
    private function addSetupDurableDoneToAdvanceModeSections(ArrayNodeDefinition $setup): void
    {
        $setup
            ->children()
                ->arrayNode('durable_done')
                    ->info('Close the wizard from a host durable store (survives var/ wipe).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->defaultFalse()->end()
                        ->scalarNode('redirect_target')
                            ->info('Target when durable done closes the wizard (default /).')
                            ->defaultValue('/')
                            ->cannotBeEmpty()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('cold_start')
                    ->info('Gate requests when the MySQL application schema is not reachable yet.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->defaultFalse()->end()
                        ->booleanNode('stop_propagation')->defaultTrue()->end()
                        ->booleanNode('require_application_tables')
                            ->info('When true (default), an empty MySQL schema (only nowo_site_backup_* tables) stays cold-start until migrations create app tables.')
                            ->defaultTrue()
                        ->end()
                        ->arrayNode('safe_path_prefixes')
                            ->info('Paths allowed through without redirect when schema is missing.')
                            ->scalarPrototype()->end()
                            ->defaultValue([
                                '/health/',
                                '/api/',
                                '/_wdt',
                                '/_profiler',
                                '/build/',
                                '/assets/',
                                '/_error',
                                '/favicon.ico',
                            ])
                        ->end()
                        ->scalarNode('mysql_host')->defaultNull()->end()
                        ->integerNode('mysql_port')->defaultValue(3306)->min(1)->max(65535)->end()
                        ->scalarNode('mysql_user')->defaultNull()->end()
                        ->scalarNode('mysql_password')->defaultNull()->end()
                        ->scalarNode('mysql_database')->defaultNull()->end()
                    ->end()
                ->end()
                ->scalarNode('php_binary')->defaultValue('php')->end()
                ->scalarNode('admin_provisioner')
                    ->info('Service id implementing AdminAccountProvisionerInterface (1.35+) or the deprecated AdminUserProvisionerInterface.')
                    ->defaultNull()
                ->end()
                ->scalarNode('dbal_connection')
                    ->info('DBAL connection service id for the setup progress storages, database detectors, sql_file import and cold-start gate (1.35+). Default: doctrine.dbal.default_connection (ignored without DoctrineBundle); another id must exist.')
                    ->defaultValue('doctrine.dbal.default_connection')
                    ->cannotBeEmpty()
                ->end()
                ->booleanNode('trigger_after_restore')->defaultTrue()->end()
                ->scalarNode('post_restore_profile')->defaultValue('post_restore')->end()
                ->arrayNode('detectors')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('marker')->defaultTrue()->end()
                        ->booleanNode('doctrine_connect')->defaultFalse()->end()
                        ->booleanNode('doctrine_schema_empty')->defaultFalse()->end()
                        ->booleanNode('incomplete_progress')
                            ->info('When true, unfinished setup progress (running/waiting/failed) forces the site gate to /_setup.')
                            ->defaultTrue()
                        ->end()
                    ->end()
                ->end()
                ->scalarNode('default_profile')
                    ->info('Profile used when none is requested, stored or marked (REQ-CFG-001). Must be a key of setup.profiles.')
                    ->defaultValue('fresh_install')
                ->end()
                ->enumNode('advance_mode')
                    ->values(['automatic', 'manual'])
                    ->info('automatic = chain auto tabs until interaction; manual = one auto tab per Continuar.')
                    ->defaultValue('automatic')
                ->end()
            ->end();
    }

    /**
     * Adds the `locale` to `node` settings.
     */
    private function addSetupLocaleAndFollowingSections(ArrayNodeDefinition $setup): void
    {
        $setup
            ->children()
                ->arrayNode('locale')
                    ->info('Locale-in-path for setup wizard routes (mirrors AuthKit locale config).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->enumNode('in_path')
                            ->values(['never', 'always', 'both'])
                            ->info('never = bare prefix only (BC); always = /{_locale}{prefix}; both = dual URLs.')
                            ->defaultValue('never')
                        ->end()
                        ->scalarNode('default')
                            ->info('Default locale for localized routes.')
                            ->defaultValue('en')
                            ->cannotBeEmpty()
                        ->end()
                        ->variableNode('enabled')
                            ->info('List of enabled locale codes, or a parameter / env var holding one: "%app.locales%", "%kernel.enabled_locales%", "%env(json:APP_LOCALES)%" (resolved at runtime).')
                            ->defaultValue(['en'])
                            ->validate()
                                ->ifTrue(static fn (mixed $v): bool => !is_string($v) && !self::isLocaleList($v))
                                ->thenInvalid('Invalid nowo_site_backup.setup.locale.enabled %s: use a list of locale codes or a parameter / env placeholder holding one.')
                            ->end()
                        ->end()
                        ->enumNode('unlocalized')
                            ->values(['serve', 'redirect'])
                            ->info('When in_path=both: serve renders with default locale; redirect bounces to /{locale}/….')
                            ->defaultValue('redirect')
                        ->end()
                    ->end()
                ->end()
                ->append($this->setupProfilesNode())
            ->end();
    }

    /**
     * Adds the `setup` section; its large children have their own methods.
     */
    private function addSetupSection(ArrayNodeDefinition $rootNode): void
    {
        $setup = $rootNode->children()->arrayNode('setup');
        $setup
            ->info('Cold-start / post-restore setup wizard.')
            ->addDefaultsIfNotSet();
        $this->addSetupPart($setup);
        $this->addSetupTokenGateToReopenedMarkerFileSections($setup);
        $this->addSetupDurableDoneToAdvanceModeSections($setup);
        $this->addSetupLocaleAndFollowingSections($setup);
        $setup
            // REQ-CFG-001 / REQ-CFG-002: the default profile must be a key of setup.profiles (else the wizard
            // would fail at runtime with "Unknown setup profile"). Skipped while the wizard is disabled.
            ->validate()
                ->ifTrue(static fn (array $v): bool => (bool) ($v['enabled'] ?? true) && !isset($v['profiles'][$v['default_profile'] ?? '']))
                ->then(static function (array $v): array {
                    throw new InvalidArgumentException(sprintf('Invalid nowo_site_backup.setup.default_profile "%s": it must be a key of nowo_site_backup.setup.profiles (defined: %s).', (string) ($v['default_profile'] ?? ''), $v['profiles'] === [] ? 'none' : implode(', ', array_keys($v['profiles']))));
                })
            ->end();
    }

    /**
     * REQ-UI-003 canonical Web UI keys of the panel and the guest pages (login, setup wizard).
     */
    private function webUiNode(): ArrayNodeDefinition
    {
        $node = new ArrayNodeDefinition('web_ui');
        $node
            ->info('REQ-UI-003 Web UI: the panel and setup pages extend the UiKit scaffolds; theme them once in nowo_ui_kit.theme.')
            ->addDefaultsIfNotSet()
            ->children()
                ->booleanNode('enabled')
                    ->info('Register the backup panel routes (/, /history, /create, /restore/{id}, /delete/{id}, /progress.json).')
                    ->defaultTrue()
                ->end()
                ->scalarNode('path_prefix')
                    ->info('URL prefix of the backup panel.')
                    ->defaultValue(SiteBackupView::DEFAULT_PATH_PREFIX)
                    ->cannotBeEmpty()
                ->end()
                ->scalarNode('layout_template')
                    ->info('Layout the panel scaffolds extend instead of nowo_ui_kit.layouts.admin (null = UiKit layout). It must render the UiKit canonical blocks; a 1.x layout without nowo_ui_content is bridged (deprecated).')
                    ->defaultNull()
                ->end()
                ->scalarNode('guest_layout_template')
                    ->info('Layout of the guest pages (panel login, setup wizard, setup token) instead of nowo_ui_kit.layouts.guest (null = UiKit layout). The setup wizard renders it before the app has a database: it must not need DB services. A 1.x layout without nowo_ui_content is bridged (deprecated).')
                    ->defaultNull()
                ->end()
                ->arrayNode('templates')
                    ->info('Per-page template override (page => template): ' . implode(', ', array_keys(SiteBackupView::TEMPLATES)) . '. Prefer a thin {% extends \'@!NowoSiteBackup/…\' %} that overrides a data block.')
                    ->normalizeKeys(false)
                    ->useAttributeAsKey('page')
                    ->scalarPrototype()->cannotBeEmpty()->end()
                    ->validate()
                        ->ifTrue(static fn (array $v): bool => array_diff(array_keys($v), array_keys(SiteBackupView::TEMPLATES)) !== [])
                        ->then(static function (array $v): array {
                            throw new InvalidArgumentException(sprintf('Unknown nowo_site_backup.web_ui.templates page(s): %s. Allowed: %s.', implode(', ', array_diff(array_keys($v), array_keys(SiteBackupView::TEMPLATES))), implode(', ', array_keys(SiteBackupView::TEMPLATES))));
                        })
                    ->end()
                ->end()
            ->end();

        return $node;
    }

    /**
     * Copies the deprecated 1.x keys into the canonical web_ui keys (the canonical key wins when both are set). The
     * old keys stay in place so their deprecation is reported.
     *
     * @param array<mixed> $v
     *
     * @return array<mixed>
     */
    private static function mapLegacyKeys(array $v): array
    {
        $panel     = is_array($v['panel'] ?? null) ? $v['panel'] : [];
        $setup     = is_array($v['setup'] ?? null) ? $v['setup'] : [];
        $templates = is_array($v['templates'] ?? null) ? $v['templates'] : [];
        $webUi     = is_array($v['web_ui'] ?? null) ? $v['web_ui'] : [];
        $pages     = is_array($webUi['templates'] ?? null) ? $webUi['templates'] : [];

        foreach (['enabled', 'path_prefix', 'layout_template'] as $key) {
            if (array_key_exists($key, $panel) && !array_key_exists($key, $webUi)) {
                $webUi[$key] = $panel[$key];
            }
        }
        if (!array_key_exists('layout_template', $webUi) && isset($templates['panel_layout'])) {
            $webUi['layout_template'] = $templates['panel_layout'];
        }
        if (!array_key_exists('guest_layout_template', $webUi)) {
            $guest = $setup['layout_template'] ?? $templates['setup_layout'] ?? null;
            if ($guest !== null) {
                $webUi['guest_layout_template'] = $guest;
            }
        }
        foreach (['layout_template', 'guest_layout_template'] as $key) {
            if (array_key_exists($key, $webUi)) {
                // The 1.x bundle layouts (standalone HTML pages) are gone: null = UiKit layout.
                $webUi[$key] = SiteBackupView::normalizeLayout($webUi[$key]);
            }
        }
        foreach (self::LEGACY_TEMPLATE_PAGES as $old => $page) {
            if (is_string($templates[$old] ?? null) && $templates[$old] !== '' && !array_key_exists($page, $pages)) {
                $pages[$page] = $templates[$old];
            }
        }
        if ($pages !== []) {
            $webUi['templates'] = $pages;
        }
        if ($webUi !== []) {
            $v['web_ui'] = $webUi;
        }

        return $v;
    }

    private function setupProfilesNode(): ArrayNodeDefinition
    {
        $node = new ArrayNodeDefinition('profiles');
        $node
            ->useAttributeAsKey('name')
            ->defaultValue($this->defaultSetupProfiles());

        $profile         = $node->arrayPrototype();
        $profileChildren = $profile->children();
        $profileChildren
            ->scalarNode('advance_mode')
                ->info('Override setup.advance_mode for this profile (automatic|manual).')
                ->defaultNull()
                ->validate()
                    ->ifTrue(static fn (mixed $v): bool => $v !== null && !in_array($v, ['automatic', 'manual'], true))
                    ->thenInvalid('advance_mode must be "automatic" or "manual".')
                ->end()
            ->end();

        $steps = $profileChildren->arrayNode('steps');
        $steps
            ->info('Legacy step list. Ignored when tabs is non-empty.')
            ->defaultValue([]);
        $this->addSetupStepKeys($steps->arrayPrototype()->ignoreExtraKeys(false)->children(), true);

        $tabs = $profileChildren->arrayNode('tabs');
        $tabs
            ->info('Ordered wizard tabs (preferred). Each may bind checker/template/runner.')
            ->defaultValue([]);
        $tabChildren = $tabs->arrayPrototype()->ignoreExtraKeys(false)->children();
        $this->addSetupStepKeys($tabChildren, true);
        $tabChildren
            ->scalarNode('checker')
                ->info('Service id / FQCN implementing SetupTabCheckerInterface.')
                ->defaultNull()
            ->end()
            ->scalarNode('template')
                ->info('Twig template for custom waiting_input UI.')
                ->defaultNull()
            ->end()
            ->scalarNode('label_domain')
                ->info('Translation domain for label/description (default NowoSiteBackupBundle).')
                ->defaultNull()
            ->end()
            ->scalarNode('description')
                ->info('Optional translation id for tab subtitle.')
                ->defaultNull()
            ->end();
        $runner = $tabChildren->arrayNode('runner');
        $runner
            ->info('Optional nested step config when type is custom (e.g. console / sql_file).')
            ->addDefaultsIfNotSet();
        $this->addSetupStepKeys($runner->children(), false);

        return $node;
    }

    private function addSetupStepKeys(NodeBuilder $children, bool $typeRequired): void
    {
        if ($typeRequired) {
            $children->scalarNode('type')->isRequired()->end();
        } else {
            $children->scalarNode('type')->defaultNull()->end();
        }

        $children
            ->scalarNode('id')->defaultNull()->end()
            ->scalarNode('label')->defaultNull()->end()
            ->variableNode('command')->defaultNull()->end()
            ->variableNode('commands')->defaultNull()->end()
            ->variableNode('paths')->defaultNull()->end()
            ->variableNode('roles')->defaultNull()->end()
            ->variableNode('extensions')->defaultNull()->end()
            ->variableNode('writable')->defaultNull()->end()
            ->booleanNode('optional')->defaultNull()->end()
            ->booleanNode('if_exists')->defaultNull()->end()
            ->enumNode('importer')
                ->info('sql_file only (1.28+): pdo (1.27, whole file through DBAL) or client (streamed through the mysql client; for large dumps, needs backup.database.url).')
                ->values([null, 'pdo', 'client'])
                ->defaultNull()
            ->end()
            ->booleanNode('require_tar')->defaultNull()->end()
            ->booleanNode('write_done')->defaultNull()->end()
            ->booleanNode('skip_if_admin_exists')->defaultNull()->end()
            ->scalarNode('when')->defaultNull()->end()
            ->variableNode('when_answer')
                ->info('Map of answer key => required value; step is skipped unless all match.')
                ->defaultNull()
            ->end();
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function defaultSetupProfiles(): array
    {
        return [
            'fresh_install' => [
                'steps' => [
                    ['type' => 'requirements'],
                    ['type' => 'bootstrap_mode'],
                    ['type' => 'database_url', 'optional' => true],
                    ['type' => 'database_create'],
                    ['type' => 'cache_clear'],
                    [
                        'type'  => 'sql_file',
                        'id'    => 'full_database_import',
                        'paths' => [
                            'var/site-backup/full-import.sql',
                            'var/site-backup/last-restore-dump.sql',
                        ],
                        'if_exists'   => false,
                        'when_answer' => ['bootstrap_mode' => 'full_database'],
                    ],
                    ['type' => 'migrations'],
                    ['type' => 'admin_user', 'roles' => ['ROLE_SUPER_ADMIN'], 'skip_if_admin_exists' => true],
                    ['type' => 'marker', 'write_done' => true],
                ],
            ],
            'post_restore' => [
                'steps' => [
                    ['type' => 'requirements'],
                    ['type' => 'database_create'],
                    ['type' => 'cache_clear'],
                    ['type' => 'sql_file', 'paths' => ['var/site-backup/last-restore-dump.sql'], 'if_exists' => true],
                    ['type' => 'migrations'],
                    ['type' => 'admin_user', 'skip_if_admin_exists' => true],
                    ['type' => 'marker', 'write_done' => true],
                ],
            ],
            'full_database' => [
                'steps' => [
                    ['type' => 'requirements'],
                    ['type' => 'database_url', 'optional' => true],
                    ['type' => 'database_create'],
                    ['type' => 'cache_clear'],
                    [
                        'type'  => 'sql_file',
                        'id'    => 'full_database_import',
                        'paths' => [
                            'var/site-backup/full-import.sql',
                            'var/site-backup/last-restore-dump.sql',
                        ],
                        'if_exists' => false,
                    ],
                    ['type' => 'migrations'],
                    ['type' => 'admin_user', 'skip_if_admin_exists' => true],
                    ['type' => 'marker', 'write_done' => true],
                ],
            ],
            'minimal' => [
                'steps' => [
                    ['type' => 'database_create'],
                    ['type' => 'migrations'],
                    ['type' => 'admin_user'],
                    ['type' => 'marker', 'write_done' => true],
                ],
            ],
        ];
    }

    /**
     * Same parsing as symfony/rate-limiter ("+<interval>" relative format); must move time forward.
     */
    private static function isValidInterval(string $interval): bool
    {
        $now = new DateTimeImmutable('@0');

        try {
            $then = @$now->modify('+' . $interval);
        } catch (Throwable) {
            return false;
        }

        // PHP >= 8.3 throws on a bad modifier; PHP 8.2 returns false, and false > $now is false.
        return $then > $now;
    }

    private static function isLocaleList(mixed $v): bool
    {
        if (!is_array($v)) {
            return false;
        }
        foreach ($v as $locale) {
            if (!is_string($locale)) {
                return false;
            }
        }

        return true;
    }
}
