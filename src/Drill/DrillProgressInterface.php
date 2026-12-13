<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Drill;

/**
 * Drill progress (1.42+): pass an implementation as the `$tick` of {@see RestoreDrill::run()},
 * {@see RestoreDrill::importAndCompare()} or {@see Remote\RemoteRestoreDrillInterface::drill()}. It is still called as
 * the heartbeat (`__invoke()`), and also told which phase runs. `nowo:site-backup:drill --json` prints these to
 * stderr while stdout keeps the JSON report only.
 *
 * Phases, in order: download (bytes done / total), verify, decrypt (decryption and extraction), import (tables
 * created in the drill schema / tables expected, polled every few seconds), compare (0 / tables, then tables /
 * tables). The remote drill reports all of them; the local drill starts at decrypt.
 */
interface DrillProgressInterface
{
    public const DOWNLOAD = 'download';

    public const VERIFY = 'verify';

    public const DECRYPT = 'decrypt';

    public const IMPORT = 'import';

    public const COMPARE = 'compare';

    /**
     * Heartbeat (called often while a step runs).
     */
    public function __invoke(): void;

    /**
     * @param string $phase one of the constants
     * @param int $done bytes or tables done (0 when the phase has no measure)
     * @param int $total bytes or tables in all (0 when unknown)
     */
    public function progress(string $phase, int $done = 0, int $total = 0): void;
}
