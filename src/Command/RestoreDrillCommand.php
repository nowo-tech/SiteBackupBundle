<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Command;

use InvalidArgumentException;
use Nowo\SiteBackupBundle\Drill\DrillReport;
use Nowo\SiteBackupBundle\Drill\Remote\RemoteDrillRequest;
use Nowo\SiteBackupBundle\Drill\Remote\RemoteRestoreDrillInterface;
use Nowo\SiteBackupBundle\Drill\RestoreDrill;
use Nowo\SiteBackupBundle\Log\SecretRedactor;
use Nowo\SiteBackupBundle\Model\BackupArtifact;
use Nowo\SiteBackupBundle\Service\SiteBackupManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

use function array_values;
use function count;
use function defined;
use function fgets;
use function implode;
use function is_array;
use function is_numeric;
use function is_resource;
use function is_string;
use function json_encode;
use function rtrim;
use function sprintf;

use const JSON_INVALID_UTF8_SUBSTITUTE;
use const STDIN;

/**
 * Restore drill (1.29+): imports a stored backup's dump into a throwaway schema, compares table statistics, drops the
 * schema. Exit 0 when the drill passes, 1 when tables differ, 2 on errors.
 *
 * 1.41+: `--remote` drills a backup id from the remote target, `--run` a host plan run id (through
 * {@see RemoteRestoreDrillInterface} and the host's ports). The password comes from `--password-stdin`, or — with
 * `--escrow` — from the host's escrow once the approval token (first line of stdin) was consumed. Same exit codes and
 * JSON report.
 *
 * 1.42+: `--tolerate-table` (repeatable, fnmatch patterns) adds to `backup.drill.tolerate_tables`: differences of those
 * tables are warnings. With `--json` (or `-v`), progress lines go to stderr; stdout holds the JSON report only.
 */
