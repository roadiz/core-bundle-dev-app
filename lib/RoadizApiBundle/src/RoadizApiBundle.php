<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle;

use RZ\Roadiz\ApiBundle\DependencyInjection\Compiler\AdminFirewallGuardPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Bundle\Bundle;

final class RoadizApiBundle extends Bundle
{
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
    }
}
