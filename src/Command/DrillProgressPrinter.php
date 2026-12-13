<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Command;

use Nowo\SiteBackupBundle\Drill\DrillProgressInterface;
use Symfony\Component\Console\Output\OutputInterface;

use function hrtime;
use function sprintf;

/**
 * @internal 1.42+: `nowo:site-backup:drill --json` progress on stderr (stdout keeps the JSON report only). One line
 *           per phase change, then at most one line per {@see self::INTERVAL_NS} within a phase, and its last step.
 *           One instance per command run.
 */
final class DrillProgressPrinter implements DrillProgressInterface
{
    private const INTERVAL_NS = 1_000_000_000;

    private ?string $phase = null;

    private int|float $printed = 0;

    public function __construct(
        private readonly OutputInterface $stderr,
    ) {
    }

    public function __invoke(): void
    {
    }

    public function progress(string $phase, int $done = 0, int $total = 0): void
    {
        $now  = hrtime(true);
        $last = $total > 0 && $done >= $total;
        if ($phase === $this->phase && !$last && $now - $this->printed < self::INTERVAL_NS) {
            return;
        }
        $this->phase   = $phase; // @igor-ignore - Per-run printer: one instance per command run, never a service.
        $this->printed = $now; // @igor-ignore - Per-run printer: one instance per command run, never a service.
        $this->stderr->writeln(self::line($phase, $done, $total), OutputInterface::OUTPUT_RAW);
    }

    public static function line(string $phase, int $done, int $total): string
    {
        return match ($phase) {
            self::DOWNLOAD => sprintf('[drill] download %.1f / %.1f MB', $done / 1_048_576, $total / 1_048_576),
            self::VERIFY   => '[drill] verify (size, SHA-256, signature)',
            self::DECRYPT  => '[drill] decrypt and extract',
            self::IMPORT   => sprintf('[drill] import %d/%d tables', $done, $total),
            self::COMPARE  => sprintf('[drill] compare %d/%d tables', $done, $total),
            default        => '[drill] ' . $phase,
        };
    }
}
