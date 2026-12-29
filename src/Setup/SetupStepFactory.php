<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Setup;

use InvalidArgumentException;
use Nowo\SiteBackupBundle\Database\DumpImporter;
use Nowo\SiteBackupBundle\Lock\BackupOperationLock;
use Nowo\SiteBackupBundle\Setup\Step\AdminUserStep;
use Nowo\SiteBackupBundle\Setup\Step\BootstrapModeStep;
use Nowo\SiteBackupBundle\Setup\Step\CacheClearStep;
use Nowo\SiteBackupBundle\Setup\Step\ConditionalAnswerStep;
use Nowo\SiteBackupBundle\Setup\Step\ConsoleStep;
use Nowo\SiteBackupBundle\Setup\Step\CustomSetupStep;
use Nowo\SiteBackupBundle\Setup\Step\DatabaseCreateStep;
use Nowo\SiteBackupBundle\Setup\Step\DatabaseUrlStep;
use Nowo\SiteBackupBundle\Setup\Step\MarkerStep;
use Nowo\SiteBackupBundle\Setup\Step\MigrationsStep;
use Nowo\SiteBackupBundle\Setup\Step\RequirementsStep;
use Nowo\SiteBackupBundle\Setup\Step\SampleDataStep;
use Nowo\SiteBackupBundle\Setup\Step\SchemaUpdateStep;
use Nowo\SiteBackupBundle\Setup\Step\SqlFileStep;
use Nowo\SiteBackupBundle\Setup\Step\TabStep;
use Nowo\SiteBackupBundle\Setup\Storage\SetupMarkerManager;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;

use function array_filter;
use function array_keys;
use function array_values;
use function in_array;
use function is_array;
use function is_string;
use function sprintf;

/**
 * Builds setup steps from declarative profile config.
 */
final class SetupStepFactory
{
    /**
     * Step types built by this factory ({@see buildBuiltIn()} arms) plus `custom`: a host step can never use one
     * (MJ-S-L2), so it can never replace the admin creation, the `.env.local` rewrite or the SQL import.
     */
    public const RESERVED_TYPES = [
        'requirements', 'bootstrap_mode', 'database_url', 'database_create', 'cache_clear', 'schema_update',
        'migrations', 'sql_file', 'console', 'admin_user', 'sample_data', 'marker', 'custom',
    ];

