<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\DependencyInjection;

use Psr\Cache\CacheItemPoolInterface;
use RZ\Roadiz\OpenId\Discovery;
use RZ\Roadiz\RozierBundle\TranslateAssistant\DeeplTranslateAssistant;
use RZ\Roadiz\RozierBundle\TranslateAssistant\NullTranslateAssistant;
use RZ\Roadiz\RozierBundle\TranslateAssistant\TranslateAssistantInterface;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class RoadizRozierExtension extends Extension implements PrependExtensionInterface
{
    /**
     * Provide sensible defaults for the admin login-request/reset/login-link/current-password rate limiters
     * (and their dedicated cache pools) so projects don't have to configure them themselves.
     * A project declaring its own limiter or cache pool of the same name takes precedence
     * over these defaults (Symfony merges config sources for the same key, and this is
     * prepended first).
     */
    #[\Override]
    public function prepend(ContainerBuilder $container): void
    {
        $container->prependExtensionConfig('framework', [
            'rate_limiter' => [
                'login_request' => [
                    'policy' => 'token_bucket',
                    'limit' => 3,
                    'rate' => ['interval' => '1 minutes', 'amount' => 3],
                    'cache_pool' => 'cache.login_request_limiter',
                ],
                'login_request_email' => [
                    'policy' => 'fixed_window',
                    'limit' => 5,
                    'interval' => '1 hour',
                    'cache_pool' => 'cache.login_request_email_limiter',
                ],
                'login_reset' => [
                    'policy' => 'token_bucket',
                    'limit' => 3,
                    'rate' => ['interval' => '1 minutes', 'amount' => 3],
                    'cache_pool' => 'cache.login_reset_limiter',
                ],
                'login_link_request' => [
                    'policy' => 'token_bucket',
                    'limit' => 3,
                    'rate' => ['interval' => '1 minutes', 'amount' => 3],
                    'cache_pool' => 'cache.login_link_request_limiter',
                ],
                'login_link_request_email' => [
                    'policy' => 'fixed_window',
                    'limit' => 5,
                    'interval' => '1 hour',
                    'cache_pool' => 'cache.login_link_request_email_limiter',
                ],
                // Current password typed to change its own credentials, per user.
                'current_password' => [
                    'policy' => 'sliding_window',
                    'limit' => 5,
                    'interval' => '15 minutes',
                    'cache_pool' => 'cache.current_password_limiter',
                ],
            ],
            'cache' => [
                'pools' => [
                    'cache.login_request_limiter' => null,
                    'cache.login_request_email_limiter' => null,
                    'cache.login_reset_limiter' => null,
                    'cache.login_link_request_limiter' => null,
                    'cache.login_link_request_email_limiter' => null,
                    'cache.current_password_limiter' => null,
                ],
            ],
        ]);
    }

    #[\Override]
    public function load(array $configs, ContainerBuilder $container): void
    {
        $configuration = new Configuration();
        $config = $this->processConfiguration($configuration, $configs);

        $projectDir = $container->getParameter('kernel.project_dir');
        if (!\is_string($projectDir)) {
            throw new \RuntimeException('kernel.project_dir parameter is not a string.');
        }
        $container->setParameter('roadiz_rozier.backoffice_menu_configuration', $config['entries']);
        $container->setParameter('roadiz_rozier.node_form.class', $config['node_form']);
        $container->setParameter('roadiz_rozier.add_node_form.class', $config['add_node_form']);
        $container->setParameter(
            'roadiz_rozier.theme_dir',
            $projectDir.DIRECTORY_SEPARATOR.trim((string) $config['theme_dir'], "/ \t\n\r\0\x0B")
        );
        $container->setParameter(
            'roadiz_rozier.manifest_path',
            $projectDir.DIRECTORY_SEPARATOR.trim((string) $config['manifest_path'], "/ \t\n\r\0\x0B")
        );

        $container->setParameter(
            'roadiz_rozier.csv_encoder_options',
            $config['csv_encoder_options'],
        );

        $loader = new YamlFileLoader($container, new FileLocator(dirname(__DIR__).'/../config'));
        $loader->load('services.yaml');

        $this->registerOpenId($config, $container);
        $this->registerTranslateAssistant($config, $container);
        $this->registerBookmarkCollection($config, $container);
        $container->setParameter('roadiz_rozier.live_preview.enabled', $config['live_preview']['enabled']);
        $container->setParameter('roadiz_rozier.live_preview.viewport_widths', $config['live_preview']['viewport_widths']);
    }

    private function registerOpenId(array $config, ContainerBuilder $container): void
    {
        $container->setParameter('roadiz_rozier.open_id.verify_user_info', $config['open_id']['verify_user_info']);
        $container->setParameter('roadiz_rozier.open_id.force_ssl_on_redirect_uri', $config['open_id']['force_ssl_on_redirect_uri']);
        $container->setParameter('roadiz_rozier.open_id.discovery_url', $config['open_id']['discovery_url']);
        $container->setParameter('roadiz_rozier.open_id.hosted_domain', $config['open_id']['hosted_domain']);
        $container->setParameter('roadiz_rozier.open_id.oauth_client_id', $config['open_id']['oauth_client_id']);
        $container->setParameter('roadiz_rozier.open_id.oauth_client_secret', $config['open_id']['oauth_client_secret']);
        $container->setParameter('roadiz_rozier.open_id.requires_local_user', $config['open_id']['requires_local_user']);
        $container->setParameter('roadiz_rozier.open_id.openid_username_claim', $config['open_id']['openid_username_claim']);
        $container->setParameter('roadiz_rozier.open_id.scopes', $config['open_id']['scopes'] ?? []);
        $container->setParameter('roadiz_rozier.open_id.granted_roles', $config['open_id']['granted_roles'] ?? []);

        // Do not test URL here, as DotEnv could not be loaded yet.
        if (!empty($config['open_id']['discovery_url'])) {
            /*
             * Register OpenID discovery service only when discovery URL is set.
             */
            $container->setDefinition(
                'roadiz_rozier.open_id.discovery',
                (new Definition())
                    ->setClass(Discovery::class)
                    ->setPublic(true)
                    ->addTag('kernel.reset', ['method' => 'reset'])
                    ->setArguments([
                        $config['open_id']['discovery_url'],
                        new Reference(CacheItemPoolInterface::class),
                        new Reference(HttpClientInterface::class),
                        new Reference(\Psr\Log\LoggerInterface::class),
                    ])
            );
        }

        $container->setDefinition(
            'roadiz_rozier.open_id.jwt_configuration_factory',
            (new Definition())
                ->setClass(\RZ\Roadiz\OpenId\OpenIdJwtConfigurationFactory::class)
                ->setPublic(true)
                ->setArguments([
                    new Reference('roadiz_rozier.open_id.discovery', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    new Reference(HttpClientInterface::class),
                    $config['open_id']['hosted_domain'],
                    $config['open_id']['oauth_client_id'],
                    $config['open_id']['verify_user_info'],
                    $config['open_id']['clock_skew'],
                ])
        );

        /*
         * Always register OpenID authenticator to be able to use it in firewall.
         */
        $container->setDefinition(
            'roadiz_rozier.open_id.authenticator',
            (new Definition())
                ->setClass(\RZ\Roadiz\OpenId\Authentication\OpenIdAuthenticator::class)
                ->setPublic(true)
                ->setArguments([
                    new Reference('security.http_utils'),
                    new Reference('roadiz_rozier.open_id.discovery', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    new Reference(\RZ\Roadiz\OpenId\Authentication\Provider\ChainJwtRoleStrategy::class),
                    new Reference('roadiz_rozier.open_id.jwt_configuration_factory'),
                    new Reference(\Symfony\Component\Routing\Generator\UrlGeneratorInterface::class),
                    new Reference(CsrfTokenManagerInterface::class),
                    new Reference(HttpClientInterface::class),
                    'loginPage',
                    'adminHomePage',
                    $config['open_id']['oauth_client_id'],
                    $config['open_id']['oauth_client_secret'],
                    $config['open_id']['force_ssl_on_redirect_uri'],
                    $config['open_id']['requires_local_user'],
                    $config['open_id']['openid_username_claim'],
                    '_target_path',
                    $config['open_id']['granted_roles'],
                ])
        );
    }

    private function registerTranslateAssistant(array $config, ContainerBuilder $container): void
    {
        if (!empty($config['translate_assistant']['deepl_api_key'])) {
            $container->setParameter('roadiz_rozier.translate_assistant.deepl_api_key', $config['translate_assistant']['deepl_api_key']);
            $container->setDefinition(
                TranslateAssistantInterface::class,
                (new Definition())
                    ->setClass(DeeplTranslateAssistant::class)
                    ->setArguments([
                        new Reference(CacheItemPoolInterface::class),
                        new Reference(HttpClientInterface::class),
                        '%roadiz_rozier.translate_assistant.deepl_api_key%',
                    ])
            );

            return;
        }

        $container->setDefinition(
            TranslateAssistantInterface::class,
            (new Definition())
                ->setClass(NullTranslateAssistant::class)
        );
    }

    private function registerBookmarkCollection(array $config, ContainerBuilder $container): void
    {
        $container->setDefinition(
            \RZ\Roadiz\RozierBundle\Model\BookmarkCollection::class,
            (new Definition())
                ->setClass(\RZ\Roadiz\RozierBundle\Model\BookmarkCollection::class)
                ->setPublic(true)
                ->setFactory(\RZ\Roadiz\RozierBundle\Model\BookmarkCollection::class.'::fromConfiguration')
                ->setArguments([
                    $config['bookmarks'],
                ])
        );
    }
}
