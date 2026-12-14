<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Unit\Incremental;

use Closure;
use DateTimeImmutable;
use Nowo\SiteBackupBundle\Incremental\BinlogBoundaries;
use Nowo\SiteBackupBundle\Incremental\BinlogFilterResult;
use Nowo\SiteBackupBundle\Incremental\BinlogSchemaFilter;
use Nowo\SiteBackupBundle\Tests\Unit\Engine\EngineFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

use function array_map;
use function array_values;
use function count;
use function file_get_contents;
use function file_put_contents;
use function hash;
use function hrtime;
use function implode;
use function json_encode;
use function max;
use function min;
use function mt_rand;
use function mt_srand;
use function sprintf;
use function str_repeat;
use function str_replace;
use function strpos;
use function substr;

use const DATE_ATOM;
use const INF;
use const JSON_THROW_ON_ERROR;

/**
 * 1.41.1: binlog boundary checks and event assembly are linear in the decoded stream (they were quadratic in the events
 * of a log, and in the lines of an event without header), with exactly the 1.36.0–1.41.0 behaviour: the outputs are
 * compared byte for byte with the verbatim legacy implementation ({@see LegacyBinlogSchemaFilter},
 * {@see LegacyBinlogBoundaries}).
 */
final class BinlogLinearTimeTest extends TestCase
{
    /** Generous CI bound for 100k events (the quadratic 1.40.0 cursor needs minutes). */
    private const GUARD_SECONDS = 10.0;

    private string $dir;

    private int $n = 0;

