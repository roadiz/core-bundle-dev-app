<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\DependencyInjection\Compiler;

use RZ\Roadiz\ApiBundle\Admin\Metadata\PublicResourceNameCollectionFactory;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Keeps admin-only resources out of the public JSON-LD contexts: API Platform's context action
 * and the entrypoint context of its context builder get PublicResourceNameCollectionFactory
 * instead of the full resource name collection. In the context builder, this collection only
 * feeds getEntrypointContext().
 *
 * @internal
 */
final class AdminJsonLdContextPass implements CompilerPassInterface
{
    /** Service id => position of its resource name collection factory argument. */
    private const array SERVICES = [
        'api_platform.jsonld.action.context' => 1,
        'api_platform.jsonld.context_builder' => 0,
    ];

    #[\Override]
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(PublicResourceNameCollectionFactory::class)) {
            return;
        }
        foreach (self::SERVICES as $id => $index) {
            if ($container->hasDefinition($id)) {
                $container->getDefinition($id)->replaceArgument($index, new Reference(PublicResourceNameCollectionFactory::class));
            }
        }
    }
}