#[AsCommand(name: 'nowo:site-backup:drill', description: 'Restore a backup into a throwaway schema and compare row counts / checksums')]
final class RestoreDrillCommand extends Command
{
    public function __construct(
        private readonly SiteBackupManagerInterface $manager,
        private readonly RestoreDrill $drill,
        private readonly ?RemoteRestoreDrillInterface $remoteDrill = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('id', InputArgument::REQUIRED, 'Backup id in storage_dir (created with --record-table-stats / recordTableStats); with --remote a backup id on the remote target, with --run a host plan run id')
            ->addOption('schema', null, InputOption::VALUE_REQUIRED, 'Throwaway schema to create and drop', RemoteDrillRequest::DEFAULT_SCHEMA)
            ->addOption('row-tolerance', null, InputOption::VALUE_REQUIRED, 'Accepted row difference per table', '0')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print the report as JSON')
            ->addOption('remote', null, InputOption::VALUE_NONE, '1.41+: drill this backup id from the remote target')
            ->addOption('run', null, InputOption::VALUE_NONE, '1.41+: drill this host plan run id from its remote target')
            ->addOption('tenant', null, InputOption::VALUE_REQUIRED, '1.41+: tenant of the run (remote drills)')
            ->addOption('operator', null, InputOption::VALUE_REQUIRED, '1.41+: who runs the drill (remote drills; the approval is bound to it)', 'cli')
            ->addOption('escrow', null, InputOption::VALUE_NONE, '1.41+: use the escrowed archive password; the approval token is read from the first line of stdin')
            ->addOption('tolerate-table', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, '1.42+: table pattern (fnmatch: *, ?, [...]) whose differences are reported as warnings, not failures; added to backup.drill.tolerate_tables');
        PasswordInput::configure($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if ((bool) $input->getOption('remote') || (bool) $input->getOption('run')) {
            return $this->executeRemote($input, $output, $io);
        }
        $tolerance = $input->getOption('row-tolerance');
        $artifact  = $this->manager->getBackup((string) $input->getArgument('id'));
        if (!$artifact instanceof BackupArtifact || !is_numeric($tolerance) || (int) $tolerance < 0) {
            return $this->fail($input, $output, $io, 'Unknown backup id or invalid --row-tolerance.');
        }

        try {
            $tolerate = $this->tolerated($input);
            $password = PasswordInput::read($input);
            $report   = $this->drill->run($artifact, (string) $input->getOption('schema'), $password, (int) $tolerance, $this->progress($input, $output), $tolerate);
            $password?->wipe();
        } catch (Throwable $e) {
            return $this->fail($input, $output, $io, SecretRedactor::redact($e->getMessage()));
        }

        return $this->render($input, $output, $io, $report);
    }

    private function executeRemote(InputInterface $input, OutputInterface $output, SymfonyStyle $io): int
    {
        $tolerance = $input->getOption('row-tolerance');
        $env       = $input->getOption('password-env');
        $escrow    = (bool) $input->getOption('escrow');
        $remote    = $this->remoteDrill;
        $refusal   = match (true) {
            !$remote instanceof RemoteRestoreDrillInterface                       => 'The remote drill service is not available.',
            (bool) $input->getOption('remote') && (bool) $input->getOption('run') => 'Pass --remote (a backup id) or --run (a plan run id), not both.',
            is_string($env) && $env !== ''                                        => 'A remote drill reads the password from --password-stdin or the escrow (--escrow), never from the environment.',
            $escrow && (bool) $input->getOption('password-stdin')                 => 'Pass --password-stdin or --escrow, not both.',
            !is_numeric($tolerance) || (int) $tolerance < 0                       => 'Invalid --row-tolerance.',
            default                                                               => null,
        };
        if (!$remote instanceof RemoteRestoreDrillInterface || $refusal !== null) {
            return $this->fail($input, $output, $io, (string) $refusal);
        }

        $password = null;
        try {
            $id      = (string) $input->getArgument('id');
            $tenant  = $input->getOption('tenant');
            $request = new RemoteDrillRequest(
                operator: (string) $input->getOption('operator'),
                runId: (bool) $input->getOption('run') ? $id : null,
                backupId: (bool) $input->getOption('remote') ? $id : null,
                tenantId: is_string($tenant) && $tenant !== '' ? $tenant : null,
                schema: (string) $input->getOption('schema'),
                rowTolerance: (int) $tolerance,
                tolerateTables: $this->tolerated($input),
            );
            $stdin = $input instanceof StreamableInputInterface ? $input->getStream() : null;
            $stdin ??= defined('STDIN') ? STDIN : null;
            $password = PasswordInput::read($input, $stdin);
            $result   = $remote->drill($request, $password, $escrow ? $this->readToken($stdin) : null, $this->progress($input, $output));
        } catch (Throwable $e) {
            return $this->fail($input, $output, $io, SecretRedactor::redact($e->getMessage()));
        } finally {
            $password?->wipe();
        }

        return $this->render($input, $output, $io, $result->report, $result->toArray());
    }

    /**
     * Error exit (2). ZJD-L2: with --json, stdout holds `{"error": "..."}` only and the message goes to stderr.
     */
    private function fail(InputInterface $input, OutputInterface $output, SymfonyStyle $io, string $message): int
    {
        if ((bool) $input->getOption('json')) {
            $output->writeln((string) json_encode(['error' => $message], JSON_INVALID_UTF8_SUBSTITUTE), OutputInterface::OUTPUT_RAW);
            $io->getErrorStyle()->error($message);

            return Command::INVALID;
        }
        $io->error($message);

        return Command::INVALID;
    }

    /**
     * @return list<string>
     */
    private function tolerated(InputInterface $input): array
    {
        $patterns = $input->getOption('tolerate-table');
        $patterns = is_array($patterns) ? array_values($patterns) : [];
        RestoreDrill::assertTolerated($patterns);

        /* @var list<string> $patterns */
        return $patterns;
    }

    /**
     * 1.42+: progress on stderr with --json or -v (never on stdout).
     */
    private function progress(InputInterface $input, OutputInterface $output): ?DrillProgressPrinter
    {
        if (!$output instanceof ConsoleOutputInterface || (!(bool) $input->getOption('json') && !$output->isVerbose())) {
            return null;
        }

        return new DrillProgressPrinter($output->getErrorOutput());
    }

    /**
     * @param resource|null $stdin
     *
     * @throws InvalidArgumentException when there is no token (the message never contains it)
     */
    private function readToken($stdin): string
    {
        $line = is_resource($stdin) ? fgets($stdin) : false;
        if (!is_string($line) || rtrim($line, "\r\n") === '') {
            throw new InvalidArgumentException('--escrow needs the approval token on the first line of stdin.');
        }

        return rtrim($line, "\r\n");
    }

    /**
     * @param array<string, mixed>|null $json 1.41+: the remote drill's report (the local one plus remote fields)
     */
    private function render(InputInterface $input, OutputInterface $output, SymfonyStyle $io, DrillReport $report, ?array $json = null): int
    {
        if ((bool) $input->getOption('json')) {
            $output->writeln((string) json_encode($json ?? $report->toArray(), JSON_INVALID_UTF8_SUBSTITUTE));
        } else {
            if ($report->writtenDuringBackup !== []) {
                $io->note(sprintf('Written during the backup (rows compared with the dump snapshot, checksum not compared): %s.', implode(', ', $report->writtenDuringBackup)));
            }
            if ($report->tolerated !== []) {
                $io->warning(sprintf('%d tolerated table(s) differ (backup.drill.tolerate_tables / --tolerate-table):', count($report->tolerated)));
                $this->mismatchLines($io, $report->tolerated);
            }
            if ($report->passed) {
                $io->success(sprintf('Drill passed: %d tables match (%.1f s).', $report->tablesChecked - count($report->tolerated), $report->durationSeconds));
            } else {
                $io->error(sprintf('Drill failed: %d of %d tables differ.', count($report->mismatches), $report->tablesChecked));
                $this->mismatchLines($io, $report->mismatches);
            }
        }

        return $report->passed ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * @param list<array{table: string, expected_rows: ?int, actual_rows: ?int, expected_checksum: ?string, actual_checksum: ?string}> $mismatches
     */
    private function mismatchLines(SymfonyStyle $io, array $mismatches): void
    {
        foreach ($mismatches as $m) {
            $io->writeln(sprintf(' - %s: rows %s / %s, checksum %s / %s', $m['table'], $m['expected_rows'] ?? '-', $m['actual_rows'] ?? '-', $m['expected_checksum'] ?? '-', $m['actual_checksum'] ?? '-'));
        }
    }
}
