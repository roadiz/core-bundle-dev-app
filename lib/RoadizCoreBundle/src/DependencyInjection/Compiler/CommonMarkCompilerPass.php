<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

class CommonMarkCompilerPass implements CompilerPassInterface
{
    /**
     * Markdown environment => extension tag. The raw HTML variants use the extensions of their base converter.
     */
    private const array ENVIRONMENT_TAGS = [
        'text_converter' => 'text_converter',
        'text_extra_converter' => 'text_extra_converter',
        'line_converter' => 'line_converter',
        'text_html_converter' => 'text_converter',
        'text_extra_html_converter' => 'text_extra_converter',
    ];

    #[\Override]
    public function process(ContainerBuilder $container): void
    {
        foreach (self::ENVIRONMENT_TAGS as $environment => $tag) {
            $environmentId = 'roadiz_core.markdown.environments.'.$environment;
            if (!$container->has($environmentId)) {
                continue;
            }
            $definition = $container->findDefinition($environmentId);
            foreach (array_keys($container->findTaggedServiceIds('roadiz_core.markdown.'.$tag.'.extension')) as $id) {
                $definition->addMethodCall('addExtension', [new Reference($id)]);
            }
        }
    }
}
