<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\DependencyInjection;

use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

final class Configuration implements ConfigurationInterface
{
    /**
     * An origin as browsers send it: lowercase scheme and host, optional port, nothing else.
     * Plain HTTP only for loopback hosts (local development).
     */
    private const string ORIGIN_PATTERN = '#^(?:https://[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?|http://(?:localhost|127\.0\.0\.1|\[::1\]))(?::[1-9][0-9]{0,4})?$#D';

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
                        ->integerNode('preferences_max_size')
                            ->defaultValue(65536)
                            ->min(1)
                            ->info('Maximum size, in bytes, of the JSON preferences of a user (/api/admin/me/preferences): beyond, 422.')
                        ->end()
                        ->arrayNode('cors_allow_origins')
                            ->info(<<<EOT
Exact origins (e.g. https://admin.example.com) of browser applications allowed to call
/api/admin/* and /api/cli/* from another origin (requires nelmio/cors-bundle). HTTPS only,
except http://localhost, http://127.0.0.1 and http://[::1]. Empty by default: the project CORS
configuration applies unchanged. Static value, like "enabled".
EOT)
                            ->scalarPrototype()
                                ->validate()
                                    ->ifTrue(fn (mixed $origin) => !\is_string($origin) || 1 !== preg_match(self::ORIGIN_PATTERN, $origin))
                                    ->thenInvalid('%s is not an allowed CORS origin: expected a lowercase https://host[:port], or http:// for localhost, 127.0.0.1 or [::1].')
                                ->end()
                            ->end()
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
