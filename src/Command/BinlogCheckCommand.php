<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Command;

use Nowo\SiteBackupBundle\Database\AccountFallback;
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
 * restores (restore_url). 1.39.1: an env value that resolves empty, blank or unset is refused unless the matching
 * backup.database.*_fallback_to_database_url flag is on; the row says "refused: not configured" or
 * "fallback: app account (user@host:port)", so a lost env var does not go unnoticed. 1.40 (ZFJ-I2): with the account
 * source, the app account is labelled by why it is used: no dedicated URL set, the opt-in fallback, or a dedicated URL
 * that names the app account.
 */
#[AsCommand(name: 'nowo:site-backup:binlog-check', description: 'Check the MySQL prerequisites of binary log incremental backups')]
final class BinlogCheckCommand extends Command
{
    /**
     * @param string|null $binlogAccountUrl resolved backup.database.binlog_url (the fallback or the refusal included);
     *                                      null or blank = the account of $liveUrl
     * @param string|null $restoreAccountUrl resolved backup.database.restore_url (the fallback or the refusal included);
     *                                       null or blank = the account of $liveUrl
     * @param string|null $liveUrl backup.database.url; null = no account rows
     * @param string|null $binlogAccountSource 1.40: how the capture account was chosen (AccountFallback::SOURCE_*);
     *                                         null = the 1.39.1 labels
     * @param string|null $restoreAccountSource 1.40: the same for the chain restore account
     */
    public function __construct(
        private readonly BinlogPrerequisitesInterface $prerequisites,
        private readonly ?string $binlogAccountUrl = null,
        private readonly ?string $restoreAccountUrl = null,
        private readonly ?string $liveUrl = null,
        private readonly ?string $binlogAccountSource = null,
        private readonly ?string $restoreAccountSource = null,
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
            $rows[] = ['account (captures)', ...$this->account($this->binlogAccountUrl, AccountFallback::BINLOG, $this->binlogAccountSource)];
            $rows[] = ['account (chain restores)', ...$this->account($this->restoreAccountUrl, AccountFallback::RESTORE, $this->restoreAccountSource)];
        }
        $io->table(['Check', 'Status', 'Detail'], $rows);

        if (!Check::allPass($checks)) {
            $io->error('Binary log incrementals are not usable on this host yet.');

            return Command::FAILURE;
        }
        $io->success('Binary log incrementals can run here.');

        return Command::SUCCESS;
    }

    /**
     * @return array{string, string} status and detail
     */
    private function account(?string $url, string $account, ?string $source): array
    {
        if (AccountFallback::refusal($url) !== null) {
            return ['WARN', sprintf('refused: not configured (set backup.database.%1$s_url or enable backup.database.%1$s_fallback_to_database_url)', $account)];
        }
        $effective = $url !== null && trim($url) !== '' ? $url : $this->liveUrl;
        if (DedicatedAccountUrl::isDedicated($effective, $this->liveUrl)) {
            return ['INFO', sprintf('%s (backup.database.%s_url)', DedicatedAccountUrl::describe($effective), $account)];
        }

        // ZFJ-I2: say why the app account is used (1.40); without the source, the 1.39.1 label.
        return ['INFO', match ($source) {
            AccountFallback::SOURCE_UNSET     => sprintf('app account, no dedicated URL: backup.database.%s_url is not set (%s)', $account, DedicatedAccountUrl::describe($effective)),
            AccountFallback::SOURCE_FALLBACK  => sprintf('fallback: app account, backup.database.%s_fallback_to_database_url is on (%s)', $account, DedicatedAccountUrl::describe($effective)),
            AccountFallback::SOURCE_DEDICATED => sprintf('same account as backup.database.url: backup.database.%s_url names the app account (%s)', $account, DedicatedAccountUrl::describe($effective)),
            default                           => sprintf('fallback: app account (%s)', DedicatedAccountUrl::describe($effective)),
        }];
    }
}
