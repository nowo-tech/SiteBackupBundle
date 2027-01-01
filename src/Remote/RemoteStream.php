<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Remote;

use Nowo\SiteBackupBundle\Exception\RemoteTargetException;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\ClockInterface as SleepingClockInterface;

use function feof;
use function fread;
use function stream_get_meta_data;

/**
 * One read from a remote stream (1.44.3+).
 *
 * @internal
 */
final class RemoteStream
{
    /** Pause after a read that brought nothing, so that waiting for a silent stream does not use a whole CPU. */
    private const PAUSE_SECONDS = 0.01;

    /**
     * An empty string means "nothing yet" (also after a read timeout) or the end of the stream: the caller loops, and
     * limits the time itself.
     *
     * @param resource $stream
     * @param positive-int $length
     *
     * @throws RemoteTargetException the read failed
     */
    public static function read($stream, int $length, ClockInterface $clock): string
    {
        $chunk = fread($stream, $length);
        // A read timeout of a PHP socket gives false too; the connection may still go on.
        // PHP leaves `timed_out` out for streams that cannot time out (`php://temp`, `data:`), whatever the stubs say.
        if ($chunk === false && (stream_get_meta_data($stream)['timed_out'] ?? false)) { // @phpstan-ignore nullCoalesce.offset
            $chunk = '';
        }
        if ($chunk === false) {
            throw new RemoteTargetException('The remote read failed or timed out.');
        }
        if ($chunk === '' && $clock instanceof SleepingClockInterface && !feof($stream)) {
            $clock->sleep(self::PAUSE_SECONDS);
        }

        return $chunk;
    }
}
