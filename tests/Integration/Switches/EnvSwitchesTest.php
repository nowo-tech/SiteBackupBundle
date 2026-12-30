<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Integration\Switches;

use Nowo\SiteBackupBundle\Backup\BackupArchiver;
use Nowo\SiteBackupBundle\Controller\SetupWizardController;
use Nowo\SiteBackupBundle\Controller\SiteBackupPanelController;
use Nowo\SiteBackupBundle\Crypto\AgeBinaryEncryptor;
use Nowo\SiteBackupBundle\Database\DumpImporter;
use Nowo\SiteBackupBundle\Database\TableStatsCollector;
use Nowo\SiteBackupBundle\Drill\Remote\RemoteRestoreDrill;
use Nowo\SiteBackupBundle\Drill\RestoreDrill;
use Nowo\SiteBackupBundle\EventSubscriber\ColdStartSchemaGateSubscriber;
use Nowo\SiteBackupBundle\EventSubscriber\LongRequestTimeLimitSubscriber;
use Nowo\SiteBackupBundle\EventSubscriber\ProductionSecretsGuardSubscriber;
use Nowo\SiteBackupBundle\EventSubscriber\RestoreRequestSubscriber;
use Nowo\SiteBackupBundle\Incremental\BinlogPrerequisites;
use Nowo\SiteBackupBundle\Restore\RestoreOrchestrator;
use Nowo\SiteBackupBundle\Security\AllowAllSiteBackupAccessChecker;
use Nowo\SiteBackupBundle\Security\ConfigurableSiteBackupAccessChecker;
use Nowo\SiteBackupBundle\Security\PasswordSiteBackupAccessGate;
use Nowo\SiteBackupBundle\Security\SiteBackupAccessCheckerInterface;
use Nowo\SiteBackupBundle\Service\SiteBackupManager;
use Nowo\SiteBackupBundle\Setup\ColdStart\MysqlSchemaExistenceChecker;
use Nowo\SiteBackupBundle\Setup\ConsoleProcessRunner;
use Nowo\SiteBackupBundle\Setup\Detector\DoctrineConnectDetector;
use Nowo\SiteBackupBundle\Setup\Detector\DoctrineSchemaEmptyDetector;
use Nowo\SiteBackupBundle\Setup\Detector\IncompleteSetupProgressDetector;
use Nowo\SiteBackupBundle\Setup\Detector\MarkerFileDetector;
use Nowo\SiteBackupBundle\Setup\Detector\SetupNeedEvaluator;
use Nowo\SiteBackupBundle\Setup\Storage\CacheSetupProgressStorage;
use Nowo\SiteBackupBundle\Setup\Storage\DoctrineDbalSetupProgressStorage;
use Nowo\SiteBackupBundle\Setup\Storage\SetupMarkerManager;
use Nowo\SiteBackupBundle\Signing\BackupSigner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Exception\EnvNotFoundException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\RateLimiter\RateLimiterFactory;

use function assert;
use function base64_encode;
use function str_repeat;

/**
 * Options written as `%env(...)%` on a real kernel (compiled and dumped, debug off): the value counts at run time, or the
 * build says that the option takes a literal.
 */
final class EnvSwitchesTest extends TestCase
{
    private const SWITCH = '%env(bool:NOWO_TEST_SWITCH)%';

    private const NUMBER = '%env(int:NOWO_TEST_SWITCH)%';

    protected function setUp(): void
    {
        (new Filesystem())->remove(SwitchesKernel::root());
    }

