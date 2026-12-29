<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Unit\Engine;

use Nowo\SiteBackupBundle\Backup\BackupArchiver;
use Nowo\SiteBackupBundle\Backup\SecretPathPolicy;
use Nowo\SiteBackupBundle\Command\DatabaseImportCommand;
use Nowo\SiteBackupBundle\Contract\RetentionSuspensionInterface;
use Nowo\SiteBackupBundle\Crypto\AgeBinaryEncryptor;
use Nowo\SiteBackupBundle\Crypto\ArchiveEncryptorInterface;
use Nowo\SiteBackupBundle\Database\BuiltinMysqlDumper;
use Nowo\SiteBackupBundle\Database\DumpImporter;
use Nowo\SiteBackupBundle\Database\MysqlClientSchemaInspector;
use Nowo\SiteBackupBundle\Database\SchemaInspectorInterface;
use Nowo\SiteBackupBundle\Database\TableStatsCollector;
use Nowo\SiteBackupBundle\DependencyInjection\Configuration;
use Nowo\SiteBackupBundle\DependencyInjection\SiteBackupExtension;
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
use Nowo\SiteBackupBundle\Exception\InvalidBackupOptionsException;
use Nowo\SiteBackupBundle\Lock\BackupOperationLock;
use Nowo\SiteBackupBundle\Remote\BackupRemoteTargetInterface;
use Nowo\SiteBackupBundle\Remote\FlysystemRemoteTarget;
use Nowo\SiteBackupBundle\Remote\RemoteBackupPublisher;
use Nowo\SiteBackupBundle\Retention\NeverSuspendedRetention;
use Nowo\SiteBackupBundle\Retention\RetentionPolicy;
use Nowo\SiteBackupBundle\Service\SiteBackupManager;
use Nowo\SiteBackupBundle\Setup\SetupStepFactory;
use Nowo\SiteBackupBundle\Signing\BackupSigner;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

use function restore_error_handler;
use function set_error_handler;

use const E_USER_DEPRECATED;

