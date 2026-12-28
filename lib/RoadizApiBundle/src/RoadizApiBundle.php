<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle;

use RZ\Roadiz\ApiBundle\DependencyInjection\Compiler\AdminDocumentationPass;
use RZ\Roadiz\ApiBundle\DependencyInjection\Compiler\AdminFirewallGuardPass;
use RZ\Roadiz\ApiBundle\DependencyInjection\Compiler\AdminJsonLdContextPass;
use RZ\Roadiz\ApiBundle\DependencyInjection\Compiler\AdminListingPass;
use RZ\Roadiz\ApiBundle\DependencyInjection\Compiler\DoctrineMigrationCompilerPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Bundle\Bundle;

final class RoadizApiBundle extends Bundle
{
    /**
     * Version of the administration API contract, exposed by `GET /api/admin/me` (semantic
     * versioning: 0.x while the contract may still change).
     */
    public const string API_VERSION = '0.37.0';

    #[\Override]
    public function getPath(): string
    {
        return \dirname(__DIR__);
    }

    #[\Override]
    public function build(ContainerBuilder $container): void
    {
        parent::build($container);
        $container->addCompilerPass(new AdminFirewallGuardPass());
        $container->addCompilerPass(new AdminListingPass());
        $container->addCompilerPass(new AdminDocumentationPass());
        $container->addCompilerPass(new AdminJsonLdContextPass());
        $container->addCompilerPass(new DoctrineMigrationCompilerPass());
    }
}
