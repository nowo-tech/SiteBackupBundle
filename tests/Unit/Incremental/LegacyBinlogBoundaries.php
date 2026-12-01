<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Unit\Incremental;

use Nowo\SiteBackupBundle\Incremental\BinlogBoundaries;

use function array_search;
use function count;
use function in_array;
use function is_int;
use function sprintf;

/**
 * The 1.36.0–1.41.0 {@see BinlogBoundaries} cursor, kept verbatim (quadratic
 * `rawAt()` included) as the reference of the equivalence tests of 1.41.1. Not used by the bundle.
 */
final class LegacyBinlogBoundaries
{
    /** @var list<list<array{0: int, 1: int}>> */
    private array $files = [];

    /** @var list<list<array{0: int, 1: ?int}>> */
    private array $sequences = [];

    private bool $recordedMode = false;

    private int $file = 0;

    private int $pointer = 0;

    private string $phase = 'fde';

    private ?int $expectedEnd = null;

    private bool $awaitingHeader = false;

    private bool $headerRequired = false;

    private bool $ended = false;

    private function __construct(private readonly ?int $startPosition = null)
    {
    }

    /**
     * @param list<list<array{0: int, 1: int}>> $files event [start, end] pairs of every log, in decoding order
     */
    public static function raw(array $files, ?int $startPosition): self
    {
        $boundaries        = new self($startPosition);
        $boundaries->files = $files;

        return $boundaries;
    }

    /**
     * @param list<list<array{0: int, 1: ?int}>> $sequences per input: `# at` positions and the header end (or null)
     */
    public static function recorded(array $sequences): self
    {
        $boundaries               = new self();
        $boundaries->sequences    = $sequences;
        $boundaries->recordedMode = true;

        return $boundaries;
    }

    /**
     * The next input file of a recorded run begins (no-op for raw files: one decoded stream).
     */
    public function beginInput(int $input): void
    {
        if ($this->recordedMode) {
            $this->file           = $input;
            $this->pointer        = 0;
            $this->awaitingHeader = false;
            $this->headerRequired = false;
            $this->ended          = false;
        }
    }

    /**
     * A `# at N` line: null when it is the next real boundary, else why not.
     */
    public function at(int $position): ?string
    {
        $this->ended = false;
        if ($this->headerRequired) {
            return sprintf('the event before %d has no header', $position);
        }

        return $this->recordedMode ? $this->recordedAt($position) : $this->rawAt($position);
    }

    /**
     * An event header line with its `end_log_pos`.
     */
    public function header(int $end, bool $formatDescription): ?string
    {
        if (!$this->awaitingHeader) {
            return sprintf('an event header (end %d) that is not at an event start', $end);
        }
        if ($end !== $this->expectedEnd) {
            return sprintf('an event header ends at %d instead of %s', $end, (string) $this->expectedEnd);
        }
        if ($this->phase === 'fde-header' && !$formatDescription) {
            return 'the log does not start with its format description';
        }
        $this->awaitingHeader = false;
        $this->headerRequired = false;
        if ($this->phase === 'fde-header') {
            $this->phase   = $this->file === 0 && $this->startPosition !== null ? 'seek' : 'strict';
            $this->pointer = 1;
        }

        return null;
    }

    /**
     * The `# End of log file` trailer: allowed only once the stream is consumed.
     */
    public function end(): ?string
    {
        if ($this->headerRequired) {
            return 'the last event has no header';
        }
        $problem = $this->recordedMode
            ? ($this->pointer === count($this->sequences[$this->file] ?? []) ? null : 'the events end before their recorded index')
            : ($this->phase === 'strict' && $this->pointer === count($this->files[$this->file] ?? []) ? null : 'a log ends before its last event');
        $this->ended = $problem === null;

        return $problem;
    }

    /**
     * The decoded input is over: null when its last line was the end-of-log trailer of the last log.
     */
    public function complete(): ?string
    {
        if (!$this->ended) {
            return 'the decoded events stop before the end of the log';
        }

        return $this->recordedMode || $this->file === count($this->files) - 1 ? null : 'a captured log was not decoded';
    }

    private function recordedAt(int $position): ?string
    {
        $entry = $this->sequences[$this->file][$this->pointer] ?? null;
        if ($entry === null || $entry[0] !== $position) {
            return sprintf('"# at %d" is not the next recorded event', $position);
        }
        ++$this->pointer;
        $this->expectedEnd    = $entry[1];
        $this->awaitingHeader = $entry[1] !== null;
        $this->headerRequired = $entry[1] !== null;

        return null;
    }

    private function rawAt(int $position): ?string
    {
        $events = $this->files[$this->file] ?? [];
        if ($this->phase === 'strict' && $this->pointer >= count($events) && isset($this->files[$this->file + 1])) {
            ++$this->file;
            $this->phase = 'fde';
            $events      = $this->files[$this->file];
        }
        $starts = [];
        foreach ($events as [$start]) {
            $starts[] = $start;
        }

        switch ($this->phase) {
            case 'fde':
                // The format description is printed first, labelled with any event start of its log.
                if ($events === [] || !in_array($position, $starts, true)) {
                    return sprintf('"# at %d" is not an event start of the log', $position);
                }
                $this->phase          = 'fde-header';
                $this->expectedEnd    = $events[0][1];
                $this->awaitingHeader = true;

                return null;
            case 'fde-header':
                return 'the format description has no header';
            case 'seek':
                $index = array_search($position, $starts, true);
                if ($position !== $this->startPosition || !is_int($index)) {
                    return sprintf('"# at %d" is not the start position', $position);
                }
                $this->pointer = $index;
                $this->phase   = 'strict';
                break;
        }

        $event = $events[$this->pointer] ?? null;
        if ($event === null || $event[0] !== $position) {
            return sprintf('"# at %d" is not the next event start', $position);
        }
        ++$this->pointer;
        $this->expectedEnd    = $event[1];
        $this->awaitingHeader = true;

        return null;
    }
}
