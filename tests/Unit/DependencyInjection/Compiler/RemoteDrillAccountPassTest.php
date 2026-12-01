<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\Tests\Unit\DependencyInjection\Compiler;

use Nowo\SiteBackupBundle\DependencyInjection\Compiler\RemoteDrillAccountPass;
use Nowo\SiteBackupBundle\DependencyInjection\SiteBackupExtension;
use Nowo\SiteBackupBundle\Drill\Remote\ArchivePasswordEscrowInterface;
use Nowo\SiteBackupBundle\Drill\Remote\DrillApprovalGateInterface;
use Nowo\SiteBackupBundle\Drill\Remote\RemoteDrillSourceResolverInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Owner decision 2026-12-01: a remote drill set up without `backup.drill.database_url` fails at container build.
 */
final class RemoteDrillAccountPassTest extends TestCase
{
    public function testNothingToCheckWithoutTheBundleOrWithADrillAccount(): void
    {
        (new RemoteDrillAccountPass())->process(new ContainerBuilder());
        (new RemoteDrillAccountPass())->process($this->container(['drill' => ['database_url' => '%env(default::BACKUP_DRILL_DATABASE_URL)%', 'remote' => ['prefix' => 'backups/']]]));
        // Default ports and no prefix: the remote drill is not set up, the bundle builds without a drill account.
        (new RemoteDrillAccountPass())->process($this->container([]));
        $this->addToAssertionCount(3);
    }

    public function testAPrefixWithoutADrillAccountFails(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('backup.drill.database_url');
        (new RemoteDrillAccountPass())->process($this->container(['drill' => ['database_url' => '  ', 'remote' => ['prefix' => 'backups/']]]));
    }

    public function testHostPortsWithoutADrillAccountFail(): void
    {
        foreach ([RemoteDrillSourceResolverInterface::class, DrillApprovalGateInterface::class, ArchivePasswordEscrowInterface::class] as $port) {
            $container = $this->container([]);
            $container->setAlias($port, 'app.host_port');
            try {
                (new RemoteDrillAccountPass())->process($container);
                self::fail('Expected InvalidConfigurationException for ' . $port);
            } catch (InvalidConfigurationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * @param array<string, mixed> $backup
     */
    private function container(array $backup): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', '/tmp/sbb-pass');
        (new SiteBackupExtension())->load([['security' => ['allow_unauthenticated' => true], 'backup' => $backup]], $container);

        return $container;
    }
}