    protected function tearDown(): void
    {
        self::setVariable(null);
        (new Filesystem())->remove(SwitchesKernel::root());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string|null, string}>
     */
    public static function refusals(): iterable
    {
        yield 'variable' => [['security' => ['allow_unauthenticated' => self::SWITCH]], null, 'test'];
        yield 'variable and access_checker' => [['security' => ['allow_unauthenticated' => self::SWITCH, 'access_checker' => 'app.checker']], null, 'test'];
        yield 'variable left by when@<env>' => [[], 'literal_overrides_variable', 'other'];
        yield 'variable set by when@<env>' => [[], 'variable_overrides_literal', 'variable'];
        yield 'parameter that holds a variable' => [[], 'parameter_variable', 'test'];
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('refusals')]
    public function testAllowUnauthenticatedRefusesAVariable(array $config, ?string $file, string $environment): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('"nowo_site_backup.security.allow_unauthenticated" must be a literal true or false');
        $this->container($config, $file, $environment);
    }

    /**
     * @return iterable<string, array{string, string, class-string}>
     */
    public static function literals(): iterable
    {
        yield 'true replaces the variable' => ['literal_overrides_variable', 'on', AllowAllSiteBackupAccessChecker::class];
        yield 'false replaces the variable' => ['literal_overrides_variable', 'off', ConfigurableSiteBackupAccessChecker::class];
        yield 'other environment' => ['variable_overrides_literal', 'other', ConfigurableSiteBackupAccessChecker::class];
        yield 'parameter that holds false' => ['parameter_literal', 'test', ConfigurableSiteBackupAccessChecker::class];
        yield 'parameter that holds true' => ['parameter_literal', 'on', AllowAllSiteBackupAccessChecker::class];
    }

    /**
     * @param class-string $checker
     */
    #[DataProvider('literals')]
    public function testALiteralChoosesTheAccessChecker(string $file, string $environment, string $checker): void
    {
        self::assertInstanceOf($checker, $this->container([], $file, $environment)->get(SiteBackupAccessCheckerInterface::class));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function literalOptions(): iterable
    {
        $switch = 'literal true or false';
        $number = 'literal number';
        yield 'setup.enabled' => [['setup' => ['enabled' => self::SWITCH]], '"nowo_site_backup.setup.enabled" must be a ' . $switch];
        yield 'web_ui.enabled' => [['web_ui' => ['enabled' => self::SWITCH]], '"nowo_site_backup.web_ui.enabled" must be a ' . $switch];
        yield 'panel.enabled' => [['panel' => ['enabled' => self::SWITCH]], '"nowo_site_backup.web_ui.enabled" must be a ' . $switch];
        yield 'setup.cold_start.enabled' => [['setup' => ['cold_start' => ['enabled' => self::SWITCH]]], '"nowo_site_backup.setup.cold_start.enabled" must be a ' . $switch];
        yield 'setup.durable_done.enabled' => [['setup' => ['durable_done' => ['enabled' => self::SWITCH]]], '"nowo_site_backup.setup.durable_done.enabled" must be a ' . $switch];
        yield 'security.password_protection' => [['security' => ['password_protection' => self::SWITCH]], '"nowo_site_backup.security.password_protection" must be a ' . $switch];
        yield 'security.login_throttle.enabled' => [['security' => ['login_throttle' => ['enabled' => self::SWITCH]]], '"nowo_site_backup.security.login_throttle.enabled" must be a ' . $switch];
        yield 'security_guard.enabled' => [['security_guard' => ['enabled' => self::SWITCH]], '"nowo_site_backup.security_guard.enabled" must be a ' . $switch];
        yield 'security_guard.require_setup_token' => [['security_guard' => ['enabled' => true, 'require_setup_token' => self::SWITCH]], '"nowo_site_backup.security_guard.require_setup_token" must be a ' . $switch];
        yield 'security_guard.require_panel_password' => [['security_guard' => ['enabled' => true, 'require_panel_password' => self::SWITCH]], '"nowo_site_backup.security_guard.require_panel_password" must be a ' . $switch];
        yield 'security_guard.check_app_secret' => [['security_guard' => ['enabled' => true, 'check_app_secret' => self::SWITCH]], '"nowo_site_backup.security_guard.check_app_secret" must be a ' . $switch];
        yield 'security_guard.check_password_hash_shape' => [['security_guard' => ['enabled' => true, 'check_password_hash_shape' => self::SWITCH]], '"nowo_site_backup.security_guard.check_password_hash_shape" must be a ' . $switch];
        yield 'bump_time_limit' => [['bump_time_limit' => self::SWITCH], '"nowo_site_backup.bump_time_limit" must be a ' . $switch];
        yield 'subscriber_priority' => [['subscriber_priority' => self::NUMBER], '"nowo_site_backup.subscriber_priority" must be a ' . $number];
        yield 'conflict_response.status' => [['conflict_response' => ['status' => self::NUMBER]], '"nowo_site_backup.conflict_response.status" must be a ' . $number];
        yield 'security_guard.app_secret_min_length' => [['security_guard' => ['app_secret_min_length' => self::NUMBER]], '"nowo_site_backup.security_guard.app_secret_min_length" must be a ' . $number];
        yield 'setup.worker_memo.schema_probe_ttl' => [['setup' => ['worker_memo' => ['schema_probe_ttl' => self::NUMBER]]], '"nowo_site_backup.setup.worker_memo.schema_probe_ttl" must be a ' . $number];
        yield 'setup.worker_memo.progress_ddl_ttl' => [['setup' => ['worker_memo' => ['progress_ddl_ttl' => self::NUMBER]]], '"nowo_site_backup.setup.worker_memo.progress_ddl_ttl" must be a ' . $number];
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('literalOptions')]
    public function testAnOptionReadByTheBuildRefusesAVariable(array $config, string $message): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($message);
        $this->container($config);
    }

    public function testALiteralFalseRemovesThePanelAndTheSetupWizard(): void
    {
        $on = $this->container([]);
        self::assertTrue($on->has(SiteBackupPanelController::class));
        self::assertTrue($on->has(SetupWizardController::class));
        (new Filesystem())->remove(SwitchesKernel::root());

        $off = $this->container(['web_ui' => ['enabled' => false], 'setup' => ['enabled' => false]]);
        self::assertFalse($off->has(SiteBackupPanelController::class));
        self::assertFalse($off->has(SetupWizardController::class));
    }

    public function testALiteralTurnsTheGuardOrOneCheckOff(): void
    {
        $all = $this->container(['security_guard' => ['enabled' => true]]);
        foreach (['checkSetupToken', 'checkPanelPassword', 'checkAppSecret', 'checkPasswordHashShape'] as $check) {
            self::assertTrue(self::read($all, ProductionSecretsGuardSubscriber::class, $check), $check);
        }
        (new Filesystem())->remove(SwitchesKernel::root());

        $one = $this->container(['security_guard' => ['enabled' => true, 'check_app_secret' => false]]);
        self::assertFalse(self::read($one, ProductionSecretsGuardSubscriber::class, 'checkAppSecret'));
        self::assertTrue(self::read($one, ProductionSecretsGuardSubscriber::class, 'checkSetupToken'));
        (new Filesystem())->remove(SwitchesKernel::root());

        self::assertFalse($this->container(['security_guard' => ['enabled' => false]])->has(ProductionSecretsGuardSubscriber::class));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, class-string, string}>
     */
    public static function switches(): iterable
    {
        yield 'enabled' => [['enabled' => self::SWITCH], RestoreRequestSubscriber::class, 'enabled'];
        yield 'backup.preflight_disk_check' => [['backup' => ['preflight_disk_check' => self::SWITCH]], BackupArchiver::class, 'preflightDiskCheck'];
        yield 'backup.drill.record_table_stats' => [['backup' => ['drill' => ['record_table_stats' => self::SWITCH]]], SiteBackupManager::class, 'defaultRecordTableStats'];
        yield 'backup.drill.skip_binlog' => [['backup' => ['drill' => ['skip_binlog' => self::SWITCH]]], DumpImporter::class, 'drillSkipBinlog'];
        yield 'backup.database.skip_ssl_verify_server_cert in DumpImporter' => [['backup' => ['database' => ['skip_ssl_verify_server_cert' => self::SWITCH]]], DumpImporter::class, 'skipSslVerifyServerCert'];
        yield 'backup.database.skip_ssl_verify_server_cert in TableStatsCollector' => [['backup' => ['database' => ['skip_ssl_verify_server_cert' => self::SWITCH]]], TableStatsCollector::class, 'skipSslVerifyServerCert'];
        yield 'setup.reopen_when_detector_requires' => [['setup' => ['reopen_when_detector_requires' => self::SWITCH]], SetupNeedEvaluator::class, 'reopenWhenDetectorRequires'];
        yield 'setup.short_circuit_when_done' => [['setup' => ['short_circuit_when_done' => self::SWITCH]], SetupNeedEvaluator::class, 'shortCircuitWhenDone'];
        yield 'setup.require_done_marker' => [['setup' => ['require_done_marker' => self::SWITCH]], MarkerFileDetector::class, 'requireDoneMarker'];
        yield 'setup.trigger_after_restore' => [['setup' => ['trigger_after_restore' => self::SWITCH]], RestoreOrchestrator::class, 'triggerSetupAfterRestore'];
        yield 'setup.detectors.marker' => [['setup' => ['detectors' => ['marker' => self::SWITCH]]], MarkerFileDetector::class, 'enabled'];
        yield 'setup.detectors.doctrine_connect' => [['setup' => ['detectors' => ['doctrine_connect' => self::SWITCH]]], DoctrineConnectDetector::class, 'enabled'];
        yield 'setup.detectors.doctrine_schema_empty' => [['setup' => ['detectors' => ['doctrine_schema_empty' => self::SWITCH]]], DoctrineSchemaEmptyDetector::class, 'enabled'];
        yield 'setup.detectors.incomplete_progress' => [['setup' => ['detectors' => ['incomplete_progress' => self::SWITCH]]], IncompleteSetupProgressDetector::class, 'enabled'];
        yield 'setup.progress_step_rows' => [['setup' => ['progress_storage' => 'doctrine', 'progress_step_rows' => self::SWITCH]], DoctrineDbalSetupProgressStorage::class, 'stepRowsEnabled'];
        yield 'setup.cold_start.require_application_tables' => [['setup' => ['cold_start' => ['enabled' => true, 'require_application_tables' => self::SWITCH]]], MysqlSchemaExistenceChecker::class, 'requireApplicationTables'];
        yield 'setup.cold_start.stop_propagation' => [['setup' => ['cold_start' => ['enabled' => true, 'stop_propagation' => self::SWITCH]]], ColdStartSchemaGateSubscriber::class, 'stopPropagation'];
    }

    /**
     * @param array<string, mixed> $config
     * @param class-string $service
     */
    #[DataProvider('switches')]
    public function testASwitchFollowsTheVariable(array $config, string $service, string $property): void
    {
        self::setVariable('0');
        self::assertFalse($this->property($config, $service, $property));
        self::setVariable('1');
        self::assertTrue($this->property($config, $service, $property), 'same container');
        self::setVariable('false');
        self::assertFalse($this->property($config, $service, $property));
        self::setVariable('');
        self::assertFalse($this->property($config, $service, $property), 'empty');
        self::setVariable('yess');
        self::assertFalse($this->property($config, $service, $property), 'text that is not a boolean');
        self::setVariable(null);
        $this->expectException(EnvNotFoundException::class);
        $this->property($config, $service, $property);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function drillAccounts(): iterable
    {
        yield 'account of the site' => [null];
        yield 'account of its own' => ['mysql://drill@127.0.0.1/drill'];
    }

    /**
     * The local drill, the remote drill and both importers (DrillAccount) get the same value.
     */
    #[DataProvider('drillAccounts')]
    public function testEveryDrillFollowsSkipBinlog(?string $url): void
    {
        $config = static fn (string $variable): array => ['backup' => [
            'database' => ['url' => 'mysql://site@127.0.0.1/site'],
            'drill'    => ['database_url' => $url, 'skip_binlog' => $variable],
        ]];
        foreach ([['true', true], ['1', true], ['false', false], ['0', false], ['', false], ['yess', false]] as [$value, $expected]) {
            self::setVariable($value);
            self::assertSame([$expected, $expected, $expected], $this->skipBinlog($config(self::SWITCH)), 'value "' . $value . '"');
        }
        (new Filesystem())->remove(SwitchesKernel::root());
        self::setVariable(null);
        self::assertSame([false, false, false], $this->skipBinlog($config('%env(bool:default::NOWO_TEST_SWITCH)%')), 'undefined, with default:');
    }

    /**
     * @return iterable<string, array{array<string, mixed>, class-string, string}>
     */
    public static function numbers(): iterable
    {
        yield 'status_code' => [['status_code' => self::NUMBER], RestoreRequestSubscriber::class, 'statusCode'];
        yield 'process_timeout in DumpImporter' => [['process_timeout' => self::NUMBER], DumpImporter::class, 'timeoutSeconds'];
        yield 'process_timeout in BackupArchiver' => [['process_timeout' => self::NUMBER], BackupArchiver::class, 'processTimeoutSeconds'];
        yield 'process_timeout in ConsoleProcessRunner' => [['process_timeout' => self::NUMBER], ConsoleProcessRunner::class, 'timeoutSeconds'];
        yield 'bump_time_limit_seconds' => [['bump_time_limit' => true, 'bump_time_limit_seconds' => self::NUMBER], LongRequestTimeLimitSubscriber::class, 'seconds'];
        yield 'backup.compression_level' => [['backup' => ['compression_level' => self::NUMBER]], SiteBackupManager::class, 'defaultCompressionLevel'];
        yield 'backup.drill.stats_lock_wait_timeout' => [['backup' => ['drill' => ['stats_lock_wait_timeout' => self::NUMBER]]], TableStatsCollector::class, 'lockWaitTimeoutSeconds'];
        yield 'backup.database.binlog_min_expiry_seconds' => [['backup' => ['database' => ['binlog_min_expiry_seconds' => self::NUMBER]]], BinlogPrerequisites::class, 'minExpirySeconds'];
        yield 'backup.encryption.age.work_factor' => [['backup' => ['encryption' => ['age' => ['work_factor' => self::NUMBER]]]], AgeBinaryEncryptor::class, 'workFactor'];
        yield 'backup.encryption.age.max_work_factor' => [['backup' => ['encryption' => ['age' => ['work_factor' => 10, 'max_work_factor' => self::NUMBER]]]], AgeBinaryEncryptor::class, 'maxWorkFactor'];
        yield 'setup.progress_cache_ttl' => [['setup' => ['progress_storage' => 'cache', 'progress_cache_ttl' => self::NUMBER]], CacheSetupProgressStorage::class, 'ttlSeconds'];
    }

    /**
     * @param array<string, mixed> $config
     * @param class-string $service
     */
    #[DataProvider('numbers')]
    public function testANumberFollowsTheVariable(array $config, string $service, string $property): void
    {
        self::setVariable('11');
        self::assertSame(11, $this->property($config, $service, $property));
        self::setVariable('12');
        self::assertSame(12, $this->property($config, $service, $property), 'same container');
    }

    public function testTheTimeLimitOfAVariableIsNotReplacedByTheProcessTimeout(): void
    {
        self::setVariable('11');
        $config = ['bump_time_limit' => true, 'bump_time_limit_seconds' => self::NUMBER];

        self::assertNull($this->property($config, LongRequestTimeLimitSubscriber::class, 'settings'));
    }

    public function testTheLoginLimitFollowsTheVariable(): void
    {
        $config = ['security' => ['login_throttle' => ['limit' => self::NUMBER]]];
        self::setVariable('2');
        $factory = $this->container($config)->get('nowo_site_backup.login_limiter');
        self::assertInstanceOf(RateLimiterFactory::class, $factory);

        self::assertSame(2, $factory->create('client')->consume(0)->getLimit());
    }

    /**
     * @return iterable<string, array{string, string|null, bool, bool}> variable, value, required with a key, without
     */
    public static function signatures(): iterable
    {
        foreach (['0', 'false', 'no', 'off', ' FALSE '] as $value) {
            yield '"' . $value . '"' => [self::SWITCH, $value, false, false];
        }
        foreach (['1', 'true', 'yes', 'on', '2'] as $value) {
            yield '"' . $value . '"' => [self::SWITCH, $value, true, true];
        }
        foreach (['', ' ', 'flase', 'null', 'none'] as $value) {
            yield 'as not set: "' . $value . '"' => [self::SWITCH, $value, true, false];
        }
        yield 'not defined, with default:' => ['%env(bool:default::NOWO_TEST_SWITCH)%', null, true, false];
        yield 'defined, with default:' => ['%env(bool:default::NOWO_TEST_SWITCH)%', 'off', false, false];
        yield 'not: with a typo' => ['%env(not:NOWO_TEST_SWITCH)%', 'flase', true, true];
        yield 'not: with 1' => ['%env(not:NOWO_TEST_SWITCH)%', '1', false, false];
    }

    /**
     * Unsigned backups are accepted only when the variable says so. Empty text and typos leave the default: required once
     * a key is configured.
     */
    #[DataProvider('signatures')]
    public function testSigningRequiredIsOffOnlyWhenTheVariableSaysSo(string $variable, ?string $value, bool $withKey, bool $withoutKey): void
    {
        self::setVariable($value);
        foreach ([[['key' => base64_encode(str_repeat('k', 32))], $withKey], [[], $withoutKey]] as [$keys, $expected]) {
            (new Filesystem())->remove(SwitchesKernel::root());
            $signer = $this->container(['backup' => ['signing' => ['public_keys' => $keys, 'required' => $variable]]])->get(BackupSigner::class);
            self::assertInstanceOf(BackupSigner::class, $signer);
            self::assertSame($expected, $signer->isRequired(), $keys === [] ? 'without a key' : 'with a key');
        }
    }

    public function testSigningRequiredAsALiteral(): void
    {
        $keys = ['key' => base64_encode(str_repeat('k', 32))];
        foreach ([[false, false], [true, true], [null, true]] as [$literal, $expected]) {
            (new Filesystem())->remove(SwitchesKernel::root());
            $signer = $this->container(['backup' => ['signing' => ['public_keys' => $keys, 'required' => $literal]]])->get(BackupSigner::class);
            self::assertInstanceOf(BackupSigner::class, $signer);
            self::assertSame($expected, $signer->isRequired());
        }
    }

    public function testSigningRequiredNeedsTheVariableWithoutADefault(): void
    {
        $this->expectException(EnvNotFoundException::class);
        $this->container(['backup' => ['signing' => ['required' => self::SWITCH]]])->get(BackupSigner::class);
    }

    /**
     * Secrets, URLs, paths and the rest of the options that applications give as environment variables keep building.
     */
    public function testTheUsualVariablesOfAnApplicationStillBuild(): void
    {
        $text = '%env(default::NOWO_TEST_TEXT)%';
        self::setVariable('3307');
        self::setVariable('text', 'NOWO_TEST_TEXT');
        self::setVariable(base64_encode(str_repeat('k', 32)), 'NOWO_TEST_KEY');

        try {
            $container = $this->container([
                'process_timeout' => '%env(int:NOWO_TEST_SWITCH)%',
                'security'        => ['password_hash' => $text],
                'security_guard'  => [
                    'enabled'                   => true,
                    'app_secret'                => $text,
                    'forbidden_setup_tokens'    => [$text],
                    'forbidden_password_hashes' => [$text],
                    'forbidden_app_secrets'     => [$text],
                    'extra_secrets'             => [['label' => 'extra', 'value' => $text]],
                    'dsn_credentials'           => [['label' => 'queue', 'value' => $text, 'schemes' => ['amqp']]],
                ],
                'backup' => [
                    'database' => ['url' => $text, 'binlog_url' => $text, 'restore_url' => $text, 'binary' => $text, 'client_binary' => $text, 'mysqlbinlog_binary' => $text, 'dumper' => 'builtin'],
                    'drill'    => ['database_url' => $text],
                    'signing'  => ['secret_key' => '%env(default::NOWO_TEST_UNSET)%', 'key_id' => $text, 'public_keys' => ['key' => '%env(NOWO_TEST_KEY)%'], 'required' => '%env(bool:default::NOWO_TEST_UNSET)%'],
                ],
                'setup' => [
                    'setup_token'          => $text,
                    'required_marker_file' => $text,
                    'done_marker_file'     => $text,
                    'cold_start'           => ['enabled' => true, 'mysql_host' => $text, 'mysql_port' => self::NUMBER, 'mysql_user' => $text, 'mysql_password' => $text, 'mysql_database' => $text],
                ],
            ]);

            self::assertSame('text', self::read($container, PasswordSiteBackupAccessGate::class, 'passwordHash'));
            self::assertSame('text', self::read($container, SetupWizardController::class, 'setupToken'));
            self::assertSame('text', self::read($container, ProductionSecretsGuardSubscriber::class, 'appSecret'));
            self::assertSame(['text'], self::read($container, ProductionSecretsGuardSubscriber::class, 'forbiddenAppSecrets'));
            self::assertSame('text', self::read($container, DumpImporter::class, 'databaseUrl'));
            self::assertSame('text', self::read($container, DumpImporter::class, 'clientBinary'));
            self::assertSame('text', self::read($container, SetupMarkerManager::class, 'requiredFile'));
            self::assertSame('text', self::read($container, SetupMarkerManager::class, 'doneFile'));
            self::assertSame('text', self::read($container, MysqlSchemaExistenceChecker::class, 'host'));
            self::assertSame(3307, self::read($container, MysqlSchemaExistenceChecker::class, 'port'));
            self::assertSame('text', self::read($container, BackupSigner::class, 'keyId'));
        } finally {
            self::setVariable(null, 'NOWO_TEST_TEXT');
            self::setVariable(null, 'NOWO_TEST_KEY');
        }
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return list<bool> the live importer, the one of the local drill, the one of the remote drill
     */
    private function skipBinlog(array $config): array
    {
        $container = $this->container($config);
        $importer  = new ReflectionProperty(RestoreDrill::class, 'importer');
        $live      = $container->get(DumpImporter::class);
        $drill     = $container->get(RestoreDrill::class);
        $remote    = (new ReflectionProperty(RemoteRestoreDrill::class, 'drill'))->getValue($container->get(RemoteRestoreDrill::class));
        assert($live instanceof DumpImporter && $drill instanceof RestoreDrill && $remote instanceof RestoreDrill);
        $local = $importer->getValue($drill);
        $other = $importer->getValue($remote);
        assert($local instanceof DumpImporter && $other instanceof DumpImporter);

        return [$live->skipsBinlog(), $local->skipsBinlog(), $other->skipsBinlog()];
    }

    /**
     * @param class-string $service
     */
    private static function read(ContainerInterface $container, string $service, string $property): mixed
    {
        return (new ReflectionProperty($service, $property))->getValue($container->get($service));
    }

    /**
     * @param array<string, mixed> $config
     * @param class-string $service
     */
    private function property(array $config, string $service, string $property): mixed
    {
        return self::read($this->container($config), $service, $property);
    }

    /**
     * Services of a fresh kernel. The container is built once per test, then read from its dump.
     *
     * @param array<string, mixed> $config
     */
    private function container(array $config, ?string $file = null, string $environment = 'test'): ContainerInterface
    {
        $kernel = new SwitchesKernel($config, $file, $environment);
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        assert($container instanceof ContainerInterface);

        return $container;
    }

    private static function setVariable(?string $value, string $name = 'NOWO_TEST_SWITCH'): void
    {
        $_ENV[$name] = $value; // @phpstan-ignore frankenphp.worker.noEnvMutation
    }
}
