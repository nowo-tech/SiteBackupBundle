<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Unit\Engine;

use PHPUnit\Framework\TestCase;

use function array_shift;
use function fopen;
use function in_array;
use function is_resource;
use function is_string;
use function stream_context_create;
use function stream_context_get_options;
use function stream_get_wrappers;
use function stream_wrapper_register;

/**
 * A stream that gives its pieces one per read (an empty piece = an empty read) and then stays silent for ever or, with
 * $ends, ends. Or a stream whose reads fail.
 */
final class SilentReadStream
{
    /** @var resource|null */
    public $context;

    /** @var list<string> */
    private array $data = [];

    private bool $ends = false;

    private bool $fails = false;

    /**
     * @param list<string>|string $pieces
     *
     * @return resource
     */
    public static function open(string|array $pieces, bool $fails = false, bool $ends = false)
    {
        if (!in_array('sbbsilent', stream_get_wrappers(), true)) {
            stream_wrapper_register('sbbsilent', self::class);
        }
        // The settings travel in the stream context: no static state.
        $context = stream_context_create(['sbbsilent' => ['pieces' => (array) $pieces, 'fails' => $fails, 'ends' => $ends]]);
        $stream  = fopen('sbbsilent://x', 'r', false, $context);
        TestCase::assertIsResource($stream);

        return $stream;
    }

    public function stream_open(): bool
    {
        if (!is_resource($this->context)) {
            return false;
        }
        $options    = stream_context_get_options($this->context)['sbbsilent'] ?? [];
        $this->data = [];
        foreach ((array) ($options['pieces'] ?? []) as $piece) {
            if (is_string($piece)) {
                $this->data[] = $piece;
            }
        }
        $this->fails = ($options['fails'] ?? false) === true;
        $this->ends  = ($options['ends'] ?? false) === true;

        return true;
    }

    public function stream_read(): string|false
    {
        if ($this->fails) {
            return false;
        }

        return array_shift($this->data) ?? '';
    }

    public function stream_eof(): bool
    {
        return $this->ends && $this->data === [];
    }

    /**
     * @return array<int|string, int>
     */
    public function stream_stat(): array
    {
        return [];
    }

    public function stream_set_option(): bool
    {
        return false;
    }
}
