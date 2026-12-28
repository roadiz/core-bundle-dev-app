<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\DependencyInjection\Compiler;

use RZ\Roadiz\ApiBundle\DependencyInjection\RoadizApiExtension;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Registers the migrations after the project ones, as the other Roadiz bundles do: without --namespace,
 * `doctrine:migrations:diff` and `generate` write in the first registered directory.
 *
 * @internal
 */
final class DoctrineMigrationCompilerPass implements CompilerPassInterface
{
    #[\Override]
    public function process(ContainerBuilder $container): void
    {
        if ($container->hasDefinition('doctrine.migrations.configuration')) {
            $container->getDefinition('doctrine.migrations.configuration')->addMethodCall(
                'addMigrationsDirectory',
                [RoadizApiExtension::MIGRATIONS_NAMESPACE, \dirname(__DIR__, 3).'/migrations'],
            );
        }
    }
}
