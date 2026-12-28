<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\DependencyInjection;

use RZ\Roadiz\ApiBundle\Admin\State\SignalProcessor;
use RZ\Roadiz\ApiBundle\Controller\CliTokenExchangeController;
use RZ\Roadiz\ApiBundle\Controller\CliTokenRefreshController;
use RZ\Roadiz\ApiBundle\Controller\CliTokenRotateController;
use RZ\Roadiz\ApiBundle\Controller\DocumentPreviewController;
use RZ\Roadiz\ApiBundle\EventSubscriber\UserTokensMenuSubscriber;
use RZ\Roadiz\ApiBundle\Security\AdminRateLimitListener;
use RZ\Roadiz\ApiBundle\Token\AuthorizationRequest;
use RZ\Roadiz\ApiBundle\Token\RefreshCookie;
use RZ\Roadiz\RozierBundle\Event\UserActionsMenuEvent;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;

final class RoadizApiExtension extends Extension implements PrependExtensionInterface
{
    /**
     * Distinct from the class namespace on purpose: Doctrine Migrations' default comparator
     * sorts versions by FQCN (strcmp), and this prefix sorts after Core's `RZ\Roadiz\Migrations`
     * whereas `RZ\Roadiz\ApiBundle\…` would sort before it.
     */
    public const string MIGRATIONS_NAMESPACE = 'RZ\Roadiz\RoadizApiBundle\Migrations';

    #[\Override]
    public function prepend(ContainerBuilder $container): void
    {
        $admin = self::staticAdminConfig($container);
        if (true !== $admin['enabled']) {
            return;
        }

        /*
         * API Platform does not discover this directory by itself: admin resources
         * only exist when the surface is enabled.
         */
        $container->prependExtensionConfig('api_platform', [
            'mapping' => ['paths' => [\dirname(__DIR__, 2).'/config/admin_resources']],
        ]);

        // Prepended: the project's framework.rate_limiter configuration may override it.
        $container->prependExtensionConfig('framework', [
            'rate_limiter' => [
                AdminRateLimitListener::LIMITER => [
                    'policy' => 'sliding_window',
                    'limit' => 600,
                    'interval' => '1 minute',
                ],
                AdminRateLimitListener::WRITE_LIMITER => [
                    'policy' => 'sliding_window',
                    'limit' => 60,
                    'interval' => '1 minute',
                ],
                // Costly reads (`roadiz_api.costly` operations: usage, reports, exports).
                AdminRateLimitListener::COSTLY_LIMITER => [
                    'policy' => 'sliding_window',
                    'limit' => 30,
                    'interval' => '1 minute',
                ],
                // On-demand signal evaluations (each counts a listing), per user.
                SignalProcessor::EVALUATE_LIMITER => [
                    'policy' => 'sliding_window',
                    'limit' => 10,
                    'interval' => '1 minute',
                ],
                // Valid signed previews of private images, per IP.
                DocumentPreviewController::LIMITER => [
                    'policy' => 'sliding_window',
                    'limit' => 300,
                    'interval' => '1 minute',
                ],
                // Exchanges of browser login codes, per IP.
                CliTokenExchangeController::LIMITER => [
                    'policy' => 'sliding_window',
                    'limit' => 10,
                    'interval' => '1 minute',
                ],
                // Rotations of browser application tokens, per IP.
                CliTokenRotateController::LIMITER => [
                    'policy' => 'sliding_window',
                    'limit' => 30,
                    'interval' => '1 minute',
                ],
                // Refreshes with the cookie, per IP: one per page load, for every user of an office.
                CliTokenRefreshController::LIMITER => [
                    'policy' => 'sliding_window',
                    'limit' => 120,
                    'interval' => '1 minute',
                ],
            ],
        ]);

        $this->prependCors($container, $admin['cors_allow_origins'], $admin['web_cookie_redirect_uris']);
    }

    /**
     * Prepended, so this path comes before the project paths (nelmio_cors uses the first
     * matching one). Path options cannot set a falsy value (nelmio_cors filters them out and
     * falls back to its defaults): origins are therefore given as anchored regular expressions,
     * which `origin_regex: true` matches whatever the project defaults are.
     *
     * Credentials are only allowed where the refresh cookie is set (code exchange) and read (refresh), for the
     * applications using it: no cookie authenticates the other paths.
     *
     * @param list<string> $origins
     * @param list<string> $cookieRedirectUris
     */
    private function prependCors(ContainerBuilder $container, array $origins, array $cookieRedirectUris): void
    {
        if ([] === $origins) {
            return;
        }
        if (!$container->hasExtension('nelmio_cors')) {
            throw new \LogicException('roadiz_api.admin.cors_allow_origins requires nelmio/cors-bundle: install and enable it, or leave the option empty.');
        }

        $path = static fn (array $origins, array $options = []): array => [
            'origin_regex' => true,
            'allow_origin' => array_map(static fn (string $origin): string => '^'.preg_quote($origin).'$', $origins),
            'allow_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'],
            'allow_headers' => ['Authorization', 'Content-Type', 'If-Match'],
            'expose_headers' => ['ETag', 'Link', 'Retry-After', 'WWW-Authenticate'],
            'max_age' => 3600,
            ...$options,
        ];
        $paths = [];
        if ([] !== $cookieRedirectUris) {
            $paths['^'.RefreshCookie::PATH.'$'] = $path(
                array_values(array_unique(array_map(AuthorizationRequest::originOf(...), $cookieRedirectUris))),
                ['allow_credentials' => true],
            );
            // Shared by every application; the exchange reads no cookie.
            $paths['^/api/cli/token/exchange$'] = $path($origins, ['allow_credentials' => true]);
        }
        $paths['^/api/(admin|cli)/'] = $path($origins);

