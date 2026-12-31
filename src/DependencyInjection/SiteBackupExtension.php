<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\DependencyInjection;

use LogicException;
use Nowo\SiteBackupBundle\Backup\BackupArchiver;
use Nowo\SiteBackupBundle\Backup\SecretPathPolicy;
use Nowo\SiteBackupBundle\Command\BinlogCheckCommand;
use Nowo\SiteBackupBundle\Command\DatabaseDumpCommand;
use Nowo\SiteBackupBundle\Command\DatabaseImportCommand;
use Nowo\SiteBackupBundle\Command\SetupTokenCommand;
use Nowo\SiteBackupBundle\Contract\RetentionSuspensionInterface;
use Nowo\SiteBackupBundle\Controller\SetupUnlocalizedLocaleRedirectController;
use Nowo\SiteBackupBundle\Controller\SetupWizardController;
use Nowo\SiteBackupBundle\Controller\SiteBackupPanelController;
use Nowo\SiteBackupBundle\Crypto\AgeBinaryEncryptor;
use Nowo\SiteBackupBundle\Crypto\ArchiveEncryptorInterface;
use Nowo\SiteBackupBundle\Database\AccountFallback;
use Nowo\SiteBackupBundle\Database\BuiltinMysqlDumper;
use Nowo\SiteBackupBundle\Database\DedicatedAccountUrl;
use Nowo\SiteBackupBundle\Database\DumpImporter;
use Nowo\SiteBackupBundle\Database\MysqlClientSchemaInspector;
use Nowo\SiteBackupBundle\Database\SchemaInspectorInterface;
use Nowo\SiteBackupBundle\Database\TableStatsCollector;
use Nowo\SiteBackupBundle\DependencyInjection\Compiler\LoginThrottleStoragePass;
use Nowo\SiteBackupBundle\DependencyInjection\Compiler\RemoteDrillAccountPass;
use Nowo\SiteBackupBundle\Drill\DrillAccount;
use Nowo\SiteBackupBundle\Drill\Remote\ArchivePasswordEscrowInterface;
use Nowo\SiteBackupBundle\Drill\Remote\ConfiguredRemoteDrillSourceResolver;
use Nowo\SiteBackupBundle\Drill\Remote\DenyAllDrillApprovalGate;
use Nowo\SiteBackupBundle\Drill\Remote\DrillApprovalGateInterface;
use Nowo\SiteBackupBundle\Drill\Remote\NoArchivePasswordEscrow;
use Nowo\SiteBackupBundle\Drill\Remote\RemoteDrillSourceResolverInterface;
use Nowo\SiteBackupBundle\Drill\Remote\RemoteRestoreDrill;
use Nowo\SiteBackupBundle\Drill\Remote\RemoteRestoreDrillInterface;
use Nowo\SiteBackupBundle\Drill\RestoreDrill;
use Nowo\SiteBackupBundle\Enum\ArchiveFormat;
use Nowo\SiteBackupBundle\EventSubscriber\ColdStartSchemaGateSubscriber;
use Nowo\SiteBackupBundle\EventSubscriber\LongRequestTimeLimitSubscriber;
use Nowo\SiteBackupBundle\EventSubscriber\ProductionSecretsGuardSubscriber;
use Nowo\SiteBackupBundle\EventSubscriber\RestoreRequestSubscriber;
use Nowo\SiteBackupBundle\EventSubscriber\SetupDbDoneRedirectSubscriber;
use Nowo\SiteBackupBundle\EventSubscriber\SetupRequestSubscriber;
use Nowo\SiteBackupBundle\EventSubscriber\UnlocalizedDefaultLocaleSubscriber;
use Nowo\SiteBackupBundle\Exclusion\SiteBackupExclusionMatcher;
use Nowo\SiteBackupBundle\Form\AbstractSiteBackupFormType;
use Nowo\SiteBackupBundle\Incremental\BinlogCapture;
use Nowo\SiteBackupBundle\Incremental\BinlogCaptureInterface;
use Nowo\SiteBackupBundle\Incremental\BinlogPrerequisites;
use Nowo\SiteBackupBundle\Incremental\BinlogPrerequisitesInterface;
use Nowo\SiteBackupBundle\Incremental\BinlogReplayer;
use Nowo\SiteBackupBundle\Incremental\BinlogServerInterface;
use Nowo\SiteBackupBundle\Incremental\IncrementalBackupManagerInterface;
use Nowo\SiteBackupBundle\Incremental\MysqlBinlogTool;
use Nowo\SiteBackupBundle\Incremental\MysqlClientBinlogServer;
use Nowo\SiteBackupBundle\Incremental\RestoreMarker;
use Nowo\SiteBackupBundle\Lock\BackupOperationLock;
use Nowo\SiteBackupBundle\Remote\BackupRemoteTargetInterface;
use Nowo\SiteBackupBundle\Remote\FlysystemRemoteTarget;
use Nowo\SiteBackupBundle\Remote\RemoteBackupPublisher;
use Nowo\SiteBackupBundle\Restore\ChainRestorer;
use Nowo\SiteBackupBundle\Restore\RestoreOrchestrator;
use Nowo\SiteBackupBundle\Restore\RestorePathGuard;
use Nowo\SiteBackupBundle\Retention\NeverSuspendedRetention;
use Nowo\SiteBackupBundle\Retention\RetentionPolicy;
use Nowo\SiteBackupBundle\Routing\PanelRouteLoader;
use Nowo\SiteBackupBundle\Routing\SetupLocales;
use Nowo\SiteBackupBundle\Routing\SetupPathPrefixResolver;
use Nowo\SiteBackupBundle\Routing\SetupRouteLoader;
use Nowo\SiteBackupBundle\Security\ActorResolverInterface;
use Nowo\SiteBackupBundle\Security\AllowAllSiteBackupAccessChecker;
use Nowo\SiteBackupBundle\Security\ConfigurableSiteBackupAccessChecker;
use Nowo\SiteBackupBundle\Security\PanelAccessGateInterface;
use Nowo\SiteBackupBundle\Security\PanelActorResolverInterface;
use Nowo\SiteBackupBundle\Security\PasswordSiteBackupAccessGate;
use Nowo\SiteBackupBundle\Security\SiteBackupAccessCheckerInterface;
use Nowo\SiteBackupBundle\Security\SiteBackupAccessGateInterface;
use Nowo\SiteBackupBundle\Security\StaticActorResolver;
use Nowo\SiteBackupBundle\Security\ThrottledSiteBackupAccessGate;
use Nowo\SiteBackupBundle\Service\SiteBackupManager;
use Nowo\SiteBackupBundle\Service\SiteBackupManagerInterface;
use Nowo\SiteBackupBundle\Settings\BoundedSiteBackupConfigProvider;
use Nowo\SiteBackupBundle\Settings\ConfiguredSiteBackupConfigProvider;
use Nowo\SiteBackupBundle\Settings\InstanceSettingsSiteBackupConfigProvider;
use Nowo\SiteBackupBundle\Settings\SiteBackupConfig;
use Nowo\SiteBackupBundle\Settings\SiteBackupConfigProviderInterface;
use Nowo\SiteBackupBundle\Settings\SiteBackupSettingsSection;
use Nowo\SiteBackupBundle\Setup\AdminAccountProvisionerInterface;
use Nowo\SiteBackupBundle\Setup\AdminUserProvisionerInterface;
use Nowo\SiteBackupBundle\Setup\ColdStart\MemoizedSchemaExistenceChecker;
use Nowo\SiteBackupBundle\Setup\ColdStart\MysqlSchemaExistenceChecker;
use Nowo\SiteBackupBundle\Setup\ColdStart\SchemaExistenceCheckerInterface;
use Nowo\SiteBackupBundle\Setup\ConsoleProcessRunner;
use Nowo\SiteBackupBundle\Setup\Detector\DoctrineConnectDetector;
use Nowo\SiteBackupBundle\Setup\Detector\DoctrineSchemaEmptyDetector;
use Nowo\SiteBackupBundle\Setup\Detector\IncompleteSetupProgressDetector;
use Nowo\SiteBackupBundle\Setup\Detector\MarkerFileDetector;
use Nowo\SiteBackupBundle\Setup\Detector\SetupNeedEvaluator;
use Nowo\SiteBackupBundle\Setup\DurableSetupDoneStoreInterface;
use Nowo\SiteBackupBundle\Setup\Memo\WorkerTtlMemo;
use Nowo\SiteBackupBundle\Setup\NullAdminUserProvisioner;
use Nowo\SiteBackupBundle\Setup\NullDurableSetupDoneStore;
use Nowo\SiteBackupBundle\Setup\SetupAccessTokenStore;
use Nowo\SiteBackupBundle\Setup\SetupDbDoneGuard;
use Nowo\SiteBackupBundle\Setup\SetupLockFallbackPolicy;
use Nowo\SiteBackupBundle\Setup\SetupOrchestrator;
use Nowo\SiteBackupBundle\Setup\SetupStepFactory;
use Nowo\SiteBackupBundle\Setup\SetupTabCheckerLocator;
use Nowo\SiteBackupBundle\Setup\SetupWizardReopener;
use Nowo\SiteBackupBundle\Setup\Storage\CacheDoctrineSetupProgressStorage;
use Nowo\SiteBackupBundle\Setup\Storage\CacheSetupProgressStorage;
use Nowo\SiteBackupBundle\Setup\Storage\ChainSetupProgressStorage;
use Nowo\SiteBackupBundle\Setup\Storage\DoctrineDbalSetupProgressStorage;
use Nowo\SiteBackupBundle\Setup\Storage\DoctrineDbalSetupStepJournal;
use Nowo\SiteBackupBundle\Setup\Storage\FilesystemSetupProgressStorage;
use Nowo\SiteBackupBundle\Setup\Storage\SetupMarkerManager;
use Nowo\SiteBackupBundle\Setup\Storage\SetupProgressStorageInterface;
use Nowo\SiteBackupBundle\Signing\BackupSigner;
use Nowo\SiteBackupBundle\Storage\BackupHistoryStorageInterface;
use Nowo\SiteBackupBundle\Storage\FilesystemBackupHistoryStorage;
use Nowo\SiteBackupBundle\Storage\FilesystemRestoreProgressStorage;
use Nowo\SiteBackupBundle\Storage\RestoreProgressStorageInterface;
use Nowo\SiteBackupBundle\Twig\SiteBackupExtension as SiteBackupTwigExtension;
use Nowo\SiteBackupBundle\View\SetupTokenGate;
use Nowo\SiteBackupBundle\View\SiteBackupView;
use Nowo\SiteBackupBundle\Worker\WorkerRestartSignal;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\ServiceLocatorTagPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

use function array_key_exists;
use function array_values;
use function in_array;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use function rtrim;
use function sprintf;
use function trigger_deprecation;
use function trim;

final class SiteBackupExtension extends Extension implements PrependExtensionInterface
{
    public const DEFAULT_DBAL_CONNECTION = 'doctrine.dbal.default_connection';

    /** Service the SiteBackupAccessGateInterface alias points to (throttling + session rotation wrapper). */
    public const ACCESS_GATE_ID = 'nowo_site_backup.access_gate';

    /** Built-in panel login RateLimiterFactory (when login_throttle.limiter is null). */
    public const LOGIN_LIMITER_ID = 'nowo_site_backup.login_limiter';

    public const LOGIN_LIMITER_STORAGE_ID = 'nowo_site_backup.login_limiter.storage';

    /** 1.37+: the setup wizard lock (a {@see BackupOperationLock} on key {@see BackupOperationLock::SETUP_KEY}). */
    public const SETUP_LOCK_ID = 'nowo_site_backup.setup_lock';

    /** 1.40 (ZFJ-I3): the `site_backup` channel logger of the account fallback notices. */
    public const CHANNEL_LOGGER_ID = 'nowo_site_backup.channel_logger';

    /** kernel.request priority of the setup gate with setup.gate guests_and_admins: after the firewall (8), v1.31. */
    public const SETUP_GATE_AFTER_FIREWALL_PRIORITY = 7;

    public function prepend(ContainerBuilder $container): void
    {
        $this->prependUiKitDefaults($container);
        $this->prependFormKitDefaults($container);
    }

    /**
     * Registers the `site_backup` FormKit profile of the panel / setup forms (REQ-TWIG-005 rule 11) unless the host
     * defines `nowo_form_kit.profiles.site_backup` itself. The profile adds no classes and no convention label /
     * placeholder / help keys: the forms render exactly their explicit options until a host themes the profile.
     */
    private function prependFormKitDefaults(ContainerBuilder $container): void
    {
        if (!$container->hasExtension('nowo_form_kit')) {
            return;
        }

        $configs = $container->getExtensionConfig('nowo_form_kit');
        foreach ($configs as $cfg) {
            $profiles = $cfg['profiles'] ?? null;
            if (is_array($profiles) && array_key_exists(AbstractSiteBackupFormType::FORM_KIT_PROFILE, $profiles)) {
                return;
            }
        }

        $seed = ['profiles' => [AbstractSiteBackupFormType::FORM_KIT_PROFILE => self::formKitProfile()]];
        if ($configs === []) {
            // No FormKit config in the host: keep FormKit's implicit `default` profile as the default one (a config
            // that only lists this profile would otherwise make it the default of every host form).
            $seed['default_profile']     = 'default';
            $seed['profiles']['default'] = ['alias' => 'default'];
        }

        $container->prependExtensionConfig('nowo_form_kit', $seed);
    }

