<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\DependencyInjection\Compiler;

use RZ\Roadiz\ApiBundle\Admin\Metadata\AdminDocumentationResourceMetadataCollectionFactory;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Registers the OpenAPI factory of the administration documentation: API Platform's own one, before the project's
 * decorators (they describe the public API), reading the admin operations only.
 *
 * @internal
 */
final class AdminDocumentationPass implements CompilerPassInterface
{
    public const string FACTORY = 'roadiz_api.admin.openapi_factory';

    #[\Override]
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition('api_platform.openapi.factory')) {
            return;
        }
        $definition = clone $container->getDefinition('api_platform.openapi.factory');
        $definition->replaceArgument(1, new Reference(AdminDocumentationResourceMetadataCollectionFactory::class));
        $container->setDefinition(self::FACTORY, $definition);
    }
}
