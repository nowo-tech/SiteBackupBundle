<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Unit\Retention;

use RuntimeException;

/**
 * The host's hold state of {@see RetentionSuspensionTest}, read on every ask: "hold", "lifted" or "throw".
 */
final class HoldState
{
    public int $asks = 0;

    public function __construct(public string $answer)
    {
    }

    public function ask(): bool
    {
        ++$this->asks;
        if ($this->answer === 'throw') {
            throw new RuntimeException('down');
        }

        return $this->answer === 'hold';
    }
}