    /**
     * Default `nowo_form_kit.profiles.site_backup` (REQ-UI-003 "Form theme" row).
     *
     * @return array<string, mixed>
     */
    public static function formKitProfile(): array
    {
        return [
            'alias'              => AbstractSiteBackupFormType::FORM_KIT_PROFILE,
            'translation_domain' => 'NowoSiteBackupBundle',
            'auto_placeholder'   => false,
            'auto_help'          => false,
        ];
    }

    /**
     * 1.x panel.extra_classes key => UiKit theme slots of the NowoSiteBackupBundle exception (classes appended to the
     * framework defaults, as in 1.x).
     *
     * @var array<string, list<string>>
     */
    public const EXTRA_CLASS_SLOTS = [
        'card'   => ['card'],
        'table'  => ['table'],
        'input'  => ['input'],
        'button' => ['btn_primary', 'btn_secondary', 'action'],
    ];

    /**
     * When UiKit is installed: seed nowo_ui_kit.css_framework / icon_set from the deprecated root css_framework when
     * the host set it (and not the UiKit keys), and bridge the deprecated panel.extra_classes into
     * nowo_ui_kit.theme.bundles.NowoSiteBackupBundle.classes (REQ-UI-003). Prepended: the host's own UiKit config wins.
     */
    private function prependUiKitDefaults(ContainerBuilder $container): void
    {
        if (!$container->hasExtension('nowo_ui_kit')) {
            return;
        }

        $hostHasCssFramework = false;
        $hostHasIconSet      = false;
        foreach ($container->getExtensionConfig('nowo_ui_kit') as $cfg) {
            if (!is_array($cfg)) {
                continue;
            }
            if (array_key_exists('css_framework', $cfg)) {
                $hostHasCssFramework = true;
            }
            if (array_key_exists('icon_set', $cfg)) {
                $hostHasIconSet = true;
            }
        }

        // Only the keys read here are processed: prepend() sees the raw host config, where any other key may still be
        // a "%parameter%" / env placeholder (e.g. setup.locale.enabled: '%kernel.enabled_locales%', defined by
        // FrameworkExtension::load() after prepend).
        $subsets = [];
        foreach ($container->getExtensionConfig(Configuration::ALIAS) as $cfg) {
            $subset = [];
            if (array_key_exists('css_framework', $cfg)) {
                $subset['css_framework'] = $cfg['css_framework'];
            }
            if (is_array($cfg['panel']['extra_classes'] ?? null)) {
                $subset['panel'] = ['extra_classes' => $cfg['panel']['extra_classes']];
            }
            $subsets[] = $subset;
        }
        $config   = $this->processConfiguration(new Configuration(), $subsets);
        $defaults = [];

        $fw = $config['css_framework'] ?? null;
        if (is_string($fw)) {
            $fw = $fw === 'bootstrap' ? 'bootstrap5' : $fw;
            if (!$hostHasCssFramework) {
                $defaults['css_framework'] = $fw;
            }
            if (!$hostHasIconSet) {
                $defaults['icon_set'] = $fw === 'tabler' ? 'tabler-icons' : 'bootstrap-icons';
            }
        }

        $classes = self::themeBridge(is_array($config['panel']['extra_classes'] ?? null) ? $config['panel']['extra_classes'] : []);
        if ($classes !== []) {
            trigger_deprecation('nowo-tech/site-backup-bundle', '1.21', 'nowo_site_backup.panel.extra_classes is deprecated, use nowo_ui_kit.theme.bundles.NowoSiteBackupBundle.classes.');
            $defaults['theme'] = ['bundles' => [SiteBackupView::BUNDLE => ['classes' => $classes]]];
        }

        if ($defaults !== []) {
            $container->prependExtensionConfig('nowo_ui_kit', $defaults);
        }
    }

    /**
     * @param array<array-key, mixed> $extraClasses panel.extra_classes
     *
     * @return array<string, string> UiKit slot => classes
     */
    public static function themeBridge(array $extraClasses): array
    {
        $classes = [];
        foreach (self::EXTRA_CLASS_SLOTS as $key => $slots) {
            $value = $extraClasses[$key] ?? null;
            if (!is_string($value) || trim($value) === '') {
                continue;
            }
            foreach ($slots as $slot) {
                $classes[$slot] = trim(($classes[$slot] ?? '') . ' ' . trim($value));
            }
        }

        return $classes;
    }

    public function load(array $configs, ContainerBuilder $container): void
    {
        $configuration = new Configuration();
        $config        = $this->processConfiguration($configuration, $configs);

        self::assertLiterals($config);

        $loader = new YamlFileLoader($container, new FileLocator(__DIR__ . '/../Resources/config'));
        $loader->load('services.yaml');

        $container->setParameter('nowo.site_backup.enabled', $config['enabled']);
        $container->setParameter('nowo.site_backup.default_message', $config['default_message']);
        $container->setParameter('nowo.site_backup.process_timeout', $config['process_timeout']);
        $container->setParameter('nowo.site_backup.css_framework', $config['css_framework']);
        $container->setParameter('nowo.site_backup.backup', $config['backup']);
        $container->setParameter('nowo.site_backup.restore', $config['restore']);
        $container->setParameter('nowo.site_backup.panel.path_prefix', $config['panel']['path_prefix']);
        $container->setParameter('nowo.site_backup.setup.path_prefix', $config['setup']['path_prefix']);

        // setup.locale.enabled may be a parameter (%app.locales%, %kernel.enabled_locales%): the kernel resolves it
        // before load(), a direct load() caller may not. An env var (%env(json:APP_LOCALES)%) stays a placeholder until
        // runtime: the services get it through SetupLocales factories (see enabledLocalesArgument()).
        $enabledLocales = $container->getParameterBag()->resolveValue($config['setup']['locale']['enabled']);
        if (!$this->isRuntimeValue($container, $enabledLocales)) {
            $enabledLocales = SetupLocales::normalize($enabledLocales);
        }
        $config['setup']['locale']['enabled'] = $enabledLocales;

        $locale = $config['setup']['locale'];
        $container->setParameter('nowo.site_backup.setup.locale.in_path', $locale['in_path'] ?? 'never');
        $container->setParameter('nowo.site_backup.setup.locale.default', $locale['default'] ?? 'en');
        $container->setParameter('nowo.site_backup.setup.locale.enabled', $locale['enabled'] ?? ['en']);
        $container->setParameter('nowo.site_backup.setup.locale.unlocalized', $locale['unlocalized'] ?? 'redirect');

        // REQ-UI-003: resolved page templates (web_ui.templates over the defaults; 1.x templates.* mapped by Configuration).
        $config['templates'] = $config['web_ui']['templates'] + SiteBackupView::TEMPLATES;

        $container->setParameter('nowo.site_backup.templates', $config['templates']);
        $container->setParameter('nowo.site_backup.web_ui', $config['web_ui']);
        $container->setParameter('nowo.site_backup.setup', $config['setup']);
        $container->setParameter('nowo.site_backup.panel', $config['panel']);
        $container->setParameter('nowo.site_backup.security', $config['security']);
        $container->setParameter('nowo.site_backup.security.allow_unauthenticated', $config['security']['allow_unauthenticated']);

        if (
            $config['panel']['enabled']
            && $config['security']['allow_unauthenticated'] !== true
            && !$this->isSecurityBundleAvailable($container)
        ) {
            throw new LogicException('NowoSiteBackupBundle panel requires symfony/security-bundle when security.allow_unauthenticated is false.');
        }

        $this->registerConfigProvider($container, $config);
        // ZFJ-I3: the account fallback notices go to the site_backup channel (MonologBundle swaps the tagged `logger`).
        $container->register(self::CHANNEL_LOGGER_ID, LoggerInterface::class)
            ->setFactory([AccountFallback::class, 'channelLogger'])
            ->setArguments([new Reference('logger', ContainerBuilder::NULL_ON_INVALID_REFERENCE)])
            ->addTag('monolog.logger', ['channel' => 'site_backup']);
        $this->configureStorage($container, $config);
        $this->configureBackupEngine($container, $config);
        $this->configureArchiver($container, $config);
        $this->configureRestore($container, $config);
        $this->configureExclusions($container, $config);
        $this->configureAccessGate($container, $config['security']);
        $this->registerAccessChecker($container, $config['security']);
        $this->configureActorResolver($container, $config['security']);
        $this->configureManager($container, $config);
        $this->configureSubscriber($container, $config);
        $this->configureView($container, $config);
        $this->configureTwigGlobals($container, $config);
        $this->configurePanel($container, $config);
        $this->configureSetup($container, $config);
        $this->configureTimeLimit($container, $config);
        $this->configureSecurityGuard($container, $config);
        $this->configureDatabaseDump($container, $config);
    }

    /**
     * Refuses an environment variable in the options that the build itself reads (services, routes, listeners).
     *
     * @param array<string, mixed> $config processed configuration
     */
    private static function assertLiterals(array $config): void
    {
        $security = $config['security'];
        $setup    = $config['setup'];
        $guard    = $config['security_guard'];
        foreach ([
            'security.allow_unauthenticated'  => $security['allow_unauthenticated'],
            'security.password_protection'    => $security['password_protection'],
            'security.login_throttle.enabled' => $security['login_throttle']['enabled'],
            // web_ui.enabled, or the deprecated panel.enabled when the host sets that one.
            'web_ui.enabled'             => $config['panel']['enabled'],
            'setup.enabled'              => $setup['enabled'],
            'setup.durable_done.enabled' => $setup['durable_done']['enabled'],
            'setup.cold_start.enabled'   => $setup['cold_start']['enabled'],
            'bump_time_limit'            => $config['bump_time_limit'],
            // An empty variable or a typo would turn a check off, so the switches of the guard are literals. Its values are not.
            'security_guard.enabled'                   => $guard['enabled'],
            'security_guard.require_setup_token'       => $guard['require_setup_token'],
            'security_guard.require_panel_password'    => $guard['require_panel_password'],
            'security_guard.check_app_secret'          => $guard['check_app_secret'],
            'security_guard.check_password_hash_shape' => $guard['check_password_hash_shape'],
        ] as $path => $value) {
            if (!is_bool($value)) {
                throw self::literalOnly($path, 'literal true or false', 'bool');
            }
        }
        foreach ([
            'subscriber_priority'                  => $config['subscriber_priority'],
            'conflict_response.status'             => $config['conflict_response']['status'],
            'security_guard.app_secret_min_length' => $guard['app_secret_min_length'],
            'setup.worker_memo.schema_probe_ttl'   => $setup['worker_memo']['schema_probe_ttl'],
            'setup.worker_memo.progress_ddl_ttl'   => $setup['worker_memo']['progress_ddl_ttl'],
        ] as $path => $value) {
            if (!is_int($value)) {
                throw self::literalOnly($path, 'literal number', 'int');
            }
        }
    }

    /**
     * Options that decide what the container holds: an environment variable is a placeholder string here, so its value is
     * not known.
     */
    private static function literalOnly(string $path, string $expected, string $type): InvalidConfigurationException
    {
        return new InvalidConfigurationException(sprintf('"%s.%s" must be a %s (or a %%parameter%% that holds one): it is read while the container is built, so an environment variable such as "%%env(%s:NAME)%%" cannot change it. To set it per environment, use when@<env> or config/packages/<env>/.', Configuration::ALIAS, $path, $expected, $type));
    }

    /**
     * Separate memo instance per consumer (each one tracks its own table / probe).
     */
    private function workerMemo(int $ttlSeconds): Definition
    {
        return (new Definition(WorkerTtlMemo::class))->setArgument('$ttlSeconds', $ttlSeconds);
    }

