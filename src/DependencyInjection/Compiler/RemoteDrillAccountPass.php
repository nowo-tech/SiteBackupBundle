<?php

declare(strict_types=1);

namespace Nowo\SiteBackupBundle\DependencyInjection\Compiler;

use Nowo\SiteBackupBundle\Drill\Remote\ArchivePasswordEscrowInterface;
use Nowo\SiteBackupBundle\Drill\Remote\ConfiguredRemoteDrillSourceResolver;
use Nowo\SiteBackupBundle\Drill\Remote\DenyAllDrillApprovalGate;
use Nowo\SiteBackupBundle\Drill\Remote\DrillApprovalGateInterface;
use Nowo\SiteBackupBundle\Drill\Remote\NoArchivePasswordEscrow;
use Nowo\SiteBackupBundle\Drill\Remote\RemoteDrillSourceResolverInterface;
use Nowo\SiteBackupBundle\Drill\Remote\RemoteRestoreDrill;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Owner decision 2026-12-01: remote restore drills always run on `backup.drill.database_url`, never on the live
 * account (1.41+). A host that sets up the remote drill — `backup.drill.remote.prefix`, or its own resolver, approval
 * gate or escrow aliased to the ports — without a drill account fails at container build. An env placeholder counts
 * as set here; its resolved value is checked again at run time ({@see RemoteRestoreDrill::ACCOUNT_REQUIRED}).
 */
final class RemoteDrillAccountPass implements CompilerPassInterface
{
    public const ACCOUNT_PARAMETER = 'nowo_site_backup.drill.account_configured';

    public const PREFIX_PARAMETER = 'nowo_site_backup.drill.remote_prefix';

    /** @var array<class-string, class-string> port => bundle default */
    private const PORTS = [
        RemoteDrillSourceResolverInterface::class => ConfiguredRemoteDrillSourceResolver::class,
        DrillApprovalGateInterface::class         => DenyAllDrillApprovalGate::class,
        ArchivePasswordEscrowInterface::class     => NoArchivePasswordEscrow::class,
    ];

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasParameter(self::ACCOUNT_PARAMETER) || $container->getParameter(self::ACCOUNT_PARAMETER) === true) {
            return;
        }

        $configured = $container->getParameter(self::PREFIX_PARAMETER) !== '';
        foreach (self::PORTS as $port => $default) {
            $configured = $configured || ($container->hasAlias($port) && (string) $container->getAlias($port) !== $default);
        }
        if ($configured) {
            throw new InvalidConfigurationException('Remote restore drills always run on backup.drill.database_url (an account granted only on the drill schemas), never on the live account: set it, or remove backup.drill.remote.prefix and the remote drill port aliases.');
        }
    }
}
