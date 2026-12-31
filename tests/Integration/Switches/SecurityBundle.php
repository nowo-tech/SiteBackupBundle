<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Integration\Switches;

use Symfony\Component\HttpKernel\Bundle\Bundle;

/**
 * Stands for SecurityBundle, which the test suite does not install: only its name is read.
 */
final class SecurityBundle extends Bundle
{
}
