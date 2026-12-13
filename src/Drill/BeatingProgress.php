<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Drill;

use Closure;

/**
 * @internal 1.42+: a {@see DrillProgressInterface} whose heartbeat is another closure (the remote drill's lock
 *           refresh, which itself calls the caller's heartbeat). One per drill call.
 */
final readonly class BeatingProgress implements DrillProgressInterface
{
    /**
     * @param Closure(): void $beat
     */
    public function __construct(
        private DrillProgressInterface $progress,
        private Closure $beat,
    ) {
    }

    public function __invoke(): void
    {
        ($this->beat)();
    }

    public function progress(string $phase, int $done = 0, int $total = 0): void
    {
        $this->progress->progress($phase, $done, $total);
    }
}