final class EngineWiringTest extends TestCase
{
    public function testDefaults(): void
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [[]]);
        $backup = $config['backup'];

        self::assertNotContains('.env', $backup['include_paths']);
        self::assertSame([], $backup['forbidden_paths']);
        self::assertSame('%kernel.project_dir%/var/site-backup/work', $backup['work_dir']);
        self::assertSame('tar.gz', $backup['default_format']);
        self::assertSame(6, $backup['compression_level']);
        self::assertTrue($backup['preflight_disk_check']);
        self::assertSame(['keep_last' => null, 'max_age_days' => null], $backup['retention']);
        self::assertSame('nowo_site_backup.operation', $backup['lock']['key']);
        self::assertSame('command', $backup['database']['dumper']);
        self::assertSame('%env(default::DATABASE_URL)%', $backup['database']['url']);
    }

    public function testCommandDumperWiring(): void
    {
        $container = $this->load([]);

        $archiver = $container->getDefinition(BackupArchiver::class);
        self::assertNull($archiver->getArgument('$builtinDumper'));
        self::assertSame('/tmp/sbb-wiring/var/site-backup/work', $container->getParameterBag()->resolveValue($archiver->getArgument('$workDir')));
        self::assertTrue($archiver->getArgument('$preflightDiskCheck'));
        self::assertSame(SecretPathPolicy::class, (string) $archiver->getArgument('$secretPolicy'));
        self::assertFalse($container->hasDefinition(BuiltinMysqlDumper::class));
        self::assertTrue($container->hasDefinition(DumpImporter::class));
        self::assertSame(MysqlClientSchemaInspector::class, (string) $container->getAlias(SchemaInspectorInterface::class));

        $manager = $container->getDefinition(SiteBackupManager::class);
        self::assertNull($manager->getArgument('$localRetention'));
        self::assertSame(ArchiveFormat::TarGz, $manager->getArgument('$defaultFormat'));
        self::assertSame(BackupOperationLock::class, (string) $manager->getArgument('$operationLock'));

        $lock = $container->getDefinition(BackupOperationLock::class);
        self::assertSame(2700.0, $lock->getArgument('$ttlSeconds'));
        self::assertInstanceOf(Reference::class, $lock->getArgument('$lockFactory'));

        self::assertSame(DumpImporter::class, (string) $container->getDefinition(SetupStepFactory::class)->getArgument('$dumpImporter'));
    }

    public function testBuiltinDumperRetentionAndForbiddenPaths(): void
    {
        $container = $this->load(['backup' => [
            'forbidden_paths'   => ['var/storage/private'],
            'default_format'    => 'zip',
            'compression_level' => 9,
            'retention'         => ['keep_last' => 7],
            'database'          => [
                'dumper'                      => 'builtin',
                'url'                         => 'mysql://u@h/d',
                'skip_ssl_verify_server_cert' => true,
                'extra_options'               => ['--column-statistics=0'],
                'required_tables'             => ['user'],
            ],
        ]]);

        self::assertSame(['var/storage/private'], $container->getDefinition(SecretPathPolicy::class)->getArgument('$forbiddenPaths'));
        $dumper = $container->getDefinition(BuiltinMysqlDumper::class);
        self::assertSame('mysql://u@h/d', $dumper->getArgument('$databaseUrl'));
        self::assertTrue($dumper->getArgument('$skipSslVerifyServerCert'));
        self::assertSame(['user'], $dumper->getArgument('$requiredTables'));
        self::assertSame(BuiltinMysqlDumper::class, (string) $container->getDefinition(BackupArchiver::class)->getArgument('$builtinDumper'));

        $manager = $container->getDefinition(SiteBackupManager::class);
        $policy  = $manager->getArgument('$localRetention');
        self::assertInstanceOf(Definition::class, $policy);
        self::assertSame(RetentionPolicy::class, $policy->getClass());
        self::assertSame(7, $policy->getArgument('$keepLast'));
        self::assertSame(ArchiveFormat::Zip, $manager->getArgument('$defaultFormat'));
        self::assertSame(9, $manager->getArgument('$defaultCompressionLevel'));
    }

    public function testEncryptionSigningDrillAndFlysystemWiring(): void
    {
        $container = $this->load(['backup' => [
            'encryption' => ['age' => ['binary' => '/opt/age/age', 'work_factor' => 16]],
            'signing'    => ['secret_key' => '%env(default::SITE_BACKUP_SIGNING_KEY)%', 'key_id' => 'prod', 'public_keys' => ['old' => 'AAAA']],
            'remote'     => ['flysystem_storage' => 'backups.storage'],
        ]]);

        $age = $container->getDefinition(AgeBinaryEncryptor::class);
        self::assertSame('/opt/age/age', $age->getArgument('$binary'));
        self::assertSame(16, $age->getArgument('$workFactor'));
        self::assertSame(20, $age->getArgument('$maxWorkFactor'));
        self::assertSame(AgeBinaryEncryptor::class, (string) $container->getAlias(ArchiveEncryptorInterface::class));
        self::assertSame('prod', $container->getDefinition(BackupSigner::class)->getArgument('$keyId'));
        self::assertSame(['old' => 'AAAA'], $container->getDefinition(BackupSigner::class)->getArgument('$publicKeys'));
        self::assertTrue($container->hasDefinition(RestoreDrill::class));
        self::assertTrue($container->hasDefinition(TableStatsCollector::class));
        self::assertSame('backups.storage', (string) $container->getDefinition(FlysystemRemoteTarget::class)->getArgument('$filesystem'));
        self::assertSame(FlysystemRemoteTarget::class, (string) $container->getAlias(BackupRemoteTargetInterface::class));
        self::assertSame(ArchiveEncryptorInterface::class, (string) $container->getDefinition(BackupArchiver::class)->getArgument('$encryptor'));

        self::assertFalse($this->load([])->hasDefinition(FlysystemRemoteTarget::class));
    }

    public function testDrillDatabaseUrlWiresDedicatedClients(): void
    {
        $container = $this->load(['backup' => ['drill' => ['database_url' => 'mysql://drill:CANARY-drill-pass-0000@db/beacon_drill']]]);

        // 1.39+: runtime factories (an env placeholder is only known at runtime); the raw value is their first argument.
        $importer = $container->getDefinition('nowo_site_backup.drill.importer');
        self::assertSame([DrillAccount::class, 'importer'], $importer->getFactory());
        self::assertSame('mysql://drill:CANARY-drill-pass-0000@db/beacon_drill', $importer->getArgument(0));
        self::assertSame(DumpImporter::class, (string) $importer->getArgument(2));
        self::assertSame([DrillAccount::class, 'collector'], $container->getDefinition('nowo_site_backup.drill.stats')->getFactory());
        $drill      = $container->getDefinition(RestoreDrill::class);
        $restricted = $drill->getArgument('$restrictedAccount');
        self::assertInstanceOf(Definition::class, $restricted);
        self::assertSame([DrillAccount::class, 'isRestricted'], $restricted->getFactory());
        self::assertSame(['mysql://drill:CANARY-drill-pass-0000@db/beacon_drill', '%env(default::DATABASE_URL)%'], $restricted->getArguments());
        self::assertSame('nowo_site_backup.drill.importer', (string) $drill->getArgument('$importer'));
        self::assertSame('nowo_site_backup.drill.stats', (string) $drill->getArgument('$collector'));
        self::assertSame(DumpImporter::class, (string) $drill->getArgument('$liveImporter'));
    }

    /**
     * 1.41: remote drill — fail-closed defaults for the three host ports, a public application API, env-only limits.
     */
    public function testRemoteDrillWiringAndLimits(): void
    {
        $container = $this->load([]);
        self::assertSame(ConfiguredRemoteDrillSourceResolver::class, (string) $container->getAlias(RemoteDrillSourceResolverInterface::class));
        self::assertSame(DenyAllDrillApprovalGate::class, (string) $container->getAlias(DrillApprovalGateInterface::class));
        self::assertSame(NoArchivePasswordEscrow::class, (string) $container->getAlias(ArchivePasswordEscrowInterface::class));
        // 1.44+ (LH-PURGE-HOOKS): never suspended by default; the manager and the remote prune ask the port.
        self::assertSame(NeverSuspendedRetention::class, (string) $container->getAlias(RetentionSuspensionInterface::class));
        self::assertSame(RetentionSuspensionInterface::class, (string) $container->getDefinition(SiteBackupManager::class)->getArgument('$retentionSuspension'));
        self::assertSame(RetentionSuspensionInterface::class, (string) $container->getDefinition(RemoteBackupPublisher::class)->getArgument('$retentionSuspension'));
        // 1.44+: a failing DatabaseImportedEvent listener is logged on the bundle's channel.
        foreach ([DatabaseImportCommand::class, SetupStepFactory::class] as $service) {
            $definition = $container->getDefinition($service);
            self::assertSame('logger', (string) $definition->getArgument('$logger'));
            self::assertSame([['channel' => 'site_backup']], $definition->getTag('monolog.logger'));
        }
        self::assertTrue($container->getAlias(RemoteRestoreDrillInterface::class)->isPublic());
        $drill = $container->getDefinition(RemoteRestoreDrill::class);
        self::assertSame(RemoteRestoreDrill::DEFAULT_MAX_ARCHIVE_BYTES, $drill->getArgument('$maxArchiveBytes'));
        self::assertSame(3600, $drill->getArgument('$downloadTimeoutSeconds'));
        self::assertSame(900, $drill->getArgument('$approvalMaxTtlSeconds'));
        self::assertSame(BackupOperationLock::DEFAULT_KEY, $drill->getArgument('$lockKey'));
        self::assertSame('', $container->getDefinition(ConfiguredRemoteDrillSourceResolver::class)->getArgument('$prefix'));

        $custom = $this->load(['backup' => ['drill' => ['remote' => ['prefix' => 'backups/prod/', 'max_archive_bytes' => 1024, 'download_timeout' => 60, 'approval_max_ttl' => 300]]]]);
        self::assertSame('backups/prod/', $custom->getDefinition(ConfiguredRemoteDrillSourceResolver::class)->getArgument('$prefix'));
        self::assertSame(1024, $custom->getDefinition(RemoteRestoreDrill::class)->getArgument('$maxArchiveBytes'));
        self::assertSame(60, $custom->getDefinition(RemoteRestoreDrill::class)->getArgument('$downloadTimeoutSeconds'));
        self::assertSame(300, $custom->getDefinition(RemoteRestoreDrill::class)->getArgument('$approvalMaxTtlSeconds'));

        foreach (['nope', '/abs/', 'a/../b/', ['x']] as $bad) {
            try {
                $this->load(['backup' => ['drill' => ['remote' => ['prefix' => $bad]]]]);
                self::fail('Expected InvalidConfigurationException');
            } catch (InvalidConfigurationException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(InvalidConfigurationException::class);
        $this->load(['backup' => ['drill' => ['remote' => ['approval_max_ttl' => 7200]]]]);
    }

    public function testUnsafeExtraOptionsFailAtBuild(): void
    {
        $this->expectException(InvalidBackupOptionsException::class);
        $this->load(['backup' => ['database' => ['dumper' => 'builtin', 'extra_options' => ['--result-file=/tmp/x']]]]);
    }

    public function testSecretIncludePathIsDeprecated(): void
    {
        $messages = [];
        // @phpstan-ignore-next-line (test-only, restored in finally)
        set_error_handler(static function (int $type, string $message) use (&$messages): bool {
            $messages[] = $message;

            return true;
        }, E_USER_DEPRECATED);

        try {
            $this->load(['backup' => ['include_paths' => ['config', '.env', 'var/secrets']]]);
        } finally {
            restore_error_handler();
        }

        self::assertCount(2, $messages);
        self::assertStringContainsString('".env"', $messages[0]);
    }

    public function testHostSchemaInspectorAliasIsKept(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', '/tmp/sbb-wiring');
        $container->setAlias(SchemaInspectorInterface::class, 'app.inspector');
        (new SiteBackupExtension())->load([['security' => ['allow_unauthenticated' => true]]], $container);

        self::assertSame('app.inspector', (string) $container->getAlias(SchemaInspectorInterface::class));
    }

    /**
     * @param array<string, mixed> $config
     */
    private function load(array $config): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', '/tmp/sbb-wiring');
        (new SiteBackupExtension())->load([['security' => ['allow_unauthenticated' => true]] + $config], $container);

        return $container;
    }
}
