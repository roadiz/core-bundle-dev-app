<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\DependencyInjection;

use RZ\Roadiz\ApiBundle\Token\AuthorizationRequest;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

/**
 * @internal
 */
final class Configuration implements ConfigurationInterface
{
    /**
     * An origin as browsers send it: lowercase scheme and host, optional port, nothing else.
     * Plain HTTP only for loopback hosts (local development).
     */
    private const string ORIGIN = '(?:https://[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?|http://(?:localhost|127\.0\.0\.1|\[::1\]))(?::[1-9][0-9]{0,4})?';
    private const string ORIGIN_PATTERN = '#^'.self::ORIGIN.'$#D';
    /**
     * An allowed origin followed by an absolute path: no query, fragment nor user info.
     */
    private const string WEB_REDIRECT_URI_PATTERN = '#^('.self::ORIGIN.')/[A-Za-z0-9._~!$&\'()*+,;=:@%/-]*$#D';
    private const string INVALID_ADMINISTRATION_ROLE = '%s is not an administration role: expected a ROLE_* name other than ROLE_USER and ROLE_BACKEND_USER.';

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
                        ->integerNode('token_retention_days')
                            ->defaultValue(90)
                            ->min(1)
                            ->info('Personal API tokens expired or revoked for longer than this number of days are deleted by api:tokens:purge.')
                        ->end()
                        ->integerNode('tree_max_nodes')
                            ->defaultValue(1000)
                            ->min(1)
                            ->info('Maximum number of items of a tree response (/api/admin/tree, /api/admin/nodes/{id}/tree, /api/admin/nodes/{id}/children, /api/admin/nodes/{id}/export, folder and tag trees, /api/admin/tags/{id}/export, /api/admin/folders/{id}/export with its documents): beyond, 422.')
                        ->end()
                        ->integerNode('batch_max_operations')
                            ->defaultValue(50)
                            ->min(1)
                            ->info('Maximum number of operations of a batch (/api/admin/batch): beyond, 422.')
                        ->end()
                        ->integerNode('download_max_documents')
                            ->defaultValue(100)
                            ->min(1)
                            ->info('Maximum number of documents of a zip archive (POST /api/admin/documents/download): beyond, 422.')
                        ->end()
                        ->integerNode('download_max_size')
                            ->defaultValue(268435456)
                            ->min(1)
                            ->info('Maximum size, in bytes, of the files of a zip archive (POST /api/admin/documents/download), 256 MiB by default: beyond, 422.')
                        ->end()
                        ->integerNode('csv_export_max_sources')
                            ->defaultValue(5000)
                            ->min(1)
                            ->info('Maximum number of node-sources of a CSV export (/api/admin/nodes/export/csv), all loaded in memory: beyond, 422.')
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
                        ->arrayNode('web_redirect_uris')
                            ->info(<<<EOT
Redirect URIs of browser applications using the browser login flow (authorization code with
PKCE, no client secret), matched exactly. Each one is an origin of cors_allow_origins followed
by a path, without query nor fragment. Empty by default: only command-line clients (loopback
redirection) can use the flow. Static value, like "enabled".
EOT)
                            ->scalarPrototype()
                                ->validate()
                                    ->ifTrue(fn (mixed $uri) => !\is_string($uri) || \strlen($uri) > 255 || 1 !== preg_match(self::WEB_REDIRECT_URI_PATTERN, $uri) || AuthorizationRequest::isLoopbackRedirectUri($uri))
                                    ->thenInvalid('%s is not an allowed redirect URI: expected an allowed origin followed by a path, without query nor fragment, 255 characters at most. 127.0.0.1 and [::1] callbacks are native clients: use localhost for a local browser application.')
                                ->end()
                            ->end()
                        ->end()
                        ->arrayNode('web_cookie_redirect_uris')
                            ->info(<<<EOT
Redirect URIs, in the same format, of browser applications hosted on the same site as the API
(e.g. https://admin.example.com for https://www.example.com). They renew their token with a
refresh token kept in an HttpOnly cookie (POST /api/cli/token/refresh), out of reach of a
script injected in the page. An origin is listed here or in web_redirect_uris, not in both.
EOT)
                            ->scalarPrototype()
                                ->validate()
                                    ->ifTrue(fn (mixed $uri) => !\is_string($uri) || \strlen($uri) > 255 || 1 !== preg_match(self::WEB_REDIRECT_URI_PATTERN, $uri) || AuthorizationRequest::isLoopbackRedirectUri($uri))
                                    ->thenInvalid('%s is not an allowed redirect URI: expected an allowed origin followed by a path, without query nor fragment, 255 characters at most. 127.0.0.1 and [::1] callbacks are native clients: use localhost for a local browser application.')
                                ->end()
                            ->end()
                        ->end()
                        ->booleanNode('web_bearer_rotation')
                            ->defaultFalse()
                            ->info(<<<EOT
Allows the browser applications of web_redirect_uris to renew their token with the token itself
(POST /api/cli/token/rotate). Only for an application on another site than the API, where the
refresh cookie does not work: a stolen token can then be renewed until the end of the session.
Disabled, their session ends with its first token. No effect on web_cookie_redirect_uris.
EOT)
                        ->end()
                        ->arrayNode('administration_roles')
                            ->info(<<<EOT
Roles never granted to a personal token issued without administration (`administration: false`,
`--no-admin`), nor any role that reaches one of them through the role hierarchy (e.g. a project
role grouping ROLE_ACCESS_NODES and ROLE_ACCESS_SETTINGS). The roles they reach that are not listed
are kept: a superadmin token without administration keeps ROLE_ACCESS_NODES. Replaces the default list:
use extra_administration_roles to complete it. Never empty; ROLE_SUPERADMIN is always added.
EOT)
                            ->defaultValue([
                                'ROLE_SUPERADMIN',
                                'ROLE_ACCESS_USERS',
                                'ROLE_ACCESS_USERS_DELETE',
                                'ROLE_ACCESS_GROUPS',
                                'ROLE_ACCESS_SETTINGS',
                                'ROLE_ACCESS_WEBHOOKS',
                                'ROLE_ACCESS_CUSTOMFORMS_WEBHOOKS',
                                'ROLE_ACCESS_REALMS',
                                'ROLE_ACCESS_REALM_NODES',
                                'ROLE_ACCESS_TRANSLATIONS',
                                'ROLE_ACCESS_NODETYPES',
                                'ROLE_ACCESS_DOCTRINE_CACHE_DELETE',
                                'ROLE_ACCESS_LOGS',
                                'ROLE_ACCESS_DOCUMENTS_PRIVACY',
                                'ROLE_ACCESS_CUSTOMFORMS_RETENTION',
                                'ROLE_ALLOWED_TO_SWITCH',
                            ])
                            ->requiresAtLeastOneElement()
                            ->scalarPrototype()
                                ->validate()
                                    ->ifTrue(self::isNotAdministrationRole(...))
                                    ->thenInvalid(self::INVALID_ADMINISTRATION_ROLE)
                                ->end()
                            ->end()
                        ->end()
                        ->arrayNode('extra_administration_roles')
                            ->info('Administration roles of the project, added to administration_roles.')
                            ->scalarPrototype()
                                ->validate()
                                    ->ifTrue(self::isNotAdministrationRole(...))
                                    ->thenInvalid(self::INVALID_ADMINISTRATION_ROLE)
                                ->end()
                            ->end()
                        ->end()
                        ->integerNode('web_token_lifetime')
                            ->defaultValue(15)
                            ->min(5)
                            ->max(1440)
                            ->info('Lifetime, in minutes, of a personal API token issued to a browser application (web_redirect_uris, web_cookie_redirect_uris). Without renewal, its session ends with it, unless it has a refresh cookie. Not negotiable by the application.')
                        ->end()
                        ->integerNode('web_session_max_lifetime')
                            ->defaultValue(24)
                            ->min(1)
                            ->max(168)
                            ->info('Maximum lifetime, in hours from the consent of the user, of the session of a browser application, however often it rotates its token. At least web_token_lifetime; equal to it, rotations never extend the session.')
                        ->end()
                    ->end()
                    ->validate()
                        ->ifTrue(fn (array $admin) => $admin['token_default_lifetime'] > $admin['token_max_lifetime'])
                        ->thenInvalid('roadiz_api.admin.token_default_lifetime cannot exceed token_max_lifetime.')
                    ->end()
                    ->validate()
                        ->ifTrue(fn (array $admin) => $admin['web_token_lifetime'] > 60 * $admin['web_session_max_lifetime'])
                        ->thenInvalid('roadiz_api.admin.web_token_lifetime (minutes) cannot exceed web_session_max_lifetime (hours).')
                    ->end()
                    ->validate()
                        ->ifTrue(fn (array $admin) => [] !== $admin['web_cookie_redirect_uris'] && $admin['web_token_lifetime'] > 60)
                        ->thenInvalid('roadiz_api.admin.web_token_lifetime cannot exceed 60 minutes with web_cookie_redirect_uris: the refresh cookie renews the token.')
                    ->end()
                    ->validate()
                        ->ifTrue(fn (array $admin) => [] !== array_intersect(
                            array_map(AuthorizationRequest::originOf(...), $admin['web_redirect_uris']),
                            array_map(AuthorizationRequest::originOf(...), $admin['web_cookie_redirect_uris']),
                        ))
                        ->thenInvalid('An origin cannot be used by both roadiz_api.admin.web_redirect_uris and web_cookie_redirect_uris.')
                    ->end()
                    ->validate()
                        ->ifTrue(fn (array $admin) => [] !== array_diff(
                            array_map(static fn (string $uri): string => preg_match(self::WEB_REDIRECT_URI_PATTERN, $uri, $matches) ? $matches[1] : '', [...$admin['web_redirect_uris'], ...$admin['web_cookie_redirect_uris']]),
                            $admin['cors_allow_origins'],
                        ))
                        ->thenInvalid('The origin of every roadiz_api.admin.web_redirect_uris and web_cookie_redirect_uris entry must be listed in roadiz_api.admin.cors_allow_origins.')
                    ->end()
                ->end()
                ->arrayNode('inbox')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('retention_days')
                            ->defaultValue(90)
                            ->min(1)
                            ->info('Inbox entries resolved for longer than this number of days are deleted by inbox:purge.')
                        ->end()
                        ->integerNode('reopen_window')
                            ->defaultValue(24)
                            ->min(0)
                            ->info('An inbox entry raised again less than this number of hours after its resolution is reopened, without a new notification.')
                        ->end()
                    ->end()
                ->end()
            ->end();

        return $builder;
    }

    private static function isNotAdministrationRole(mixed $role): bool
    {
        return !\is_string($role) || !str_starts_with($role, 'ROLE_') || \in_array($role, ['ROLE_USER', 'ROLE_BACKEND_USER'], true);
    }
}