    /**
     * 1.40 (REQ-RUNTIME-004): the runtime settings port. The default provider reads the bundle configuration (raw
     * values, env placeholders resolved at runtime); with `runtime_settings.source: instance_settings` the Instance
     * Settings provider and its `site_backup` section are registered on top of it. The alias is set here, so a host
     * alias in its own services wins (rule 4).
     *
     * @param array<string, mixed> $config
     *
     * @throws InvalidConfigurationException when instance_settings is selected without NowoInstanceSettingsBundle
     */
    private function registerConfigProvider(ContainerBuilder $container, array $config): void
    {
        $backup = $config['backup'];
        $container->setDefinition(ConfiguredSiteBackupConfigProvider::class, new Definition(ConfiguredSiteBackupConfigProvider::class, [
            '$processTimeout'       => $config['process_timeout'],
            '$retentionKeepLast'    => $backup['retention']['keep_last'],
            '$retentionMaxAgeDays'  => $backup['retention']['max_age_days'],
            '$recordTableStats'     => $backup['drill']['record_table_stats'],
            '$statsLockWaitTimeout' => $backup['drill']['stats_lock_wait_timeout'],
            '$maxProcessTimeout'    => $config['runtime_settings']['max_process_timeout'] ?? null,
            '$allowStoreRetention'  => $config['runtime_settings']['allow_store_retention'] ?? false,
        ]));

        $default = ConfiguredSiteBackupConfigProvider::class;
        if (($config['runtime_settings']['source'] ?? 'config') === 'instance_settings') {
            if (!$this->hasInstanceSettings($container)) {
                throw new InvalidConfigurationException('nowo_site_backup.runtime_settings.source is "instance_settings", but NowoInstanceSettingsBundle is not registered. Install nowo-tech/instance-settings-bundle and enable it, or use source "config".');
            }
            $container->setDefinition(InstanceSettingsSiteBackupConfigProvider::class, (new Definition(InstanceSettingsSiteBackupConfigProvider::class, [
                new Reference('Nowo\\InstanceSettingsBundle\\Settings\\InstanceSettingsInterface'),
                new Reference(ConfiguredSiteBackupConfigProvider::class),
                new Reference('logger', ContainerBuilder::NULL_ON_INVALID_REFERENCE),
            ]))->addTag('monolog.logger', ['channel' => 'site_backup']));
            $container->setDefinition(SiteBackupSettingsSection::class, (new Definition(SiteBackupSettingsSection::class))
                ->addTag('nowo_instance_settings.section'));
            $default = InstanceSettingsSiteBackupConfigProvider::class;
        }

        $container->setAlias(SiteBackupConfigProviderInterface::class, $default)->setPublic(true);
        // ZFL-v-I3 / L2: whatever serves the port (a host alias included) is capped at the env-only timeout ceiling.
        $container->register(BoundedSiteBackupConfigProvider::class, BoundedSiteBackupConfigProvider::class)
            ->setDecoratedService(SiteBackupConfigProviderInterface::class)
            ->setArguments([new Reference(BoundedSiteBackupConfigProvider::class . '.inner'), new Reference(ConfiguredSiteBackupConfigProvider::class)])
            ->setPublic(true);
    }

    /**
     * NowoInstanceSettingsBundle is registered (or its extension is loaded).
     */
    private function hasInstanceSettings(ContainerBuilder $container): bool
    {
        $bundles = $container->hasParameter('kernel.bundles') ? $container->getParameter('kernel.bundles') : [];

        return (is_array($bundles) && isset($bundles['NowoInstanceSettingsBundle'])) || $container->hasExtension('nowo_instance_settings');
    }

    private function settingsReference(): Reference
    {
        return new Reference(SiteBackupConfigProviderInterface::class);
    }

    /**
     * 1.41+: remote restore drill — the service API, its three host ports (fail-closed defaults; a host alias wins)
     * and the per-run lock.
     *
     * @param array<string, mixed> $config
     */
    private function configureRemoteDrill(ContainerBuilder $container, array $config): void
    {
        /** @var array{storage_dir: string, work_dir: string|null, lock: array{key: string}, drill: array{database_url: mixed, remote: array{prefix: string, max_archive_bytes: int, download_timeout: int, approval_max_ttl: int}}} $backup */
        $backup = $config['backup'];
        $remote = $backup['drill']['remote'];

        $container->register(ConfiguredRemoteDrillSourceResolver::class, ConfiguredRemoteDrillSourceResolver::class)
            ->setArgument('$target', new Reference(BackupRemoteTargetInterface::class, ContainerBuilder::IGNORE_ON_INVALID_REFERENCE))
            ->setArgument('$prefix', $remote['prefix']);
        $container->setAlias(RemoteDrillSourceResolverInterface::class, ConfiguredRemoteDrillSourceResolver::class)->setPublic(false);
        $container->register(DenyAllDrillApprovalGate::class, DenyAllDrillApprovalGate::class);
        $container->setAlias(DrillApprovalGateInterface::class, DenyAllDrillApprovalGate::class)->setPublic(false);
        $container->register(NoArchivePasswordEscrow::class, NoArchivePasswordEscrow::class);
        $container->setAlias(ArchivePasswordEscrowInterface::class, NoArchivePasswordEscrow::class)->setPublic(false);

        $container->register(RemoteRestoreDrill::class, RemoteRestoreDrill::class)
            ->setArgument('$drill', new Reference(RestoreDrill::class))
            ->setArgument('$archiver', new Reference(BackupArchiver::class))
            ->setArgument('$resolver', new Reference(RemoteDrillSourceResolverInterface::class))
            ->setArgument('$approvals', new Reference(DrillApprovalGateInterface::class))
            ->setArgument('$escrow', new Reference(ArchivePasswordEscrowInterface::class))
            ->setArgument('$lockDirectory', $backup['storage_dir'])
            ->setArgument('$lockFactory', new Reference('lock.factory', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE))
            ->setArgument('$lockKey', (string) $backup['lock']['key'])
            ->setArgument('$lockTtlSeconds', $this->lockTtl($container, $config['process_timeout'], $config['runtime_settings']['max_process_timeout'] ?? null))
            ->setArgument('$workDir', (string) $backup['work_dir'])
            ->setArgument('$maxArchiveBytes', $remote['max_archive_bytes'])
            ->setArgument('$downloadTimeoutSeconds', $remote['download_timeout'])
            ->setArgument('$approvalMaxTtlSeconds', $remote['approval_max_ttl'])
            ->setArgument('$eventDispatcher', new Reference('event_dispatcher', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE))
            ->setArgument('$clock', new Reference(ClockInterface::class, ContainerBuilder::IGNORE_ON_INVALID_REFERENCE));
        // Owner decision 2026-12-01: remote drills always use backup.drill.database_url (RemoteDrillAccountPass).
        $drillUrl = $backup['drill']['database_url'];
        $container->setParameter(RemoteDrillAccountPass::ACCOUNT_PARAMETER, is_string($drillUrl) && trim($drillUrl) !== '');
        $container->setParameter(RemoteDrillAccountPass::PREFIX_PARAMETER, $remote['prefix']);
        // Application API: public, so a host (or its tests) can fetch it; a host alias replaces it.
        $container->setAlias(RemoteRestoreDrillInterface::class, RemoteRestoreDrill::class)->setPublic(true);
    }

