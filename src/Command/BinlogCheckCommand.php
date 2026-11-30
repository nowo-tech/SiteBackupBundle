<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Command;

use Nowo\SiteBackupBundle\Database\DedicatedAccountUrl;
use Nowo\SiteBackupBundle\Incremental\BinlogPrerequisitesInterface;
use Nowo\SiteBackupBundle\Incremental\Check;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use function sprintf;
use function strtoupper;
use function trim;

/**
 * Checks the binary log incremental prerequisites (1.36+): exit 0 when nothing fails (warnings allowed).
 *
 * 1.39+ (ZFF-L2): also shows the effective account (user@host, never the password) of captures (binlog_url) and chain
 * restores (restore_url). An empty or unset value now falls back to backup.database.url instead of failing: the row
 * says so, so a lost env var does not go unnoticed.
 */
#[AsCommand(name: 'nowo:site-backup:binlog-check', description: 'Check the MySQL prerequisites of binary log incremental backups')]
final class BinlogCheckCommand extends Command
{
    /**
     * @param string|null $binlogAccountUrl resolved backup.database.binlog_url (the fallback included)
     * @param string|null $restoreAccountUrl resolved backup.database.restore_url (the fallback included)
     * @param string|null $liveUrl backup.database.url; null = no account rows
     */
    public function __construct(
        private readonly BinlogPrerequisitesInterface $prerequisites,
        private readonly ?string $binlogAccountUrl = null,
        private readonly ?string $restoreAccountUrl = null,
        private readonly ?string $liveUrl = null,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io     = new SymfonyStyle($input, $output);
        $checks = $this->prerequisites->check();
        $rows   = [];
        foreach ($checks as $check) {
            $rows[] = [$check->name, strtoupper($check->status), $check->detail];
        }
        if ($this->liveUrl !== null) {
            $rows[] = ['account (captures)', 'INFO', $this->account($this->binlogAccountUrl, 'binlog_url')];
            $rows[] = ['account (chain restores)', 'INFO', $this->account($this->restoreAccountUrl, 'restore_url')];
        }
        $io->table(['Check', 'Status', 'Detail'], $rows);

        if (!Check::allPass($checks)) {
            $io->error('Binary log incrementals are not usable on this host yet.');

            return Command::FAILURE;
        }
        $io->success('Binary log incrementals can run here.');

        return Command::SUCCESS;
    }

    private function account(?string $url, string $setting): string
    {
        $effective = $url !== null && trim($url) !== '' ? $url : $this->liveUrl;
        if (DedicatedAccountUrl::isDedicated($effective, $this->liveUrl)) {
            return sprintf('%s (backup.database.%s)', DedicatedAccountUrl::describe($effective), $setting);
        }

        return sprintf('%s (the account of backup.database.url: backup.database.%s is empty, unset or the same account)', DedicatedAccountUrl::describe($effective), $setting);
    }
}
