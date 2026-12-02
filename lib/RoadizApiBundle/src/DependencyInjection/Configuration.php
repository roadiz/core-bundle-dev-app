<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\DependencyInjection;

use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

final class Configuration implements ConfigurationInterface
{
    #[\Override]
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $builder = new TreeBuilder('roadiz_api');
        $builder->getRootNode()
            ->addDefaultsIfNotSet()
            ->children()
                ->arrayNode('admin')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')
                            ->defaultFalse()
                            ->info(<<<EOT
Enable the administration surface (/api/admin/*, /api/cli/*). Static value: it is read
when the container is built, environment variables are not supported.
EOT)
                        ->end()
                        ->integerNode('token_default_lifetime')
                            ->defaultValue(30)
                            ->min(1)
                            ->info('Lifetime of a personal API token, in days, when none is requested.')
                        ->end()
                        ->integerNode('token_max_lifetime')
                            ->defaultValue(90)
                            ->min(1)
                            ->info('Maximum lifetime of a personal API token, in days.')
                        ->end()
                        ->integerNode('tree_max_nodes')
                            ->defaultValue(1000)
                            ->min(1)
                            ->info('Maximum number of items of a tree response (/api/admin/tree, /api/admin/nodes/{id}/tree, /api/admin/nodes/{id}/children, /api/admin/nodes/{id}/export, folder and tag trees, /api/admin/tags/{id}/export, /api/admin/folders/{id}/export with its documents): beyond, 422.')
                        ->end()
                    ->end()
                    ->validate()
                        ->ifTrue(fn (array $admin) => $admin['token_default_lifetime'] > $admin['token_max_lifetime'])
                        ->thenInvalid('roadiz_api.admin.token_default_lifetime cannot exceed token_max_lifetime.')
                    ->end()
                ->end()
            ->end();

        return $builder;
    }
}
