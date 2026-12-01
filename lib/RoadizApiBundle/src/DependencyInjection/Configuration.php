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
                    ->end()
                ->end()
            ->end();

        return $builder;
    }
}
