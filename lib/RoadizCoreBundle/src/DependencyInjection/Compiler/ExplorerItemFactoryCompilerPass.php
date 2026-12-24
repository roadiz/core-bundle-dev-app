<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\DependencyInjection\Compiler;

use RZ\Roadiz\CoreBundle\Explorer\EntityExplorerItemFactory;
use RZ\Roadiz\CoreBundle\Explorer\ExplorerItemFactoryInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Default factory, whatever the order of the bundles: the one of RoadizRozierBundle or of the project comes first.
 */
final class ExplorerItemFactoryCompilerPass implements CompilerPassInterface
{
    #[\Override]
    public function process(ContainerBuilder $container): void
    {
        if (!$container->has(ExplorerItemFactoryInterface::class)) {
            $container->setAlias(ExplorerItemFactoryInterface::class, EntityExplorerItemFactory::class);
        }
    }
}