    /**
     * Operation / setup lock TTL: 4 × process_timeout + 300 s; an env placeholder is resolved at runtime (1.40).
     */
    private function lockTtl(ContainerBuilder $container, mixed $processTimeout, mixed $ceiling = null): Definition|float
    {
        if (!$this->isRuntimeValue($container, $processTimeout) && !$this->isRuntimeValue($container, $ceiling)) {
            return (float) (4 * max((int) $processTimeout, is_int($ceiling) ? $ceiling : 0) + 300);
        }

        return (new Definition('float'))
            ->setFactory([SiteBackupConfig::class, 'lockTtl'])
            ->setArguments([$processTimeout, $ceiling]);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function configureTimeLimit(ContainerBuilder $container, array $config): void
    {
        if (($config['bump_time_limit'] ?? false) !== true) {
            return;
        }

        $prefixes = [];
        if ($config['panel']['enabled']) {
            $prefixes[] = (string) $config['panel']['path_prefix'];
        }

        $setup = $config['setup'];
        if ($setup['enabled'] === true) {
            $setupPrefix = (string) $setup['path_prefix'];
            $prefixes[]  = $setupPrefix;
            $localeConf  = $setup['locale'] ?? [];
            if ((string) ($localeConf['in_path'] ?? 'never') !== 'never') {
                $prefixes = $this->localeDerived($container, 'localizedPrefixes', $prefixes, $localeConf['enabled'] ?? [], $setupPrefix);
            }
        }

        $seconds = $config['bump_time_limit_seconds'] ?? null;

        $definition = $container->register(LongRequestTimeLimitSubscriber::class, LongRequestTimeLimitSubscriber::class)
            ->setArgument('$pathPrefixes', $prefixes)
            ->setArgument('$seconds', $seconds ?? $config['process_timeout'])
            // REQ-SF-003: #[AsEventListener(kernel.request, priority 512)] on the class.
            ->setAutoconfigured(true);
        if ($seconds === null) {
            // 1.40: without bump_time_limit_seconds the limit follows the runtime process_timeout (REQ-RUNTIME-004).
            $definition->setArgument('$settings', $this->settingsReference());
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private function configureSecurityGuard(ContainerBuilder $container, array $config): void
    {
        $guard = $config['security_guard'] ?? [];
        if (($guard['enabled'] ?? false) !== true) {
            return;
        }

        $security      = $config['security'];
        $customGate    = is_string($security['access_gate'] ?? null) && $security['access_gate'] !== '';
        $hasPassword   = $config['panel']['enabled'] && ($security['password_protection'] ?? true) && !$customGate;
        $checkPassword = $hasPassword && $guard['require_panel_password'];
        $checkToken    = $config['setup']['enabled'] && $guard['require_setup_token'];
        $appSecret     = $guard['app_secret'] ?? null;

        $container->register(ProductionSecretsGuardSubscriber::class, ProductionSecretsGuardSubscriber::class)
            ->setArgument('$environment', '%kernel.environment%')
            ->setArgument('$localEnvironments', array_values($guard['local_environments']))
            ->setArgument('$checkSetupToken', $checkToken)
            ->setArgument('$setupToken', $config['setup']['setup_token'] ?? null)
            ->setArgument('$forbiddenSetupTokens', array_values($guard['forbidden_setup_tokens']))
            ->setArgument('$checkPanelPassword', $checkPassword)
            ->setArgument('$panelPasswordHash', $security['password_hash'] ?? null)
            ->setArgument('$forbiddenPasswordHashes', array_values($guard['forbidden_password_hashes']))
            ->setArgument('$checkAppSecret', $guard['check_app_secret'])
            ->setArgument('$appSecret', is_string($appSecret) && $appSecret !== '' ? $appSecret : '%env(default::APP_SECRET)%')
            ->setArgument('$forbiddenAppSecrets', array_values($guard['forbidden_app_secrets']))
            ->setArgument('$appSecretMinLength', $guard['app_secret_min_length'])
            ->setArgument('$skipConsoleCommands', array_values($guard['skip_console_commands']))
            ->setArgument('$checkPasswordHashShape', $guard['check_password_hash_shape'] ?? true)
            ->setArgument('$extraSecrets', array_values($guard['extra_secrets'] ?? []))
            ->setArgument('$dsnCredentials', array_values($guard['dsn_credentials'] ?? []))
            // REQ-SF-003: EventSubscriberInterface, tagged by autoconfigure.
            ->setAutoconfigured(true);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function configureDatabaseDump(ContainerBuilder $container, array $config): void
    {
        if (!$container->hasDefinition(DatabaseDumpCommand::class)) {
            return;
        }

        $database = $config['backup']['database'];
        $container->getDefinition(DatabaseDumpCommand::class)
            ->setArgument('$databaseUrl', '%env(default::DATABASE_URL)%')
            ->setArgument('$timeoutSeconds', $config['process_timeout'])
            ->setArgument('$settings', $this->settingsReference())
            ->setArgument('$requiredTables', array_values($database['required_tables']))
            ->setArgument('$migrationsTable', (string) $database['migrations_table'])
            ->setArgument('$clientBinary', (string) $database['client_binary']);

        if ($container->hasDefinition(DatabaseImportCommand::class)) {
            $container->getDefinition(DatabaseImportCommand::class)
                ->setArgument('$importer', new Reference(DumpImporter::class))
                // PP-D3-L1: an import writes the database (and its binary log): it closes the chains like a restore.
                ->setArgument('$restoreMarkerPath', rtrim((string) $config['backup']['storage_dir'], '/') . '/' . RestoreMarker::FILENAME)
                ->setArgument('$eventDispatcher', new Reference('event_dispatcher', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE))
                ->setArgument('$logger', new Reference('logger', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE))
                ->addTag('monolog.logger', ['channel' => 'site_backup']);
        }
    }

    /**
     * 1.28+: secrets floor, built-in dumper, schema inspector, client importer and the operation lock.
     *
     * @param array<string, mixed> $config
     */
    private function configureBackupEngine(ContainerBuilder $container, array $config): void
    {
        $backup   = $config['backup'];
        $database = $backup['database'];
        $timeout  = $config['process_timeout'];
        $skipSsl  = $database['skip_ssl_verify_server_cert'];
        $url      = (string) $database['url'];

        foreach ($backup['include_paths'] as $path) {
            if (is_string($path) && SecretPathPolicy::matchesFloor($path)) {
                trigger_deprecation(
                    'nowo-tech/site-backup-bundle',
                    '1.28',
                    'nowo_site_backup.backup.include_paths lists "%s", which matches the secrets floor: it is never archived. Remove it from the list.',
                    $path,
                );
            }
        }

        $container->register(SecretPathPolicy::class, SecretPathPolicy::class)
            ->setArgument('$forbiddenPaths', array_values($backup['forbidden_paths']));

        $container->register(MysqlClientSchemaInspector::class, MysqlClientSchemaInspector::class)
            ->setArgument('$databaseUrl', $url)
            ->setArgument('$clientBinary', (string) $database['client_binary'])
            ->setArgument('$skipSslVerifyServerCert', $skipSsl)
            ->setArgument('$timeoutSeconds', $timeout)
            ->setArgument('$settings', $this->settingsReference());
        if (!$container->hasAlias(SchemaInspectorInterface::class) && !$container->hasDefinition(SchemaInspectorInterface::class)) {
            $container->setAlias(SchemaInspectorInterface::class, MysqlClientSchemaInspector::class)->setPublic(false);
        }

        $container->register(DumpImporter::class, DumpImporter::class)
            ->setArgument('$databaseUrl', $url)
            ->setArgument('$clientBinary', (string) $database['client_binary'])
            ->setArgument('$skipSslVerifyServerCert', $skipSsl)
            ->setArgument('$timeoutSeconds', $timeout)
            ->setArgument('$operationLock', new Reference(BackupOperationLock::class))
            ->setArgument('$settings', $this->settingsReference())
            // 1.43: only the drill methods (drill schema create / import / drop) read it.
            ->setArgument('$drillSkipBinlog', $backup['drill']['skip_binlog']);

        if ($database['dumper'] === 'builtin') {
            BuiltinMysqlDumper::assertExtraOptions(array_values($database['extra_options']));
            $container->register(BuiltinMysqlDumper::class, BuiltinMysqlDumper::class)
                ->setArgument('$databaseUrl', $url)
                ->setArgument('$binary', (string) $database['binary'])
                ->setArgument('$skipSslVerifyServerCert', $skipSsl)
                ->setArgument('$extraOptions', array_values($database['extra_options']))
                ->setArgument('$timeoutSeconds', $timeout)
                ->setArgument('$schemaInspector', new Reference(SchemaInspectorInterface::class))
                ->setArgument('$requiredTables', array_values($database['required_tables']))
                ->setArgument('$migrationsTable', (string) $database['migrations_table'])
                ->setArgument('$binlogDatabaseUrl', $this->accountUrl($container, $database, AccountFallback::BINLOG))
                ->setArgument('$settings', $this->settingsReference());
        }

        $age = $backup['encryption']['age'];
        $container->register(AgeBinaryEncryptor::class, AgeBinaryEncryptor::class)
            ->setArgument('$binary', (string) $age['binary'])
            ->setArgument('$workFactor', $age['work_factor'])
            ->setArgument('$maxWorkFactor', $age['max_work_factor'])
            ->setArgument('$plugin', $age['plugin'])
            ->setArgument('$timeoutSeconds', $timeout)
            ->setArgument('$logger', new Reference('logger', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE))
            ->setArgument('$settings', $this->settingsReference())
            ->addTag('monolog.logger', ['channel' => 'site_backup']);
        $container->setAlias(ArchiveEncryptorInterface::class, AgeBinaryEncryptor::class)->setPublic(false);

        $signing = $backup['signing'];
        $container->register(BackupSigner::class, BackupSigner::class)
            ->setArgument('$secretKey', $signing['secret_key'])
            ->setArgument('$keyId', (string) $signing['key_id'])
            ->setArgument('$publicKeys', $signing['public_keys'])
            ->setArgument('$required', OnUnlessFalseEnvVarProcessor::protect($container, $signing['required']));

        $statsLockWait = $backup['drill']['stats_lock_wait_timeout'];
        $container->register(TableStatsCollector::class, TableStatsCollector::class)
            ->setArgument('$databaseUrl', $url)
            ->setArgument('$clientBinary', (string) $database['client_binary'])
            ->setArgument('$skipSslVerifyServerCert', $skipSsl)
            ->setArgument('$timeoutSeconds', $timeout)
            ->setArgument('$lockWaitTimeoutSeconds', $statsLockWait)
            ->setArgument('$settings', $this->settingsReference());

        // 1.39+: backup.drill.database_url is resolved at runtime (an env placeholder is non-empty at compile time):
        // empty or unset = the live clients and no restricted account, as without the setting.
        $drillUrl = $backup['drill']['database_url'];
        $container->register('nowo_site_backup.drill.importer', DumpImporter::class)
            ->setFactory([DrillAccount::class, 'importer'])
            ->setArguments([$drillUrl, $url, new Reference(DumpImporter::class), (string) $database['client_binary'], $skipSsl, $timeout, $this->settingsReference(), $backup['drill']['skip_binlog']]);
        $container->register('nowo_site_backup.drill.stats', TableStatsCollector::class)
            ->setFactory([DrillAccount::class, 'collector'])
            ->setArguments([$drillUrl, $url, new Reference(TableStatsCollector::class), (string) $database['client_binary'], $skipSsl, $timeout, $statsLockWait, $this->settingsReference()]);

        $container->register(RestoreDrill::class, RestoreDrill::class)
            ->setArgument('$archiver', new Reference(BackupArchiver::class))
            ->setArgument('$importer', new Reference('nowo_site_backup.drill.importer'))
            ->setArgument('$collector', new Reference('nowo_site_backup.drill.stats'))
            ->setArgument('$workDir', (string) $backup['work_dir'])
            ->setArgument('$liveImporter', new Reference(DumpImporter::class))
            ->setArgument('$tolerateTables', array_values($backup['drill']['tolerate_tables']))
            ->setArgument('$restrictedAccount', (new Definition('bool'))
                ->setFactory([DrillAccount::class, 'isRestricted'])
                ->setArguments([$drillUrl, $url]));

        $this->configureRemoteDrill($container, $config);

        $storage = $backup['remote']['flysystem_storage'];
        if (is_string($storage) && $storage !== '') {
            $container->register(FlysystemRemoteTarget::class, FlysystemRemoteTarget::class)
                ->setArgument('$filesystem', new Reference($storage));
            $container->setAlias(BackupRemoteTargetInterface::class, FlysystemRemoteTarget::class)->setPublic(false);
        }

        $container->register(RemoteBackupPublisher::class, RemoteBackupPublisher::class)
            ->setArgument('$eventDispatcher', new Reference('event_dispatcher', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE))
            ->setArgument('$signer', new Reference(BackupSigner::class))
            ->setArgument('$logger', new Reference('logger', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE))
            ->setArgument('$retentionSuspension', new Reference(RetentionSuspensionInterface::class))
            ->addTag('monolog.logger', ['channel' => 'site_backup']);
        // 1.44+ (LH-PURGE-HOOKS): never suspended by default; the host aliases the interface to its own service.
        $container->register(NeverSuspendedRetention::class, NeverSuspendedRetention::class);
        $container->setAlias(RetentionSuspensionInterface::class, NeverSuspendedRetention::class)->setPublic(false);

        $this->configureIncremental($container, $config);

        $container->register(BackupOperationLock::class, BackupOperationLock::class)
            ->setArgument('$lockDirectory', $backup['storage_dir'])
            ->setArgument('$lockFactory', new Reference('lock.factory', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE))
            ->setArgument('$key', (string) $backup['lock']['key'])
            ->setArgument('$ttlSeconds', $this->lockTtl($container, $config['process_timeout'], $config['runtime_settings']['max_process_timeout'] ?? null))
            // 1.40 (ZFL-M1): the TTL also covers the runtime process_timeout of the settings port.
            ->setArgument('$settings', $this->settingsReference())
            ->setArgument('$logger', new Reference('logger', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE))
            ->addTag('monolog.logger', ['channel' => 'site_backup']);

        // 1.37+ (REQ-RUNTIME-003): one setup wizard run at a time (page, JSON API and console share it).
        $container->register(self::SETUP_LOCK_ID, BackupOperationLock::class)
            ->setArgument('$lockDirectory', $backup['storage_dir'])
            ->setArgument('$lockFactory', new Reference('lock.factory', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE))
            ->setArgument('$key', $backup['lock']['key'] . '.setup')
            ->setArgument('$ttlSeconds', $this->lockTtl($container, $config['process_timeout'], $config['runtime_settings']['max_process_timeout'] ?? null))
            // 1.40 (ZFL-M1): the TTL also covers the runtime process_timeout of the settings port.
            ->setArgument('$settings', $this->settingsReference())
            ->setArgument('$fileName', '.setup.lock')
            ->setArgument('$logger', new Reference('logger', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE))
            ->setArgument('$retryAfterSeconds', 30)
            // $localFallback (setup.lock_fallback_local) is set by configureSetup().
            ->addTag('monolog.logger', ['channel' => 'site_backup']);
    }

    /**
     * True when the value holds an env placeholder (%env(…)%), i.e. it is only known at runtime.
     */
    private function isRuntimeValue(ContainerBuilder $container, mixed $value): bool
    {
        $usedEnvs = [];
        $container->resolveEnvPlaceholders($value, null, $usedEnvs);

        return $usedEnvs !== [];
    }

    /**
     * The enabled locales as a service argument: the normalized list, or (env var) a SetupLocales::normalize() factory.
     *
     * @return Definition|list<string>
     */
    private function enabledLocalesArgument(ContainerBuilder $container, mixed $locales): array|Definition
    {
        if (!$this->isRuntimeValue($container, $locales)) {
            return SetupLocales::normalize($locales);
        }

        return (new Definition('array'))
            ->setFactory([SetupLocales::class, 'normalize'])
            ->setArguments([$locales]);
    }

    /**
     * A list derived from the enabled locales (SetupLocales::$method($base, $locales, $setupPrefix)): computed now, or
     * (env var) by a factory at runtime.
     *
     * @param 'localizedPrefixes'|'withLocalizedSetupPattern' $method
     * @param list<string> $base
     *
     * @return Definition|list<string>
     */
    private function localeDerived(ContainerBuilder $container, string $method, array $base, mixed $locales, string $setupPrefix): array|Definition
    {
        if (!$this->isRuntimeValue($container, $locales)) {
            return SetupLocales::$method($base, $locales, $setupPrefix);
        }

        return (new Definition('array'))
            ->setFactory([SetupLocales::class, $method])
            ->setArguments([$base, $locales, $setupPrefix]);
    }

    /**
     * The capture (binlog) or chain restore account URL (1.39.1, fail closed).
     *
     * A literal null or '' is backup.database.url, as since 1.36 (the host never named a dedicated account); a literal
     * URL is used as is. An env placeholder (or a blank literal) is decided at runtime by
     * {@see AccountFallback::resolve()}: empty, blank or unset refuses (1.38's behaviour) unless
     * backup.database.<account>_fallback_to_database_url is true, which falls back to backup.database.url with a notice.
     *
     * @param array<string, mixed> $database backup.database
     * @param AccountFallback::BINLOG|AccountFallback::RESTORE $account
     */
    private function accountUrl(ContainerBuilder $container, array $database, string $account): Definition|string
    {
        $url       = (string) $database['url'];
        $dedicated = $database[$account . '_url'];
        $fallback  = $database[$account . '_fallback_to_database_url'];
        if ($dedicated === null || $dedicated === '') {
            return $url;
        }
        if (!$this->isRuntimeValue($container, $dedicated) && DedicatedAccountUrl::resolve($dedicated, null) !== '') {
            return DedicatedAccountUrl::resolve($dedicated, null);
        }

        return (new Definition('string'))
            ->setFactory([AccountFallback::class, 'resolve'])
            ->setArguments([$dedicated, $url, $fallback, $account, new Reference(self::CHANNEL_LOGGER_ID)]);
    }

    /**
     * How the capture (binlog) or chain restore account is chosen (1.40, ZFJ-I1 / ZFJ-I2): AccountFallback::SOURCE_*,
     * decided now for literals, at runtime (factory) for env placeholders.
     *
     * @param array<string, mixed> $database backup.database
     * @param AccountFallback::BINLOG|AccountFallback::RESTORE $account
     */
    private function accountSource(ContainerBuilder $container, array $database, string $account): Definition|string
    {
        $dedicated = $database[$account . '_url'];
        $fallback  = $database[$account . '_fallback_to_database_url'];
        if ($dedicated === null || $dedicated === '') {
            return AccountFallback::SOURCE_UNSET;
        }
        if (!$this->isRuntimeValue($container, $dedicated) && !$this->isRuntimeValue($container, $fallback)) {
            return AccountFallback::source($dedicated, $fallback);
        }

        return (new Definition('string'))
            ->setFactory([AccountFallback::class, 'source'])
            ->setArguments([$dedicated, $fallback]);
    }

    public function getAlias(): string
    {
        return Configuration::ALIAS;
    }

    /**
     * 1.36+: binary log incrementals and chain restores. The services exist always (no side effect until a chain
     * backup or restore asks for them); the archiver uses them only with backup.database.dumper: builtin.
     *
     * @param array<string, mixed> $config
     */
    private function configureIncremental(ContainerBuilder $container, array $config): void
    {
        $backup   = $config['backup'];
        $database = $backup['database'];
        $timeout  = $config['process_timeout'];
        $url      = (string) $database['url'];
        $workDir  = (string) $backup['work_dir'];
        // PP-M4: dedicated accounts for captures and restores; null or '' = backup.database.url.
        // 1.39.1: an env placeholder that resolves empty, blank or unset refuses, unless the fallback flag is on.
        $binlogUrl  = $this->accountUrl($container, $database, AccountFallback::BINLOG);
        $restoreUrl = $this->accountUrl($container, $database, AccountFallback::RESTORE);
        // PP-L6: the TLS settings of extra_options reach the option files of the binlog tools.
        $tls = array_values(array_filter($database['extra_options'], static fn ($o): bool => is_string($o) && preg_match('/^--(?:ssl|tls)-/', $o) === 1));

        $container->register(MysqlClientBinlogServer::class, MysqlClientBinlogServer::class)
            ->setArgument('$databaseUrl', $binlogUrl)
            ->setArgument('$clientBinary', (string) $database['client_binary'])
            ->setArgument('$timeoutSeconds', $timeout)
            ->setArgument('$workDir', $workDir)
            ->setArgument('$tlsOptions', $tls)
            ->setArgument('$settings', $this->settingsReference());
        $container->setAlias(BinlogServerInterface::class, MysqlClientBinlogServer::class)->setPublic(false);

        $container->register(MysqlBinlogTool::class, MysqlBinlogTool::class)
            ->setArgument('$binary', (string) $database['mysqlbinlog_binary'])
            ->setArgument('$timeoutSeconds', $timeout)
            ->setArgument('$settings', $this->settingsReference());

        $container->register(BinlogCapture::class, BinlogCapture::class)
            ->setArgument('$server', new Reference(BinlogServerInterface::class))
            ->setArgument('$databaseUrl', $binlogUrl)
            ->setArgument('$tool', new Reference(MysqlBinlogTool::class))
            ->setArgument('$workDir', $workDir)
            ->setArgument('$clock', new Reference(ClockInterface::class, ContainerBuilder::IGNORE_ON_INVALID_REFERENCE))
            ->setArgument('$mode', (string) $database['binlog_capture'])
            ->setArgument('$tlsOptions', $tls)
            ->setArgument('$accountSource', $this->accountSource($container, $database, AccountFallback::BINLOG))
            ->setArgument('$logger', new Reference('logger', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE))
            ->addTag('monolog.logger', ['channel' => 'site_backup']);
        $container->setAlias(BinlogCaptureInterface::class, BinlogCapture::class)->setPublic(false);

        $container->register(BinlogPrerequisites::class, BinlogPrerequisites::class)
            ->setArgument('$server', new Reference(BinlogServerInterface::class))
            ->setArgument('$binaries', [
                'mysqldump'   => (string) $database['binary'],
                'mysql'       => (string) $database['client_binary'],
                'mysqlbinlog' => (string) $database['mysqlbinlog_binary'],
            ])
            ->setArgument('$minExpirySeconds', $database['binlog_min_expiry_seconds'])
            ->setArgument('$database', $url)
            ->setArgument('$captureMode', (string) $database['binlog_capture'])
            ->setArgument('$workDir', $workDir);
        $container->setAlias(BinlogPrerequisitesInterface::class, BinlogPrerequisites::class)->setPublic(false);

        // ZFF-L2: binlog-check shows the effective capture / restore accounts (user@host only).
        if ($container->hasDefinition(BinlogCheckCommand::class)) {
            $container->getDefinition(BinlogCheckCommand::class)
                ->setArgument('$binlogAccountUrl', $binlogUrl)
                ->setArgument('$restoreAccountUrl', $restoreUrl)
                ->setArgument('$liveUrl', $url)
                // ZFJ-I2: three distinct labels (not set / opt-in fallback / a URL naming the app account).
                ->setArgument('$binlogAccountSource', $this->accountSource($container, $database, AccountFallback::BINLOG))
                ->setArgument('$restoreAccountSource', $this->accountSource($container, $database, AccountFallback::RESTORE));
        }

        $container->register(BinlogReplayer::class, BinlogReplayer::class)
            ->setArgument('$databaseUrl', $restoreUrl)
            ->setArgument('$tlsOptions', $tls)
            ->setArgument('$tool', new Reference(MysqlBinlogTool::class))
            ->setArgument('$clientBinary', (string) $database['client_binary'])
            ->setArgument('$timeoutSeconds', $timeout)
            ->setArgument('$workDir', $workDir)
            ->setArgument('$settings', $this->settingsReference());

        // The chain restore holds the operation lock itself: its importer must not take it again.
        $container->register('nowo_site_backup.chain.importer', DumpImporter::class)
            ->setArgument('$databaseUrl', $restoreUrl)
            ->setArgument('$clientBinary', (string) $database['client_binary'])
            ->setArgument('$skipSslVerifyServerCert', $database['skip_ssl_verify_server_cert'])
            ->setArgument('$timeoutSeconds', $timeout)
            ->setArgument('$settings', $this->settingsReference());

        $container->register(RestorePathGuard::class, RestorePathGuard::class)
            ->setFactory([RestorePathGuard::class, 'fromArchiver'])
            ->setArguments(['%kernel.project_dir%', array_values($config['restore']['protected_paths'] ?? []), new Reference(BackupArchiver::class)]);

        $container->register(ChainRestorer::class, ChainRestorer::class)
            ->setArgument('$archiver', new Reference(BackupArchiver::class))
            ->setArgument('$guard', new Reference(RestorePathGuard::class))
            ->setArgument('$projectDir', '%kernel.project_dir%')
            ->setArgument('$importer', new Reference('nowo_site_backup.chain.importer'))
            ->setArgument('$replayer', new Reference(BinlogReplayer::class))
            ->setArgument('$workerRestartSignal', new Reference(WorkerRestartSignal::class))
            ->setArgument('$accountSource', $this->accountSource($container, $database, AccountFallback::RESTORE))
            ->setArgument('$logger', new Reference('logger', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE))
            ->addTag('monolog.logger', ['channel' => 'site_backup']);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function configureStorage(ContainerBuilder $container, array $config): void
    {
        $progressFile = is_string($config['restore']['progress_file'] ?? null)
            ? $config['restore']['progress_file']
            : '%kernel.project_dir%/var/site-backup/restore-progress.json';
        $historyFile = is_string($config['storage']['history_file'] ?? null)
            ? $config['storage']['history_file']
            : '%kernel.project_dir%/var/site-backup/history.jsonl';

        $container->getDefinition(FilesystemRestoreProgressStorage::class)
            ->setArgument('$filePath', $progressFile);
        $container->getDefinition(FilesystemBackupHistoryStorage::class)
            ->setArgument('$filePath', $historyFile);

        $container->setAlias(RestoreProgressStorageInterface::class, FilesystemRestoreProgressStorage::class)->setPublic(false);
        $container->setAlias(BackupHistoryStorageInterface::class, FilesystemBackupHistoryStorage::class)->setPublic(false);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function configureArchiver(ContainerBuilder $container, array $config): void
    {
        $backup = $config['backup'];
        $dump   = $backup['database_dump_command'] ?? null;

        $container->getDefinition(BackupArchiver::class)
            ->setArgument('$projectDir', '%kernel.project_dir%')
            ->setArgument('$storageDir', $backup['storage_dir'])
            ->setArgument('$includePaths', array_values($backup['include_paths'] ?? []))
            ->setArgument('$excludePatterns', array_values($backup['exclude_patterns'] ?? []))
            ->setArgument('$databaseDumpCommand', is_string($dump) && $dump !== '' ? $dump : null)
            ->setArgument('$processTimeoutSeconds', $config['process_timeout'])
            ->setArgument('$runtimeStatePaths', $this->runtimeStatePaths($config))
            ->setArgument('$builtinDumper', $backup['database']['dumper'] === 'builtin' ? new Reference(BuiltinMysqlDumper::class) : null)
            ->setArgument('$secretPolicy', new Reference(SecretPathPolicy::class))
            ->setArgument('$workDir', (string) $backup['work_dir'])
            ->setArgument('$preflightDiskCheck', $backup['preflight_disk_check'])
            ->setArgument('$encryptor', new Reference(ArchiveEncryptorInterface::class))
            ->setArgument('$signer', new Reference(BackupSigner::class))
            ->setArgument('$statsCollector', new Reference(TableStatsCollector::class))
            ->setArgument('$binlogCapture', $backup['database']['dumper'] === 'builtin' ? new Reference(BinlogCaptureInterface::class) : null)
            ->setArgument('$binlogServer', $backup['database']['dumper'] === 'builtin' ? new Reference(BinlogServerInterface::class) : null)

            ->setArgument('$extractLimits', $backup['extract_limits'])
            ->setArgument('$settings', $this->settingsReference());
    }

    /**
     * Bundle runtime state files that must never be archived nor overwritten by a restore
     * (storage_dir is added by the archiver itself).
     *
     * @param array<string, mixed> $config
     *
     * @return list<string>
     */
    private function runtimeStatePaths(array $config): array
    {
        $paths = [];
        foreach ([
            $config['restore']['progress_file'] ?? null,
            $config['storage']['history_file'] ?? null,
            $config['setup']['progress_file'] ?? null,
        ] as $path) {
            if (is_string($path) && $path !== '') {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function configureRestore(ContainerBuilder $container, array $config): void
    {
        $setup = $config['setup'];
        $container->getDefinition(RestoreOrchestrator::class)
            ->setArgument('$projectDir', '%kernel.project_dir%')
            ->setArgument('$archiver', new Reference(BackupArchiver::class))
            ->setArgument('$progressStorage', new Reference(RestoreProgressStorageInterface::class))
            ->setArgument('$protectedRelativePaths', array_values($config['restore']['protected_paths'] ?? []))
            ->setArgument('$setupMarkers', new Reference(SetupMarkerManager::class))
            ->setArgument('$triggerSetupAfterRestore', $setup['trigger_after_restore'] ?? true)
            ->setArgument('$postRestoreSetupProfile', (string) ($setup['post_restore_profile'] ?? 'post_restore'))
            ->setArgument('$workerRestartSignal', new Reference(WorkerRestartSignal::class))
            // 1.40 (ZFL-M1 / ZFL-v-L2): from the configuration only (no store read on the restore gate); it covers the
            // timeout ceiling every provider is capped at.
            ->setArgument('$staleAfterSeconds', $this->restoreStaleAfterSeconds($container, $config))
            // REQ-DI-001: framework `clock` service when available (union type: not autowired), else the system clock.
            ->setArgument('$clock', new Reference(ClockInterface::class, ContainerBuilder::IGNORE_ON_INVALID_REFERENCE));
    }

    /**
     * @param array<string, mixed> $config
     */
    private function restoreStaleAfterSeconds(ContainerBuilder $container, array $config): Definition|int
    {
        $configured = $config['restore']['stale_after_seconds'] ?? null;
        $ceiling    = $config['runtime_settings']['max_process_timeout'] ?? null;
        // 1.40 (REQ-RUNTIME-004 rule 3): an env placeholder is resolved at runtime, not cast to 0 here.
        if ($this->isRuntimeValue($container, $configured) || $this->isRuntimeValue($container, $config['process_timeout']) || $this->isRuntimeValue($container, $ceiling)) {
            return (new Definition('int'))
                ->setFactory([SiteBackupConfig::class, 'staleAfterSeconds'])
                ->setArguments([$configured, $config['process_timeout'], $ceiling]);
        }
        if ($configured === 0) {
            return 0;
        }
        // 1.39 values when nothing exceeds 2 × process_timeout; an explicit smaller window is raised (ZFL-v-I2).
        $derived = 2 * max($config['process_timeout'], is_int($ceiling) ? $ceiling : 0);

        return is_int($configured) ? max($configured, $derived) : $derived;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function configureExclusions(ContainerBuilder $container, array $config): void
    {
        /** @var array{paths?: list<string>, path_prefixes?: list<string>, routes?: list<string>, patterns?: list<string>, ips?: list<string>} $exclusions */
        $exclusions  = $config['exclusions'];
        $paths       = array_values($exclusions['paths'] ?? []);
        $prefixes    = array_values($exclusions['path_prefixes'] ?? []);
        $panelPrefix = is_string($config['panel']['path_prefix'] ?? null) ? $config['panel']['path_prefix'] : '/_site_backup';
        if ($panelPrefix !== '' && !in_array($panelPrefix, $prefixes, true)) {
            $prefixes[] = $panelPrefix;
        }
        $setupPrefix = is_string($config['setup']['path_prefix'] ?? null) ? $config['setup']['path_prefix'] : '/_setup';
        if ($setupPrefix !== '' && !in_array($setupPrefix, $prefixes, true)) {
            $prefixes[] = $setupPrefix;
        }

        // v1.21: the Symfony toolbar / profiler are never site content; the setup gate redirected their XHRs, so the
        // toolbar of every gated page embedded the wizard page.
        foreach (['/_wdt/', '/_profiler/'] as $toolPrefix) {
            if (!in_array($toolPrefix, $prefixes, true)) {
                $prefixes[] = $toolPrefix;
            }
        }

        $patterns = array_values($exclusions['patterns'] ?? []);

        $localeConfig = $config['setup']['locale'] ?? [];
        if ((string) ($localeConfig['in_path'] ?? 'never') !== 'never') {
            $patterns = $this->localeDerived($container, 'withLocalizedSetupPattern', $patterns, $localeConfig['enabled'] ?? ['en'], $setupPrefix);
        }

        $container->getDefinition(SiteBackupExclusionMatcher::class)
            ->setArgument('$paths', $paths)
            ->setArgument('$pathPrefixes', $prefixes)
            ->setArgument('$routes', array_values($exclusions['routes'] ?? []))
            ->setArgument('$patterns', $patterns)
            ->setArgument('$ips', array_values($exclusions['ips'] ?? []));
    }

    /**
     * @param array<string, mixed> $security
     */
    private function configureAccessGate(ContainerBuilder $container, array $security): void
    {
        $custom = $security['access_gate'] ?? null;
        if (is_string($custom) && $custom !== '') {
            $innerId = $custom;
        } else {
            $hash = $security['password_hash'] ?? null;
            $container->getDefinition(PasswordSiteBackupAccessGate::class)
                ->setArgument('$passwordHash', is_string($hash) ? $hash : null)
                ->setArgument('$enabled', $security['password_protection'] ?? true);
            $innerId = PasswordSiteBackupAccessGate::class;
        }

        // v1.17+: every gate (default or custom) is wrapped: login throttle + session id rotation.
        $container->register(self::ACCESS_GATE_ID, ThrottledSiteBackupAccessGate::class)
            ->setArgument('$inner', new Reference($innerId))
            ->setArgument('$limiterFactory', $this->loginLimiterReference($container, $security['login_throttle'] ?? []))
            // REQ-OBS-001: login attempts on the site_backup channel (no logger service = no logging).
            ->setArgument('$logger', new Reference('logger', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE))
            // 1.35+: the user identifier of the PanelRequestContext handed to a framework-free inner gate.
            ->setArgument('$tokenStorage', new Reference('security.token_storage', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE))
            ->addTag('monolog.logger', ['channel' => 'site_backup']);

        $container->setAlias(SiteBackupAccessGateInterface::class, self::ACCESS_GATE_ID)->setPublic(false);
        $container->setAlias(PanelAccessGateInterface::class, self::ACCESS_GATE_ID)->setPublic(false);
    }

    /**
     * @param array<string, mixed> $throttle
     */
    private function loginLimiterReference(ContainerBuilder $container, array $throttle): ?Reference
    {
        if (($throttle['enabled'] ?? true) === false) {
            return null;
        }

        $hostLimiter = $throttle['limiter'] ?? null;
        if (is_string($hostLimiter) && $hostLimiter !== '') {
            return new Reference($hostLimiter);
        }

        // Storage pool is resolved by LoginThrottleStoragePass (cache_pool, cache.rate_limiter, cache.app).
        $container->register(self::LOGIN_LIMITER_STORAGE_ID, CacheStorage::class)
            ->addTag(LoginThrottleStoragePass::TAG, ['cache_pool' => $throttle['cache_pool'] ?? null]);

        $container->register(self::LOGIN_LIMITER_ID, RateLimiterFactory::class)
            ->setArgument('$config', [
                'id'       => 'nowo_site_backup_login',
                'policy'   => (string) ($throttle['policy'] ?? 'fixed_window'),
                'limit'    => $throttle['limit'] ?? 5,
                'interval' => (string) ($throttle['interval'] ?? '15 minutes'),
            ])
            ->setArgument('$storage', new Reference(self::LOGIN_LIMITER_STORAGE_ID))
            ->setArgument('$lockFactory', new Reference('lock.factory', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE));

        return new Reference(self::LOGIN_LIMITER_ID);
    }

    /**
     * `security.actor_resolver` (service id) or the static "panel" resolver (1.32 actor).
     *
     * @param array<string, mixed> $security
     */
    private function configureActorResolver(ContainerBuilder $container, array $security): void
    {
        $resolverId = $this->actorResolverId($security);

        // The service may implement either port (1.35+: PanelActorResolverInterface, or the deprecated one);
        // PortAliasValidityPass removes the alias of the port it does not implement (1.35.2+).
        $container->setAlias(ActorResolverInterface::class, $resolverId)->setPublic(false);
        $container->setAlias(PanelActorResolverInterface::class, $resolverId)->setPublic(false);
    }

    /** @param array<string, mixed> $security */
    private function actorResolverId(array $security): string
    {
        $resolverId = $security['actor_resolver'] ?? null;

        return is_string($resolverId) && $resolverId !== '' ? $resolverId : StaticActorResolver::class;
    }

    /** @param array<string, mixed> $security */
    private function registerAccessChecker(ContainerBuilder $container, array $security): void
    {
        $accessCheckerId = $security['access_checker'] ?? null;
        if (is_string($accessCheckerId) && $accessCheckerId !== '') {
            $container->setAlias(SiteBackupAccessCheckerInterface::class, $accessCheckerId)->setPublic(false);

            return;
        }

        if (($security['allow_unauthenticated'] ?? false) === true) {
            $accessCheckerId = 'nowo_site_backup.access_checker.allow_all';
            $container->setDefinition($accessCheckerId, new Definition(AllowAllSiteBackupAccessChecker::class));
        } else {
            $accessCheckerId = 'nowo_site_backup.access_checker.default';
            $container->setDefinition($accessCheckerId, (new Definition(ConfigurableSiteBackupAccessChecker::class))
                ->setAutowired(true)
                ->setArgument('$accessRoles', $security['access_roles']));
        }

        $container->setAlias(SiteBackupAccessCheckerInterface::class, $accessCheckerId)->setPublic(false);
    }

    /**
     * Prefer kernel.bundles: ContainerBuilder::hasExtension() can be false while SecurityBundle
     * is already registered (e.g. during early Flex cache:clear boots).
     */
    private function isSecurityBundleAvailable(ContainerBuilder $container): bool
    {
        if ($container->hasExtension('security')) {
            return true;
        }

        if (!$container->hasParameter('kernel.bundles')) {
            return false;
        }

        /** @var array<string, class-string> $bundles */
        $bundles = $container->getParameter('kernel.bundles');

        return isset($bundles['SecurityBundle']);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function configureManager(ContainerBuilder $container, array $config): void
    {
        $backup    = $config['backup'];
        $retention = $backup['retention'];
        $policy    = null;
        if ($retention['keep_last'] !== null || $retention['max_age_days'] !== null) {
            $policy = (new Definition(RetentionPolicy::class))
                ->setArgument('$keepLast', $retention['keep_last'])
                ->setArgument('$maxAgeDays', $retention['max_age_days']);
        }

        $container->getDefinition(SiteBackupManager::class)
            ->setArgument('$archiver', new Reference(BackupArchiver::class))
            ->setArgument('$restoreOrchestrator', new Reference(RestoreOrchestrator::class))
            ->setArgument('$historyStorage', new Reference(BackupHistoryStorageInterface::class))
            ->setArgument('$eventDispatcher', new Reference('event_dispatcher', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE))
            ->setArgument('$operationLock', new Reference(BackupOperationLock::class))
            ->setArgument('$localRetention', $policy)
            ->setArgument('$defaultFormat', ArchiveFormat::from((string) $backup['default_format']))
            ->setArgument('$defaultCompressionLevel', $backup['compression_level'])
            ->setArgument('$chainRestorer', new Reference(ChainRestorer::class))
            ->setArgument('$defaultRecordTableStats', $backup['drill']['record_table_stats'])
            ->setArgument('$settings', $this->settingsReference())
            ->setArgument('$retentionSuspension', new Reference(RetentionSuspensionInterface::class));
        $container->setAlias(IncrementalBackupManagerInterface::class, SiteBackupManager::class)->setPublic(false);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function configureSubscriber(ContainerBuilder $container, array $config): void
    {
        $definition = $container->getDefinition(RestoreRequestSubscriber::class);
        $definition
            ->setArgument('$enabled', $config['enabled'])
            ->setArgument('$manager', new Reference(SiteBackupManagerInterface::class))
            ->setArgument('$exclusionMatcher', new Reference(SiteBackupExclusionMatcher::class))
            ->setArgument('$twig', new Reference('twig', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE))
            ->setArgument('$template', $config['templates']['restore_page'])
            ->setArgument('$statusCode', $config['status_code'])
            ->setArgument('$panelPathPrefix', $config['panel']['path_prefix'])
            ->setArgument('$defaultMessage', $config['default_message'] !== '' && $config['default_message'] !== null
                ? (string) $config['default_message']
                : 'restore.page.message')
            ->setArgument('$translator', new Reference('translator', ContainerBuilder::NULL_ON_INVALID_REFERENCE));

        // REQ-SF-003 exception: the priority comes from config (subscriber_priority) and an attribute is static, so the
        // listener tag stays manual (no #[AsEventListener] on the class: no duplicate registration).
        $definition->clearTags();
        $definition->addTag('kernel.event_listener', [
            'event'    => 'kernel.request',
            'method'   => 'onKernelRequest',
            'priority' => $config['subscriber_priority'],
        ]);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function configureTwigGlobals(ContainerBuilder $container, array $config): void
    {
        if (!$container->hasDefinition(SiteBackupTwigExtension::class)) {
            return;
        }

        // Deprecated 1.x globals (removed in 2.0): pages use the UiKit layouts (nowo_ui_layout) through the view models.
        $setupLayout = $config['web_ui']['guest_layout_template'] ?? null;
        $panelLayout = $config['web_ui']['layout_template'] ?? null;
        $display     = $config['panel']['row_actions_display'] ?? null;

        $container->getDefinition(SiteBackupTwigExtension::class)
            ->setArgument('$manager', new Reference(SiteBackupManagerInterface::class))
            ->setArgument('$setupLayoutTemplate', is_string($setupLayout) ? $setupLayout : SiteBackupView::UI_KIT_GUEST_LAYOUT)
            ->setArgument('$panelLayoutTemplate', is_string($panelLayout) ? $panelLayout : '@NowoUiKit/layout/admin.html.twig')
            ->setArgument('$cssFramework', (string) ($config['css_framework'] ?? 'custom'))
            ->setArgument('$rowActionsDisplay', is_string($display) ? $display : 'kit')
            ->setArgument('$panelClasses', $config['panel']['extra_classes'] ?? []);
    }

    /**
     * Page renderer shared by the panel and setup controllers (REQ-UI-003) + UiKit area-nav provider (site_backup).
     *
     * @param array<string, mixed> $config
     */
    private function configureView(ContainerBuilder $container, array $config): void
    {
        $display = $config['panel']['row_actions_display'] ?? null;

        $container->register(SiteBackupView::class, SiteBackupView::class)
            ->setArgument('$twig', new Reference('twig'))
            ->setArgument('$pathPrefix', (string) $config['web_ui']['path_prefix'])
            ->setArgument('$layoutTemplate', $config['web_ui']['layout_template'])
            ->setArgument('$guestLayoutTemplate', $config['web_ui']['guest_layout_template'])
            ->setArgument('$templates', $config['templates'])
            ->setArgument('$rowActionsDisplay', in_array($display, SiteBackupView::ROW_ACTIONS_DISPLAYS, true) ? $display : null)
            ->addTag('nowo_ui_kit.area_nav_provider');
    }

    /**
     * @param array<string, mixed> $config
     */
    private function configurePanel(ContainerBuilder $container, array $config): void
    {
        // v1.19+: panel routes are imported through this loader so panel.enabled: false yields 404s (no routes)
        // instead of routes pointing at the removed controller service (500).
        $container->register(PanelRouteLoader::class, PanelRouteLoader::class)
            ->setArgument('$pathPrefix', (string) ($config['panel']['path_prefix'] ?? '/_site_backup'))
            ->setArgument('$enabled', $config['panel']['enabled'] && $container->hasDefinition(SiteBackupPanelController::class))
            ->addTag('routing.loader');

        if (!$container->hasDefinition(SiteBackupPanelController::class)) {
            return;
        }

        if ($config['panel']['enabled'] !== true) {
            $container->removeDefinition(SiteBackupPanelController::class);

            return;
        }

        $container->getDefinition(SiteBackupPanelController::class)
            ->setArgument('$manager', new Reference(SiteBackupManagerInterface::class))
            ->setArgument('$accessGate', new Reference(SiteBackupAccessGateInterface::class))
            ->setArgument('$twig', new Reference('twig'))
            ->setArgument('$templates', $config['templates'])
            ->setArgument('$pathPrefix', $config['panel']['path_prefix'])
            ->setArgument('$csrfTokenManager', new Reference(CsrfTokenManagerInterface::class, ContainerBuilder::IGNORE_ON_INVALID_REFERENCE))
            ->setArgument('$accessChecker', new Reference(SiteBackupAccessCheckerInterface::class))
            ->setArgument('$allowUnauthenticated', $config['security']['allow_unauthenticated'] === true)
            ->setArgument('$translator', new Reference('translator', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE))
            ->setArgument('$view', new Reference(SiteBackupView::class))
            // 1.35.2+: the configured service itself; PortAliasValidityPass drops the port alias it does not implement.
            ->setArgument('$actorResolver', new Reference($this->actorResolverId($config['security'])))
            ->setArgument('$tokenStorage', new Reference('security.token_storage', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE))
            ->setArgument('$conflictStatus', $config['conflict_response']['status'])
            ->setPublic(true);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function configureSetup(ContainerBuilder $container, array $config): void
    {
        $setup = $config['setup'];

        $localeConfig   = $setup['locale'] ?? [];
        $localeInPath   = (string) ($localeConfig['in_path'] ?? 'never');
        $localeDefault  = (string) ($localeConfig['default'] ?? 'en');
        $localeEnabled  = $this->enabledLocalesArgument($container, $localeConfig['enabled'] ?? ['en']);
        $unlocalizedStr = (string) ($localeConfig['unlocalized'] ?? 'redirect');
        $setupEnabled   = $setup['enabled'] === true;

        $container->register(SetupPathPrefixResolver::class, SetupPathPrefixResolver::class)
            ->setArgument('$requestStack', new Reference('request_stack'))
            ->setArgument('$basePrefix', $setup['path_prefix'])
            ->setArgument('$localeInPath', $localeInPath)
            ->setArgument('$defaultLocale', $localeDefault)
            ->setArgument('$enabledLocales', $localeEnabled);

        $container->register(SetupRouteLoader::class, SetupRouteLoader::class)
            ->setArgument('$pathPrefix', $setup['path_prefix'])
            ->setArgument('$localeInPath', $localeInPath)
            ->setArgument('$defaultLocale', $localeDefault)
            ->setArgument('$enabledLocales', $localeEnabled)
            ->setArgument('$unlocalizedMode', $unlocalizedStr)
            ->setArgument('$enabled', $setupEnabled)
            ->addTag('routing.loader');

        if ($container->hasDefinition(UnlocalizedDefaultLocaleSubscriber::class)) {
            if ($setupEnabled && $localeInPath === 'both' && $unlocalizedStr === 'serve') {
                $container->getDefinition(UnlocalizedDefaultLocaleSubscriber::class)
                    ->setArgument('$defaultLocale', $localeDefault)
                    ->setArgument('$unlocalizedMode', $unlocalizedStr)
                    ->setArgument(
                        '$translator',
                        new Reference('translator', ContainerBuilder::NULL_ON_INVALID_REFERENCE),
                    );
            } else {
                $container->removeDefinition(UnlocalizedDefaultLocaleSubscriber::class);
            }
        }

        $container->getDefinition(SetupMarkerManager::class)
            ->setArgument('$requiredFile', $setup['required_marker_file'])
            ->setArgument('$doneFile', $setup['done_marker_file'])
            ->setArgument('$reopenedFile', $setup['reopened_marker_file'] ?? null);

        // One-time setup access token (1.27+, REQ-SEC-004 CG F1): issued by nowo:site-backup:setup-token.
        $container->register(SetupAccessTokenStore::class, SetupAccessTokenStore::class)
            ->setArgument('$tokenFile', $setup['access_token_file'] ?? '%kernel.project_dir%/var/site-backup/setup.token');
        if ($container->hasDefinition(SetupTokenCommand::class)) {
            $container->getDefinition(SetupTokenCommand::class)
                ->setArgument('$pathPrefix', $setup['path_prefix']);
        }

        $dbalRef = $this->dbalConnectionReference($setup);

        $container->getDefinition(FilesystemSetupProgressStorage::class)
            ->setArgument('$filePath', $setup['progress_file']);

        $workerMemo = $setup['worker_memo'] ?? [];
        $probeTtl   = (int) ($workerMemo['schema_probe_ttl'] ?? 60);
        $ddlTtl     = (int) ($workerMemo['progress_ddl_ttl'] ?? 3600);

        $container->getDefinition(DoctrineDbalSetupStepJournal::class)
            ->setArgument('$connection', $dbalRef)
            ->setArgument('$tableName', (string) ($setup['progress_steps_table'] ?? DoctrineDbalSetupStepJournal::TABLE))
            ->setArgument('$ddlMemo', $ddlTtl > 0 ? $this->workerMemo($ddlTtl) : null);

        $stepRowsEnabled = $setup['progress_step_rows'] ?? true;
        $progressMode    = (string) ($setup['progress_storage'] ?? 'filesystem');
        if (in_array($progressMode, ['filesystem', 'cache'], true)) {
            $stepRowsEnabled = false;
        }

        $container->getDefinition(DoctrineDbalSetupProgressStorage::class)
            ->setArgument('$connection', $dbalRef)
            ->setArgument('$tableName', (string) ($setup['progress_table'] ?? DoctrineDbalSetupProgressStorage::TABLE))
            ->setArgument('$stepJournal', new Reference(DoctrineDbalSetupStepJournal::class))
            ->setArgument('$stepRowsEnabled', $stepRowsEnabled)
            ->setArgument('$ddlMemo', $ddlTtl > 0 ? $this->workerMemo($ddlTtl) : null);

        // 1.37+: chain / cache_doctrine warn once per request when their database layer fails (site_backup channel).
        $container->getDefinition(ChainSetupProgressStorage::class)
            ->setArgument('$filesystem', new Reference(FilesystemSetupProgressStorage::class))
            ->setArgument('$doctrine', new Reference(DoctrineDbalSetupProgressStorage::class))
            ->setArgument('$logger', new Reference('logger', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE))
            ->addTag('monolog.logger', ['channel' => 'site_backup']);

        $usesCache = in_array($progressMode, ['cache', 'cache_doctrine'], true);
        if ($usesCache) {
            $poolId = is_string($setup['progress_cache_pool'] ?? null) && $setup['progress_cache_pool'] !== ''
                ? $setup['progress_cache_pool']
                : 'cache.app';

            $container->getDefinition(CacheSetupProgressStorage::class)
                ->setArgument('$cache', new Reference($poolId))
                ->setArgument('$cacheKey', (string) ($setup['progress_cache_key'] ?? CacheSetupProgressStorage::DEFAULT_CACHE_KEY))
                ->setArgument('$ttlSeconds', $setup['progress_cache_ttl'] ?? 86400);

            $container->getDefinition(CacheDoctrineSetupProgressStorage::class)
                ->setArgument('$cache', new Reference(CacheSetupProgressStorage::class))
                ->setArgument('$doctrine', new Reference(DoctrineDbalSetupProgressStorage::class))
                ->setArgument(
                    '$schemaChecker',
                    new Reference(SchemaExistenceCheckerInterface::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE),
                )
                ->setArgument('$logger', new Reference('logger', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE))
                ->addTag('monolog.logger', ['channel' => 'site_backup']);
        } else {
            $container->removeDefinition(CacheSetupProgressStorage::class);
            $container->removeDefinition(CacheDoctrineSetupProgressStorage::class);
        }

        $progressStorage = match ($progressMode) {
            'doctrine'       => DoctrineDbalSetupProgressStorage::class,
            'chain'          => ChainSetupProgressStorage::class,
            'cache'          => CacheSetupProgressStorage::class,
            'cache_doctrine' => CacheDoctrineSetupProgressStorage::class,
            default          => FilesystemSetupProgressStorage::class,
        };
        $container->setAlias(SetupProgressStorageInterface::class, $progressStorage)->setPublic(false);

        $container->getDefinition(ConsoleProcessRunner::class)
            ->setArgument('$projectDir', '%kernel.project_dir%')
            ->setArgument('$phpBinary', $setup['php_binary'])
            ->setArgument('$timeoutSeconds', $config['process_timeout'])
            ->setArgument('$settings', $this->settingsReference());

        // The service may implement either port (1.35+: AdminAccountProvisionerInterface, or the deprecated one);
        // PortAliasValidityPass removes the alias of the port it does not implement (1.35.2+).
        $adminProvisioner = $setup['admin_provisioner'] ?? null;
        $adminProvisioner = is_string($adminProvisioner) && $adminProvisioner !== '' ? $adminProvisioner : NullAdminUserProvisioner::class;
        $container->setAlias(AdminUserProvisionerInterface::class, $adminProvisioner)->setPublic(false);
        $container->setAlias(AdminAccountProvisionerInterface::class, $adminProvisioner)->setPublic(false);

        $container->getDefinition(MarkerFileDetector::class)
            ->setArgument('$markers', new Reference(SetupMarkerManager::class))
            ->setArgument('$requireDoneMarker', $setup['require_done_marker'])
            ->setArgument('$enabled', $setup['detectors']['marker'] ?? true);

        $container->getDefinition(DoctrineConnectDetector::class)
            ->setArgument('$connection', $dbalRef)
            ->setArgument('$enabled', $setup['detectors']['doctrine_connect'] ?? false)
            ->setArgument('$healthyMemo', $probeTtl > 0 ? $this->workerMemo($probeTtl) : null);

        $container->getDefinition(DoctrineSchemaEmptyDetector::class)
            ->setArgument('$connection', $dbalRef)
            ->setArgument('$enabled', $setup['detectors']['doctrine_schema_empty'] ?? false)
            ->setArgument('$healthyMemo', $probeTtl > 0 ? $this->workerMemo($probeTtl) : null);

        $container->getDefinition(IncompleteSetupProgressDetector::class)
            ->setArgument('$progressStorage', new Reference(SetupProgressStorageInterface::class))
            ->setArgument('$markers', new Reference(SetupMarkerManager::class))
            ->setArgument('$enabled', $setup['detectors']['incomplete_progress'] ?? true);

        // Default durable store before evaluator wiring (host apps may replace the alias later).
        $container->setAlias(DurableSetupDoneStoreInterface::class, NullDurableSetupDoneStore::class)->setPublic(false);

        // Built-ins (above) + host apps via SetupNeedDetectorInterface / #[AsSetupNeedDetector].
        // Distinct from profile tab checkers (SetupTabCheckerInterface / checker: YAML).
        // short_circuit_when_done: skip detectors when setup.done or durable store says complete.
        $container->getDefinition(SetupWizardReopener::class)
            ->setArgument('$markers', new Reference(SetupMarkerManager::class))
            ->setArgument('$progressStorage', new Reference(SetupProgressStorageInterface::class))
            ->setArgument('$durableDoneStore', new Reference(DurableSetupDoneStoreInterface::class))
            ->setPublic(true);

        $container->getDefinition(SetupNeedEvaluator::class)
            ->setArgument('$detectors', new TaggedIteratorArgument('nowo.site_backup.setup_need_detector'))
            ->setArgument('$setupEnabled', $setup['enabled'] === true)
            ->setArgument('$shortCircuitWhenDone', $setup['short_circuit_when_done'] ?? true)
            ->setArgument('$markers', new Reference(SetupMarkerManager::class))
            ->setArgument('$durableDoneStore', new Reference(DurableSetupDoneStoreInterface::class))
            ->setArgument('$reopenWhenDetectorRequires', $setup['reopen_when_detector_requires'] ?? false)
            ->setArgument('$reopener', new Reference(SetupWizardReopener::class))
            ->setArgument('$logger', new Reference('logger', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE));

        $container->getDefinition(SetupStepFactory::class)
            ->setArgument('$runner', new Reference(ConsoleProcessRunner::class))
            ->setArgument('$markers', new Reference(SetupMarkerManager::class))
            // 1.35.2+: the configured service itself; PortAliasValidityPass drops the port alias it does not implement.
            ->setArgument('$adminProvisioner', new Reference($adminProvisioner))
            ->setArgument('$dbalConnection', $dbalRef)
            // Host steps (#[AsSetupStep]) are set by SetupStepsPass.
            ->setArgument('$customSteps', [])
            ->setArgument('$checkerLocator', new Reference(SetupTabCheckerLocator::class))
            ->setArgument('$dumpImporter', new Reference(DumpImporter::class))
            ->setArgument('$operationLock', new Reference(BackupOperationLock::class))
            ->setArgument('$restoreMarkerPath', rtrim((string) $config['backup']['storage_dir'], '/') . '/' . RestoreMarker::FILENAME)
            ->setArgument('$eventDispatcher', new Reference('event_dispatcher', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE))
            ->setArgument('$logger', new Reference('logger', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE))
            ->addTag('monolog.logger', ['channel' => 'site_backup']);

        /** @var array<string, array{steps?: list<array<string, mixed>>, tabs?: list<array<string, mixed>>, advance_mode?: string|null}> $profiles */
        $profiles      = $setup['profiles'];
        $normalized    = [];
        $checkerRefs   = [];
        $globalAdvance = is_string($setup['advance_mode'] ?? null) ? $setup['advance_mode'] : 'automatic';
        foreach ($profiles as $name => $profile) {
            $rawTabs  = $profile['tabs'] ?? [];
            $rawSteps = $profile['steps'] ?? [];
            $source   = is_array($rawTabs) && $rawTabs !== [] ? $rawTabs : $rawSteps;
            $steps    = [];
            foreach ($source as $step) {
                $clean = array_filter(
                    $step,
                    static fn (mixed $v): bool => $v !== null,
                );
                if (isset($clean['runner']) && is_array($clean['runner'])) {
                    $runner = array_filter(
                        $clean['runner'],
                        static fn (mixed $v): bool => $v !== null,
                    );
                    if (!isset($runner['type']) || !is_string($runner['type']) || $runner['type'] === '') {
                        unset($clean['runner']);
                    } else {
                        $clean['runner'] = $runner;
                    }
                }
                $checker = $clean['checker'] ?? null;
                if (is_string($checker) && $checker !== '') {
                    $checkerRefs[$checker] = new Reference($checker);
                }
                $steps[] = $clean;
            }
            $entry = ['steps' => $steps];
            $mode  = $profile['advance_mode'] ?? null;
            if (is_string($mode) && ($mode === 'automatic' || $mode === 'manual')) {
                $entry['advance_mode'] = $mode;
            }
            $normalized[$name] = $entry;
        }

        $container->getDefinition(SetupTabCheckerLocator::class)
            ->setArgument(
                '$container',
                ServiceLocatorTagPass::register($container, $checkerRefs),
            );

        $container->getDefinition(SetupOrchestrator::class)
            ->setArgument('$projectDir', '%kernel.project_dir%')
            ->setArgument('$stepFactory', new Reference(SetupStepFactory::class))
            ->setArgument('$progressStorage', new Reference(SetupProgressStorageInterface::class))
            ->setArgument('$markers', new Reference(SetupMarkerManager::class))
            ->setArgument('$profiles', $normalized)
            ->setArgument('$defaultProfile', $setup['default_profile'])
            ->setArgument('$eventDispatcher', new Reference('event_dispatcher', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE))
            ->setArgument('$defaultAdvanceMode', $globalAdvance)
            ->setArgument('$workerRestartSignal', new Reference(WorkerRestartSignal::class))
            ->setArgument('$setupLock', new Reference(self::SETUP_LOCK_ID));

        // 1.37+ (audit UT-1): the setup lock falls back to its local file only while the instance is cold (default).
        $container->register(SetupLockFallbackPolicy::class, SetupLockFallbackPolicy::class)
            ->setArgument('$markers', new Reference(SetupMarkerManager::class))
            ->setArgument('$durableDoneStore', new Reference(DurableSetupDoneStoreInterface::class, ContainerBuilder::IGNORE_ON_INVALID_REFERENCE))
            ->setArgument('$mode', (string) ($setup['lock_fallback_local'] ?? SetupLockFallbackPolicy::COLD_ONLY));
        $container->getDefinition(self::SETUP_LOCK_ID)
            ->setArgument('$localFallback', new Reference(SetupLockFallbackPolicy::class));

        if ($container->hasDefinition(SetupRequestSubscriber::class)) {
            $sub = $container->getDefinition(SetupRequestSubscriber::class);
            $sub
                ->setArgument('$enabled', $setupEnabled)
                ->setArgument('$needEvaluator', new Reference(SetupNeedEvaluator::class))
                ->setArgument('$backupManager', new Reference(SiteBackupManagerInterface::class))
                ->setArgument('$exclusionMatcher', new Reference(SiteBackupExclusionMatcher::class))
                ->setArgument('$setupPathPrefix', $setup['path_prefix'])
                ->setArgument('$panelPathPrefix', $config['panel']['path_prefix'])
                ->setArgument('$enabledLocales', $localeEnabled)
                ->setArgument('$pathPrefixResolver', new Reference(SetupPathPrefixResolver::class));
            // v1.31 (SB-1): setup.gate guests_and_admins checks the signed-in user, so it runs after the firewall
            // (kernel.request priority 8); `all` keeps the config-driven priority.
            $gate = ($setup['gate'] ?? 'all') === 'guests_and_admins' ? 'guests_and_admins' : 'all';
            if ($gate === 'guests_and_admins') {
                $sub
                    ->setArgument('$gate', $gate)
                    ->setArgument('$authorizationChecker', new Reference('security.authorization_checker', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE))
                    ->setArgument('$gateAdminRole', (string) ($setup['gate_admin_role'] ?? 'ROLE_ADMIN'));
            }
            // REQ-SF-003 exception: config-driven priority (subscriber_priority - 1), see configureSubscriber().
            $sub->clearTags();
            if ($setupEnabled) {
                $sub->addTag('kernel.event_listener', [
                    'event'    => 'kernel.request',
                    'method'   => 'onKernelRequest',
                    'priority' => $gate === 'guests_and_admins' ? self::SETUP_GATE_AFTER_FIREWALL_PRIORITY : $config['subscriber_priority'] - 1,
                ]);
            }
        }

        $this->configureDurableDoneAndColdStart($container, $setup, $localeEnabled);

        $container->register(SetupUnlocalizedLocaleRedirectController::class, SetupUnlocalizedLocaleRedirectController::class)
            ->setArgument('$urlGenerator', new Reference('router'))
            ->setPublic(true)
            // REQ-SF-004 rules 2 and 7: explicit controller tag, no autoconfiguration (its routes come from SetupRouteLoader).
            ->setAutoconfigured(false)
            ->addTag('controller.service_arguments');

        if (!$container->hasDefinition(SetupWizardController::class)) {
            return;
        }

        if (!$setupEnabled) {
            $container->removeDefinition(SetupWizardController::class);

            return;
        }

        // Setup-token gate presentation (1.22+): a shared immutable service (illustration + how-to steps).
        $container->register(SetupTokenGate::class, SetupTokenGate::class)
            ->setFactory([SetupTokenGate::class, 'fromConfig'])
            ->setArguments([$setup['token_gate'] ?? []]);

        $token = $setup['setup_token'] ?? null;
        $container->getDefinition(SetupWizardController::class)
            ->setArgument('$accessTokens', new Reference(SetupAccessTokenStore::class))
            ->setArgument('$allowWithoutToken', $this->allowSetupWithoutToken($container, $setup['allow_without_token'] ?? false))
            ->setArgument('$orchestrator', new Reference(SetupOrchestrator::class))
            ->setArgument('$needEvaluator', new Reference(SetupNeedEvaluator::class))
            ->setArgument('$twig', new Reference('twig'))
            ->setArgument('$templates', $config['templates'])
            ->setArgument('$pathPrefix', $setup['path_prefix'])
            ->setArgument('$brandName', $setup['brand_name'])
            ->setArgument('$setupToken', is_string($token) && $token !== '' ? $token : null)
            ->setArgument('$csrfTokenManager', new Reference(CsrfTokenManagerInterface::class, ContainerBuilder::IGNORE_ON_INVALID_REFERENCE))
            ->setArgument('$pathPrefixResolver', new Reference(SetupPathPrefixResolver::class))
            ->setArgument('$translator', new Reference('translator', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE))
            ->setArgument('$view', new Reference(SiteBackupView::class))
            ->setArgument('$tokenGate', new Reference(SetupTokenGate::class))
            ->setArgument('$conflictStatus', $config['conflict_response']['status'])
            ->setPublic(true);
    }

    /**
     * setup.allow_without_token (1.27+) re-opens the wizard page to anyone when no setup_token is set, so it must be a
     * literal boolean (an %env(bool:…)% placeholder is a non-empty string at build time and would read as true) and is
     * refused unless kernel.debug is true.
     */
    private function allowSetupWithoutToken(ContainerBuilder $container, mixed $value): bool
    {
        if (!is_bool($value)) {
            throw new InvalidConfigurationException('nowo_site_backup.setup.allow_without_token must be a literal boolean (true or false); environment placeholders such as %env(bool:...)% are not supported for security switches.');
        }

        if ($value && (!$container->hasParameter('kernel.debug') || $container->getParameter('kernel.debug') !== true)) {
            throw new InvalidConfigurationException('nowo_site_backup.setup.allow_without_token: true is only allowed when kernel.debug is true (dev / demo). Set setup.setup_token or issue a one-time token with "php bin/console nowo:site-backup:setup-token".');
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $setup
     * @param Definition|list<string> $localeEnabled literal list, or a SetupLocales factory (env var locales)
     */
    private function configureDurableDoneAndColdStart(ContainerBuilder $container, array $setup, array|Definition $localeEnabled): void
    {
        // Alias may already point at NullDurableSetupDoneStore from setup wiring; keep default unless host replaced it.
        if (!$container->hasAlias(DurableSetupDoneStoreInterface::class) && !$container->hasDefinition(DurableSetupDoneStoreInterface::class)) {
            $container->setAlias(DurableSetupDoneStoreInterface::class, NullDurableSetupDoneStore::class)->setPublic(false);
        }

        $durableDone = $setup['durable_done'] ?? [];
        $coldStart   = $setup['cold_start'] ?? [];

        $container->getDefinition(SetupDbDoneGuard::class)
            ->setArgument('$durableDoneStore', new Reference(DurableSetupDoneStoreInterface::class))
            ->setArgument('$needEvaluator', new Reference(SetupNeedEvaluator::class))
            ->setArgument('$markers', new Reference(SetupMarkerManager::class))
            ->setArgument('$progressStorage', new Reference(SetupProgressStorageInterface::class));

        if (($durableDone['enabled'] ?? false) === true) {
            $redirectTarget = is_string($durableDone['redirect_target'] ?? null) && $durableDone['redirect_target'] !== ''
                ? $durableDone['redirect_target']
                : '/';

            $container->getDefinition(SetupDbDoneRedirectSubscriber::class)
                ->setArgument('$setupDbDoneGuard', new Reference(SetupDbDoneGuard::class))
                ->setArgument('$setupPathPrefix', $setup['path_prefix'])
                ->setArgument('$enabledLocales', $localeEnabled)
                ->setArgument('$redirectTarget', $redirectTarget);
        } else {
            $container->removeDefinition(SetupDbDoneRedirectSubscriber::class);
        }

        if (($coldStart['enabled'] ?? false) !== true) {
            $container->removeDefinition(ColdStartSchemaGateSubscriber::class);
            $container->removeDefinition(MysqlSchemaExistenceChecker::class);

            return;
        }

        $dbalRef = $this->dbalConnectionReference($setup);

        $mysqlHost = $coldStart['mysql_host'] ?? null;
        $mysqlPort = $coldStart['mysql_port'] ?? 3306;
        $mysqlUser = $coldStart['mysql_user'] ?? null;
        $mysqlPass = $coldStart['mysql_password'] ?? null;
        $mysqlDb   = $coldStart['mysql_database'] ?? null;

        $container->getDefinition(MysqlSchemaExistenceChecker::class)
            ->setArgument('$connection', $dbalRef)
            ->setArgument('$host', is_string($mysqlHost) && $mysqlHost !== '' ? $mysqlHost : null)
            // An env placeholder (%env(int:DB_PORT)%) is a string here: kept, resolved at runtime.
            ->setArgument('$port', is_int($mysqlPort) || $this->isRuntimeValue($container, $mysqlPort) ? $mysqlPort : 3306)
            ->setArgument('$user', is_string($mysqlUser) && $mysqlUser !== '' ? $mysqlUser : null)
            ->setArgument('$password', is_string($mysqlPass) ? $mysqlPass : null)
            ->setArgument('$database', is_string($mysqlDb) && $mysqlDb !== '' ? $mysqlDb : null)
            ->setArgument('$requireApplicationTables', $coldStart['require_application_tables'] ?? true);

        $probeTtl = (int) ($setup['worker_memo']['schema_probe_ttl'] ?? 60);
        if ($probeTtl > 0) {
            $container->register(MemoizedSchemaExistenceChecker::class, MemoizedSchemaExistenceChecker::class)
                ->setArgument('$inner', new Reference(MysqlSchemaExistenceChecker::class))
                ->setArgument('$memo', $this->workerMemo($probeTtl));
            $container->setAlias(SchemaExistenceCheckerInterface::class, MemoizedSchemaExistenceChecker::class)->setPublic(false);
        } else {
            $container->setAlias(SchemaExistenceCheckerInterface::class, MysqlSchemaExistenceChecker::class)->setPublic(false);
        }

        $safePrefixes = array_values($coldStart['safe_path_prefixes'] ?? []);

        $container->getDefinition(ColdStartSchemaGateSubscriber::class)
            ->setArgument('$schemaChecker', new Reference(SchemaExistenceCheckerInterface::class))
            ->setArgument('$pathPrefixResolver', new Reference(SetupPathPrefixResolver::class))
            ->setArgument('$setupPathPrefix', $setup['path_prefix'])
            ->setArgument('$safePathPrefixes', $safePrefixes)
            ->setArgument('$enabledLocales', $localeEnabled)
            ->setArgument('$stopPropagation', $coldStart['stop_propagation'] ?? true);
    }

    /**
     * The DBAL connection of the setup storages, detectors, SQL import and cold-start gate (`setup.dbal_connection`,
     * 1.35+). The default stays `doctrine.dbal.default_connection`, ignored when DoctrineBundle is absent; an explicit
     * service id must exist (a typo fails the build instead of silently disabling the database detectors).
     *
     * @param array<string, mixed> $setup
     */
    private function dbalConnectionReference(array $setup): Reference
    {
        $connection = $setup['dbal_connection'] ?? null;
        if (is_string($connection) && $connection !== '' && $connection !== self::DEFAULT_DBAL_CONNECTION) {
            return new Reference($connection);
        }

        return new Reference(self::DEFAULT_DBAL_CONNECTION, ContainerBuilder::IGNORE_ON_INVALID_REFERENCE);
    }
}