    protected function setUp(): void
    {
        $this->dir = EngineFixtures::tempDir('sbb-linear-');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    /**
     * @return iterable<string, array{0: Closure(self): array{0: list<string>, 1: Closure(bool): (BinlogBoundaries|LegacyBinlogBoundaries|null), 2: string, 3: ?DateTimeImmutable}}>
     */
    public static function fixtures(): iterable
    {
        $raw  = self::rawBoundaries(...);
        $none = static fn (): Closure => static fn (bool $legacy): null => null;

        yield 'one log, every event kind' => [static function (self $t) use ($raw): array {
            [$paths, $stream] = BinlogStreamGenerator::write($t->dir, 'one', [240]);

            return [[$stream], $raw($paths, null), BinlogSchemaFilter::FILTER, null];
        }];
        yield 'rollover across three logs' => [static function (self $t) use ($raw): array {
            [$paths, $stream] = BinlogStreamGenerator::write($t->dir, 'roll', [61, 1, 37]);

            return [[$stream], $raw($paths, null), BinlogSchemaFilter::FILTER, null];
        }];
        yield 'seek to the start position' => [static function (self $t) use ($raw): array {
            [$paths, $stream] = BinlogStreamGenerator::write($t->dir, 'seek', [90, 20], 33);

            return [[$stream], $raw($paths, BinlogStreamGenerator::start(34)), BinlogSchemaFilter::FILTER, null];
        }];
        yield 'seek to a position that is not the start' => [static function (self $t) use ($raw): array {
            [$paths, $stream] = BinlogStreamGenerator::write($t->dir, 'seek-bad', [90], 33);

            return [[$stream], $raw($paths, BinlogStreamGenerator::start(35)), BinlogSchemaFilter::FILTER, null];
        }];
        yield 'seek to a position that is no event start' => [static function (self $t) use ($raw): array {
            [$paths, $stream] = BinlogStreamGenerator::write($t->dir, 'seek-none', [90], 33);

            return [[$t->edit($stream, '# at ' . BinlogStreamGenerator::start(34) . "\n", "# at 999999\n")], $raw($paths, 999999), BinlogSchemaFilter::FILTER, null];
        }];
        yield 'a missing position' => [static function (self $t) use ($raw): array {
            [$paths, $stream] = BinlogStreamGenerator::write($t->dir, 'missing', [60]);

            return [[$t->edit($stream, '# at ' . BinlogStreamGenerator::start(20) . "\n", '')], $raw($paths, null), BinlogSchemaFilter::FILTER, null];
        }];
        yield 'a duplicate position' => [static function (self $t) use ($raw): array {
            [$paths, $stream] = BinlogStreamGenerator::write($t->dir, 'dup', [60]);
            $at               = '# at ' . BinlogStreamGenerator::start(20) . "\n";

            return [[$t->edit($stream, $at, $at . $at)], $raw($paths, null), BinlogSchemaFilter::FILTER, null];
        }];
        yield 'a position of the next log before the rollover' => [static function (self $t) use ($raw): array {
            [$paths, $stream] = BinlogStreamGenerator::write($t->dir, 'early', [30, 30]);

            return [[$t->edit($stream, "# End of log file\nROLLBACK", "# at 4\n# End of log file\nROLLBACK")], $raw($paths, null), BinlogSchemaFilter::FILTER, null];
        }];
        yield 'the format description labelled with a later start' => [static function (self $t) use ($raw): array {
            [$paths, $stream] = BinlogStreamGenerator::write($t->dir, 'fde', [30, 30]);

            return [[$t->edit($stream, "# at 4\n", '# at ' . BinlogStreamGenerator::start(30) . "\n")], $raw($paths, null), BinlogSchemaFilter::FILTER, null];
        }];
        yield 'the format description labelled with no start' => [static function (self $t) use ($raw): array {
            [$paths, $stream] = BinlogStreamGenerator::write($t->dir, 'fde-bad', [30]);

            return [[$t->edit($stream, "# at 4\n", "# at 5\n")], $raw($paths, null), BinlogSchemaFilter::FILTER, null];
        }];
        yield 'a log that is not decoded' => [static function (self $t) use ($raw): array {
            [$paths]  = BinlogStreamGenerator::write($t->dir, 'two', [30, 30]);
            [, $only] = BinlogStreamGenerator::write($t->dir, 'only', [30]);

            return [[$only], $raw($paths, null), BinlogSchemaFilter::FILTER, null];
        }];
        yield 'a boundary inside a string literal' => [static function (self $t) use ($raw): array {
            [$paths, $stream] = BinlogStreamGenerator::write($t->dir, 'literal', [60]);

            return [[$t->edit($stream, "ALTER TABLE t COMMENT='first\n", "ALTER TABLE t COMMENT='first\n# at " . BinlogStreamGenerator::start(9) . "\n")], $raw($paths, null), BinlogSchemaFilter::FILTER, null];
        }];
        yield 'cut by --until' => [static function (self $t) use ($raw): array {
            [$paths, $stream] = BinlogStreamGenerator::write($t->dir, 'cut', [300]);

            return [[$stream], $raw($paths, null), BinlogSchemaFilter::FILTER, new DateTimeImmutable('2026-11-01T00:00:17+00:00')];
        }];
        yield 'check mode without boundaries' => [static function (self $t) use ($none): array {
            [, $stream] = BinlogStreamGenerator::write($t->dir, 'check', [120, 40]);

            return [[$stream], $none(), BinlogSchemaFilter::CHECK, null];
        }];
        yield 'positions without header pile up' => [static function (self $t) use ($none): array {
            [, $stream] = BinlogStreamGenerator::write($t->dir, 'headless', [40]);
            $bare       = '';
            for ($i = 0; $i < 2000; ++$i) {
                $bare .= '# at ' . (90000 + $i) . "\n";
            }

            return [[$t->edit($stream, "# End of log file\n", $bare . "# End of log file\n"), $t->edit($stream, "DELIMITER /*!*/;\n", "DELIMITER /*!*/;\n" . $bare)], $none(), BinlogSchemaFilter::FILTER, null];
        }];
        yield 'a long multi-line event' => [static function (self $t) use ($raw): array {
            [$paths, $stream] = BinlogStreamGenerator::write($t->dir, 'long', [30]);
            $at               = BinlogStreamGenerator::start(12);
            $long             = BinlogStreamGenerator::longQuery($at, $at + BinlogStreamGenerator::EVENT_SIZE, 20000);

            return [[$t->replaceEvent($stream, 12, $long)], $raw($paths, null), BinlogSchemaFilter::FILTER, null];
        }];
        yield 'recorded boundaries of a filtered capture' => [static function (self $t): array {
            [$paths, $stream] = BinlogStreamGenerator::write($t->dir, 'rec', [80, 20]);
            $filtered         = $t->dir . '/rec.filtered';
            BinlogSchemaFilter::run([$stream], $filtered, 'app', BinlogSchemaFilter::FILTER, null, BinlogBoundaries::fromRawFiles($paths, null));
            $sequences = [BinlogBoundaries::recordFrom($filtered), BinlogBoundaries::recordFrom($filtered)];

            return [[$filtered, $t->edit($filtered, "COMMIT/*!*/;\n", "COMMIT/*!*/;\n# at 3\n")], static fn (bool $legacy): BinlogBoundaries|LegacyBinlogBoundaries => $legacy ? LegacyBinlogBoundaries::recorded($sequences) : BinlogBoundaries::recorded($sequences), BinlogSchemaFilter::CHECK, null];
        }];
    }

    /**
     * @param list<string> $paths
     *
     * @return Closure(bool): (BinlogBoundaries|LegacyBinlogBoundaries)
     */
    private static function rawBoundaries(array $paths, ?int $start): Closure
    {
        $files = array_values(array_map(BinlogBoundaries::index(...), $paths));

        return static fn (bool $legacy): BinlogBoundaries|LegacyBinlogBoundaries => $legacy
            ? LegacyBinlogBoundaries::raw($files, $start)
            : BinlogBoundaries::fromRawFiles($paths, $start);
    }

    /**
     * @param Closure(self): array{0: list<string>, 1: Closure(bool): (BinlogBoundaries|LegacyBinlogBoundaries|null), 2: string, 3: ?DateTimeImmutable} $fixture
     */
    #[DataProvider('fixtures')]
    public function testTheOutputIsByteIdenticalToTheLegacyFilter(Closure $fixture): void
    {
        [$inputs, $boundaries, $mode, $until] = $fixture($this);

        $legacyBoundaries  = $boundaries(true);
        $currentBoundaries = $boundaries(false);
        self::assertTrue($legacyBoundaries === null || $legacyBoundaries instanceof LegacyBinlogBoundaries);
        self::assertTrue($currentBoundaries === null || $currentBoundaries instanceof BinlogBoundaries);
        $legacy  = LegacyBinlogSchemaFilter::run($inputs, $this->dir . '/legacy.out', 'app', $mode, $until, $legacyBoundaries);
        $current = BinlogSchemaFilter::run($inputs, $this->dir . '/current.out', 'app', $mode, $until, $currentBoundaries);

        self::assertSame((string) file_get_contents($this->dir . '/legacy.out'), (string) file_get_contents($this->dir . '/current.out'));
        self::assertEquals($legacy, $current);
    }

    /**
     * Anchors the legacy reference itself: the 1.41.0 output of a representative capture.
     */
    public function testTheGoldenOutputOfARepresentativeCapture(): void
    {
        [$paths, $stream] = BinlogStreamGenerator::write($this->dir, 'golden', [120, 45]);
        $result           = BinlogSchemaFilter::run([$stream], $this->dir . '/golden.out', 'app', BinlogSchemaFilter::FILTER, null, BinlogBoundaries::fromRawFiles($paths, null));

        self::assertSame('ebe5f5e689aaca92ec239568abf9893c99fab64bbf25b47872b089e12a5f1c26', hash('sha256', (string) file_get_contents($this->dir . '/golden.out')));
        self::assertSame('[112,27,[],0,"2026-11-01T00:00:00+00:00","2026-11-01T00:00:16+00:00",false]', $this->describe($result));
    }

    /**
     * Every call sequence (valid streams with random corruptions) gets the same answers from both cursors.
     */
    public function testTheRawCursorAnswersLikeTheLegacyCursor(): void
    {
        [$paths] = BinlogStreamGenerator::write($this->dir, 'cursor', [25, 1, 12]);
        $files   = array_map(BinlogBoundaries::index(...), $paths);
        $setups  = [
            'three logs'       => [$paths, $files, null],
            'seek'             => [$paths, $files, BinlogStreamGenerator::start(9)],
            'seek to no start' => [$paths, $files, 77],
            'no log'           => [[], [], null],
            // Never produced by index() (starts strictly increase), injected to pin "first event wins".
            'duplicate starts'   => [$paths, [[[4, 127], [127, 167], [127, 207], [207, 247]], $files[1]], 127],
            'duplicate, no seek' => [$paths, [[[4, 127], [127, 167], [127, 207], [207, 247]], $files[1]], null],
        ];

        foreach ($setups as $name => [$logs, $events, $start]) {
            for ($seed = 1; $seed <= 60; ++$seed) {
                mt_srand($seed);
                $legacy  = LegacyBinlogBoundaries::raw($events, $start);
                $current = BinlogBoundaries::fromRawFiles($logs, $start);
                (new ReflectionProperty(BinlogBoundaries::class, 'files'))->setValue($current, $events);
                foreach ($this->calls($events, $start) as $step => $call) {
                    self::assertSame($this->call($legacy, $call), $this->call($current, $call), sprintf('%s, seed %d, step %d: %s', $name, $seed, $step, json_encode($call, JSON_THROW_ON_ERROR)));
                }
            }
        }
    }

    public function testAMissingFilteredEventsFileHasNoRecordedBoundaries(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The filtered events are not readable.');

        BinlogBoundaries::recordFrom($this->dir . '/missing');
    }

    public function testOneHundredThousandEventsStayWithinTheGuard(): void
    {
        [$paths, $stream] = BinlogStreamGenerator::write($this->dir, 'guard', [100000]);

        $seconds = $this->timed($paths, $stream);

        self::assertLessThan(self::GUARD_SECONDS, $seconds, sprintf('100k events took %.2f s', $seconds));
    }

    /**
     * 1.43 (ZJJ-17): eight times the events, compared by the fastest of seven interleaved runs. Linear is about 8,
     * quadratic about 64; the bound (24) leaves room for a slow runner (forward PHP jobs measured 3.1 per doubling,
     * 30 over eight times) without letting a quadratic cursor through. Noise only ever adds time: the minimum is the
     * stable measure, a median of five runs over twice the events was not.
     */
    public function testEightTimesTheEventsStayWellBelowQuadraticTime(): void
    {
        [$smallPaths, $small] = BinlogStreamGenerator::write($this->dir, 'small', [6000]);
        [$largePaths, $large] = BinlogStreamGenerator::write($this->dir, 'large', [48000]);

        // One warm-up run each (opcache, allocator, page cache), then interleaved runs (a slow phase of the runner
        // hits both sizes alike).
        $this->timed($smallPaths, $small);
        $this->timed($largePaths, $large);
        $smallSeconds = $largeSeconds = INF;
        for ($run = 0; $run < 7; ++$run) {
            $smallSeconds = min($smallSeconds, $this->timed($smallPaths, $small));
            $largeSeconds = min($largeSeconds, $this->timed($largePaths, $large));
        }

        self::assertLessThan(24.0, $largeSeconds / max($smallSeconds, 0.001), sprintf('6k events: %.3f s, 48k events: %.3f s', $smallSeconds, $largeSeconds));
    }

    public function testALongMultiLineEventAndPilesOfHeaderlessPositionsStayLinear(): void
    {
        [$paths, $stream] = BinlogStreamGenerator::write($this->dir, 'huge', [30]);
        $at               = BinlogStreamGenerator::start(12);
        $long             = $this->replaceEvent($stream, 12, BinlogStreamGenerator::longQuery($at, $at + BinlogStreamGenerator::EVENT_SIZE, 300000));
        $bare             = '';
        for ($i = 0; $i < 100000; ++$i) {
            $bare .= '# at ' . (90000 + $i) . "\n";
        }
        $headless = $this->edit($stream, "# End of log file\n", $bare . "# End of log file\n");

        $start   = hrtime(true);
        $result  = BinlogSchemaFilter::run([$long], $this->dir . '/long.out', 'app', BinlogSchemaFilter::FILTER, null, BinlogBoundaries::fromRawFiles($paths, null));
        $piled   = BinlogSchemaFilter::run([$headless], $this->dir . '/piled.out', 'app', BinlogSchemaFilter::FILTER);
        $seconds = (hrtime(true) - $start) / 1e9;

        self::assertLessThan(self::GUARD_SECONDS, $seconds, sprintf('took %.2f s', $seconds));
        self::assertTrue($result->isClean(), implode('; ', $result->problems));
        self::assertStringContainsString(str_repeat("line of a long note\n", 3), (string) file_get_contents($this->dir . '/long.out'));
        self::assertTrue($piled->isClean(), implode('; ', $piled->problems));
        self::assertStringEndsWith($bare . "# End of log file\nSET @@SESSION.GTID_NEXT= 'AUTOMATIC' /* added by mysqlbinlog */ /*!*/;\nDELIMITER ;\n", (string) file_get_contents($this->dir . '/piled.out'));
    }

    /**
     * @param list<string> $paths
     */
    private function timed(array $paths, string $stream): float
    {
        $out     = $this->dir . '/timed' . ++$this->n;
        $start   = hrtime(true);
        $result  = BinlogSchemaFilter::run([$stream], $out, 'app', BinlogSchemaFilter::FILTER, null, BinlogBoundaries::fromRawFiles($paths, null));
        $seconds = (hrtime(true) - $start) / 1e9;
        self::assertTrue($result->isClean(), implode('; ', $result->problems));

        return $seconds;
    }

    /**
     * A copy of a decoded stream with every $search replaced.
     */
    private function edit(string $stream, string $search, string $replace): string
    {
        $path = $this->dir . '/edited' . ++$this->n;
        file_put_contents($path, str_replace($search, $replace, (string) file_get_contents($stream)));

        return $path;
    }

    /**
     * A copy of a generated stream whose $k-th event is $event.
     */
    private function replaceEvent(string $stream, int $k, string $event): string
    {
        $content = (string) file_get_contents($stream);
        $from    = (int) strpos($content, '# at ' . BinlogStreamGenerator::start($k) . "\n");
        $to      = (int) strpos($content, '# at ' . BinlogStreamGenerator::start($k + 1) . "\n");
        $path    = $this->dir . '/replaced' . ++$this->n;
        file_put_contents($path, substr($content, 0, $from) . $event . substr($content, $to));

        return $path;
    }

    private function describe(BinlogFilterResult $result): string
    {
        return json_encode([$result->keptEvents, $result->droppedEvents, $result->problems, $result->problemCount, $result->firstEventAt?->format(DATE_ATOM), $result->lastEventAt?->format(DATE_ATOM), $result->cut], JSON_THROW_ON_ERROR);
    }

    /**
     * The calls a filter makes for a valid decoded stream of $files (from $start), randomly corrupted.
     *
     * @param list<list<array{0: int, 1: int}>> $files
     *
     * @return list<array{0: string, 1?: int, 2?: bool}>
     */
    private function calls(array $files, ?int $start): array
    {
        $valid = [];
        foreach ($files as $f => $events) {
            $valid[] = ['at', $events[mt_rand(0, count($events) - 1)][0]];
            $valid[] = ['header', $events[0][1], true];
            $from    = 1;
            if ($f === 0 && $start !== null) {
                foreach ($events as $i => [$s]) {
                    if ($s === $start) {
                        $from = $i;
                        break;
                    }
                }
            }
            for ($i = $from, $count = count($events); $i < $count; ++$i) {
                $valid[] = ['at', $events[$i][0]];
                $valid[] = ['header', $events[$i][1], false];
            }
            $valid[] = ['end'];
        }
        $valid[] = ['complete'];

        $all = [77, 999999];
        foreach ($files as $events) {
            foreach ($events as [$s, $e]) {
                $all[] = $s;
                $all[] = $e;
            }
        }
        $calls = [];
        foreach ($valid as $call) {
            $roll = mt_rand(1, 100);
            if ($roll <= 4) {
                continue;
            }
            if ($roll <= 12) {
                $pick    = $all[mt_rand(0, count($all) - 1)];
                $calls[] = match (mt_rand(0, 3)) {
                    0       => ['at', $pick],
                    1       => ['header', $pick, mt_rand(0, 1) === 1],
                    2       => ['end'],
                    default => ['at', $start ?? $pick],
                };
            }
            $calls[] = $call;
            if ($roll >= 97) {
                $calls[] = $call;
            }
        }

        return $calls;
    }

    /**
     * @param array{0: string, 1?: int, 2?: bool} $call
     */
    private function call(BinlogBoundaries|LegacyBinlogBoundaries $cursor, array $call): ?string
    {
        return match ($call[0]) {
            'at'     => $cursor->at($call[1] ?? 0),
            'header' => $cursor->header($call[1] ?? 0, $call[2] ?? false),
            'end'    => $cursor->end(),
            default  => $cursor->complete(),
        };
    }
}