        $container->prependExtensionConfig('nelmio_cors', ['paths' => $paths]);
    }

    #[\Override]
    public function load(array $configs, ContainerBuilder $container): void
    {
        $config = $this->processConfiguration(new Configuration(), $configs);
        $container->setParameter('roadiz_api.admin.enabled', $config['admin']['enabled']);
        // RoadizRozierBundle has its own login page, with the same path.
        $bundles = $container->hasParameter('kernel.bundles') ? $container->getParameter('kernel.bundles') : [];
        $container->setParameter('roadiz_api.standalone_login', \is_array($bundles) && !isset($bundles['RoadizRozierBundle']));
        $container->setParameter('roadiz_api.admin.token_default_lifetime', $config['admin']['token_default_lifetime']);
        $container->setParameter('roadiz_api.admin.token_max_lifetime', $config['admin']['token_max_lifetime']);
        $container->setParameter('roadiz_api.admin.tree_max_nodes', $config['admin']['tree_max_nodes']);
        $container->setParameter('roadiz_api.admin.web_redirect_uris', $config['admin']['web_redirect_uris']);
        $container->setParameter('roadiz_api.admin.web_cookie_redirect_uris', $config['admin']['web_cookie_redirect_uris']);
        $container->setParameter('roadiz_api.admin.web_bearer_rotation', $config['admin']['web_bearer_rotation']);
        $container->setParameter('roadiz_api.admin.web_token_lifetime', $config['admin']['web_token_lifetime']);
        $container->setParameter('roadiz_api.admin.web_session_max_lifetime', $config['admin']['web_session_max_lifetime']);
        $container->setParameter('roadiz_api.admin.preferences_max_size', $config['admin']['preferences_max_size']);
        $container->setParameter('roadiz_api.admin.batch_max_operations', $config['admin']['batch_max_operations']);
        // ROLE_SUPERADMIN grants everything: no configuration leaves it to a token without administration.
        $container->setParameter('roadiz_api.admin.administration_roles', array_values(array_unique([
            'ROLE_SUPERADMIN',
            ...$config['admin']['administration_roles'],
            ...$config['admin']['extra_administration_roles'],
        ])));
        $container->setParameter('roadiz_api.admin.token_retention_days', $config['admin']['token_retention_days']);
        $container->setParameter('roadiz_api.admin.download_max_documents', $config['admin']['download_max_documents']);
        $container->setParameter('roadiz_api.admin.csv_export_max_sources', $config['admin']['csv_export_max_sources']);
        $container->setParameter('roadiz_api.admin.download_max_size', $config['admin']['download_max_size']);
        $container->setParameter('roadiz_api.inbox.retention_days', $config['inbox']['retention_days']);
        $container->setParameter('roadiz_api.inbox.reopen_window', $config['inbox']['reopen_window']);

        $loader = new YamlFileLoader($container, new FileLocator(\dirname(__DIR__, 2).'/config'));
        $loader->load('services.yaml');
        // The pages it links to only exist when the surface is enabled.
        if ($config['admin']['enabled'] && class_exists(UserActionsMenuEvent::class)) {
            $container->autowire(UserTokensMenuSubscriber::class)->setAutoconfigured(true);
        }
    }

    /**
     * Whether the administration surface is enabled, readable from another bundle's
     * prepend() (the `roadiz_api.admin.enabled` parameter only exists after load()), e.g. to
     * add its own admin resources to `api_platform.mapping.paths` only when the surface is on.
     * False when the bundle is not registered.
     */
    public static function isAdminEnabled(ContainerBuilder $container): bool
    {
        return $container->hasExtension('roadiz_api') && true === self::staticAdminConfig($container)['enabled'];
    }

    /**
     * @return array{enabled: bool, cors_allow_origins: list<string>, web_cookie_redirect_uris: list<string>}
     */
    private static function staticAdminConfig(ContainerBuilder $container): array
    {
        /*
         * Prepend runs before env placeholders are supported: an %env()% value is
         * rejected here, which keeps these options static.
         */
        $configs = $container->getParameterBag()->resolveValue($container->getExtensionConfig('roadiz_api'));

        return (new Processor())->processConfiguration(new Configuration(), $configs)['admin'];
    }
}