    /**
     * @param array<string, SetupStepInterface> $customSteps keyed by type id; a reserved type is refused
     *
     * @throws InvalidArgumentException when a host step uses a reserved (built-in) type
     */
    public function __construct(
        private readonly ConsoleProcessRunner $runner,
        private readonly SetupMarkerManager $markers,
        private readonly AdminUserProvisionerInterface|AdminAccountProvisionerInterface $adminProvisioner,
        private readonly mixed $dbalConnection = null,
        private readonly array $customSteps = [],
        private readonly ?SetupTabCheckerLocator $checkerLocator = null,
        private readonly ?DumpImporter $dumpImporter = null,
        private readonly ?string $restoreMarkerPath = null,
        private readonly ?BackupOperationLock $operationLock = null,
        private readonly ?EventDispatcherInterface $eventDispatcher = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
        foreach (array_keys($this->customSteps) as $type) {
            if (in_array($type, self::RESERVED_TYPES, true)) {
                throw new InvalidArgumentException(sprintf('Host setup step type "%s" is reserved for a built-in step.', $type));
            }
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    public function create(array $config, int $index): SetupStepInterface
    {
        $type = is_string($config['type'] ?? null) ? $config['type'] : '';
        if ($type === '') {
            throw new InvalidArgumentException(sprintf('Setup step #%d is missing type.', $index));
        }

        if (isset($this->customSteps[$type])) {
            return $this->wrapTabMeta($this->wrapWhenAnswer($this->customSteps[$type], $config), $config);
        }

        $id    = is_string($config['id'] ?? null) ? $config['id'] : sprintf('%s_%d', $type, $index);
        $label = is_string($config['label'] ?? null) ? $config['label'] : $this->defaultLabel($type);

        if ($type === 'custom') {
            $inner = $this->createCustomInner($id, $label, $config);

            return $this->wrapTabMeta($this->wrapWhenAnswer($inner, $config), $config);
        }

        $step = $this->buildBuiltIn($type, $id, $label, $config);

        return $this->wrapTabMeta($this->wrapWhenAnswer($step, $config), $config);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function createCustomInner(string $id, string $label, array $config): SetupStepInterface
    {
        $runner = $config['runner'] ?? null;
        if (is_array($runner) && is_string($runner['type'] ?? null) && $runner['type'] !== '') {
            $runnerType  = $runner['type'];
            $runnerId    = is_string($runner['id'] ?? null) ? $runner['id'] : $id;
            $runnerLabel = is_string($runner['label'] ?? null) ? $runner['label'] : $label;

            return $this->buildBuiltIn($runnerType, $runnerId, $runnerLabel, $runner);
        }

        return new CustomSetupStep($id, $label);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function buildBuiltIn(string $type, string $id, string $label, array $config): SetupStepInterface
    {
        return match ($type) {
            'requirements' => new RequirementsStep(
                $id,
                $label,
                is_array($config['extensions'] ?? null) ? array_values(array_filter($config['extensions'], 'is_string')) : ['json', 'pdo'],
                is_array($config['writable'] ?? null) ? array_values(array_filter($config['writable'], 'is_string')) : ['var'],
                (bool) ($config['require_tar'] ?? true),
            ),
            'bootstrap_mode' => new BootstrapModeStep(
                $id,
                $label,
                is_array($config['paths'] ?? null) ? array_values(array_filter($config['paths'], 'is_string')) : [
                    'var/site-backup/full-import.sql',
                    'var/site-backup/last-restore-dump.sql',
                ],
            ),
            'database_url'    => new DatabaseUrlStep($id, $label, (bool) ($config['optional'] ?? true)),
            'database_create' => new DatabaseCreateStep($id, $label, $this->runner),
            'cache_clear'     => new CacheClearStep($id, $label, $this->runner),
            'schema_update'   => new SchemaUpdateStep($id, $label, $this->runner),
            'migrations'      => new MigrationsStep($id, $label, $this->runner),
            'sql_file'        => new SqlFileStep(
                $id,
                $label,
                is_array($config['paths'] ?? null) ? array_values(array_filter($config['paths'], 'is_string')) : [],
                (bool) ($config['if_exists'] ?? false),
                $this->dbalConnection,
                ($config['importer'] ?? null) === SqlFileStep::IMPORTER_CLIENT ? SqlFileStep::IMPORTER_CLIENT : SqlFileStep::IMPORTER_PDO,
                $this->dumpImporter,
                $this->restoreMarkerPath,
                $this->operationLock,
                $this->eventDispatcher,
                $this->logger,
            ),
            'console' => new ConsoleStep(
                $id,
                $label,
                $this->runner,
                $this->parseCommand($config['command'] ?? null),
            ),
            'admin_user' => new AdminUserStep(
                $id,
                $label,
                $this->adminProvisioner,
                is_array($config['roles'] ?? null) ? array_values(array_filter($config['roles'], 'is_string')) : ['ROLE_SUPER_ADMIN'],
                (bool) ($config['skip_if_admin_exists'] ?? true),
            ),
            'sample_data' => new SampleDataStep(
                $id,
                $label,
                $this->runner,
                $this->parseCommandsList($config['commands'] ?? []),
                is_string($config['when'] ?? null) ? $config['when'] : 'opt_in',
            ),
            'marker' => new MarkerStep($id, $label, $this->markers, (bool) ($config['write_done'] ?? true)),
            default  => throw new InvalidArgumentException(sprintf('Unknown setup step type "%s".', $type)),
        };
    }

    /**
     * @param array<string, mixed> $config
     */
    private function wrapWhenAnswer(SetupStepInterface $step, array $config): SetupStepInterface
    {
        $when = $config['when_answer'] ?? null;
        if (!is_array($when) || $when === []) {
            return $step;
        }

        foreach ($when as $key => $value) {
            if (!is_string($key) || !is_string($value)) {
                continue;
            }
            $step = new ConditionalAnswerStep($step, $key, $value);
        }

        return $step;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function wrapTabMeta(SetupStepInterface $step, array $config): SetupStepInterface
    {
        $checkerId   = is_string($config['checker'] ?? null) ? $config['checker'] : null;
        $template    = is_string($config['template'] ?? null) ? $config['template'] : null;
        $labelDomain = is_string($config['label_domain'] ?? null) && $config['label_domain'] !== ''
            ? $config['label_domain']
            : 'NowoSiteBackupBundle';
        $description = is_string($config['description'] ?? null) ? $config['description'] : null;
        $checker     = $this->checkerLocator?->get($checkerId);

        return new TabStep($step, $checker, $template, $labelDomain, $description);
    }

    /**
     * @param list<array<string, mixed>> $stepConfigs
     *
     * @return list<SetupStepInterface>
     */
    public function createAll(array $stepConfigs): array
    {
        $steps     = [];
        $hostTypes = [];
        foreach ($stepConfigs as $i => $config) {
            $type = is_string($config['type'] ?? null) ? $config['type'] : '';
            if (isset($this->customSteps[$type])) {
                // One shared service, one step id: a second use would share its progress (MJ-S-I2).
                if (isset($hostTypes[$type])) {
                    throw new InvalidArgumentException(sprintf('Host setup step type "%s" is used twice in one profile.', $type));
                }
                $hostTypes[$type] = true;
            }
            $steps[] = $this->create($config, $i);
        }

        return $steps;
    }

    private function defaultLabel(string $type): string
    {
        return 'setup.tab.' . $type;
    }

    /**
     * @return list<string>
     */
    private function parseCommand(mixed $command): array
    {
        if (is_array($command)) {
            return array_values(array_filter($command, 'is_string'));
        }
        if (!is_string($command) || $command === '') {
            throw new InvalidArgumentException('console step requires a command string or argument list.');
        }

        return preg_split('/\s+/', trim($command)) ?: [];
    }

    /**
     * @return list<list<string>>
     */
    private function parseCommandsList(mixed $commands): array
    {
        if (!is_array($commands)) {
            return [];
        }
        $out = [];
        foreach ($commands as $cmd) {
            $out[] = $this->parseCommand($cmd);
        }

        return $out;
    }
}
