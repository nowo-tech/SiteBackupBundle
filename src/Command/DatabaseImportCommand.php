<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Command;

use DateTimeImmutable;
use Nowo\SiteBackupBundle\Database\DumpImporter;
use Nowo\SiteBackupBundle\Event\DatabaseImportedEvent;
use Nowo\SiteBackupBundle\Exception\BackupAlreadyRunningException;
use Nowo\SiteBackupBundle\Exception\DumpFailedException;
use Nowo\SiteBackupBundle\Incremental\RestoreMarker;
use Nowo\SiteBackupBundle\Log\SecretRedactor;
use Psr\EventDispatcher\EventDispatcherInterface;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use function basename;

/**
 * Streams a SQL dump into the configured database through the `mysql` client (1.28+): constant memory, password
 * in the environment. It overwrites data, so it needs --force.
 */
#[AsCommand(name: 'nowo:site-backup:db-import', description: 'Import a SQL dump into the configured database through the mysql client (streamed)')]
final class DatabaseImportCommand extends Command
{
    /**
     * @param string|null $restoreMarkerPath 1.36.1+ (PP-D3-L1): where restores are recorded; the import closes every
     *                                       chain taken before it (null: not recorded)
     * @param EventDispatcherInterface|null $eventDispatcher 1.44+: receives {@see DatabaseImportedEvent} once the import ran
     */
    public function __construct(
        private readonly DumpImporter $importer,
        private readonly ?string $restoreMarkerPath = null,
        private readonly ?EventDispatcherInterface $eventDispatcher = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('file', InputArgument::REQUIRED, 'SQL file (e.g. var/site-backup/last-restore-dump.sql)')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Required: the import overwrites the tables it contains');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if (!(bool) $input->getOption('force')) {
            $io->error('The import overwrites the tables of the dump: run again with --force.');

            return Command::INVALID;
        }

        try {
            if ($this->restoreMarkerPath !== null) {
                RestoreMarker::write($this->restoreMarkerPath, new DateTimeImmutable(), 'db_import', basename((string) $input->getArgument('file')));
            }
        } catch (RuntimeException $e) {
            $io->error($e->getMessage() . ' Nothing was imported.');

            return Command::FAILURE;
        }

        $reference = basename((string) $input->getArgument('file'));
        try {
            $this->importer->import((string) $input->getArgument('file'));
        } catch (BackupAlreadyRunningException $e) {
            $io->error(SecretRedactor::redact($e->getMessage()));

            return Command::FAILURE;
        } catch (DumpFailedException $e) {
            // 1.44+: a failed import may have written part of the dump already.
            $this->eventDispatcher?->dispatch(new DatabaseImportedEvent(DatabaseImportedEvent::SOURCE_DB_IMPORT, $reference, true));
            $io->error(SecretRedactor::redact($e->getMessage()));

            return Command::FAILURE;
        }
        $this->eventDispatcher?->dispatch(new DatabaseImportedEvent(DatabaseImportedEvent::SOURCE_DB_IMPORT, $reference));

        $io->success('SQL dump imported.');

        return Command::SUCCESS;
    }
}
