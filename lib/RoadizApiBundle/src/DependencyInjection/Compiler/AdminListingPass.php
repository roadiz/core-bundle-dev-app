<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\DependencyInjection\Compiler;

use RZ\Roadiz\ApiBundle\Admin\Listing\AdminListingInterface;
use RZ\Roadiz\ApiBundle\Admin\Listing\AdminListingRegistry;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\ServiceLocatorTagPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Indexes the AdminListingInterface services by (resource class, operation) into
 * AdminListingRegistry. Two listings with the same pair make the container fail to compile.
 *
 * @internal
 */
final class AdminListingPass implements CompilerPassInterface
{
    #[\Override]
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(AdminListingRegistry::class)) {
            return;
        }

        $listings = [];
        foreach (array_keys($container->findTaggedServiceIds(AdminListingInterface::class)) as $id) {
            $definition = $container->getDefinition($id);
            if ($definition->isAbstract()) {
                continue;
            }
            $class = $container->getParameterBag()->resolveValue($definition->getClass() ?? $id);
            if (!\is_string($class) || !is_a($class, AdminListingInterface::class, true)) {
                throw new LogicException(\sprintf('Service "%s" is tagged %s but does not implement it.', $id, AdminListingInterface::class));
            }
            $key = AdminListingRegistry::key($class::getResourceClass(), $class::getOperation());
            if (isset($listings[$key])) {
                throw new LogicException(\sprintf('Admin listings "%s" and "%s" both list "%s": a (resource class, operation) pair is unique.', (string) $listings[$key], $id, $key));
            }
            $listings[$key] = new Reference($id);
        }

        $container->getDefinition(AdminListingRegistry::class)
            ->setArgument('$listings', ServiceLocatorTagPass::register($container, $listings));
    }
}
