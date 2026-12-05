<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\DependencyInjection;

use RZ\Roadiz\ApiBundle\Controller\CliPagesController;
use RZ\Roadiz\ApiBundle\Controller\CliTokenExchangeController;
use RZ\Roadiz\ApiBundle\Security\AdminRateLimitListener;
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
        if ($container->hasExtension('doctrine_migrations')) {
            $container->prependExtensionConfig('doctrine_migrations', [
                'migrations_paths' => [self::MIGRATIONS_NAMESPACE => '@RoadizApiBundle/migrations'],
            ]);
        }

        if (!$this->isAdminEnabled($container)) {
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
                // Exchanges of browser login codes, per IP.
                CliTokenExchangeController::LIMITER => [
                    'policy' => 'sliding_window',
                    'limit' => 10,
                    'interval' => '1 minute',
                ],
                // Password typed again on the token creation page, per user.
                CliPagesController::SUDO_LIMITER => [
                    'policy' => 'sliding_window',
                    'limit' => 5,
                    'interval' => '15 minutes',
                ],
            ],
        ]);
    }

    #[\Override]
    public function load(array $configs, ContainerBuilder $container): void
    {
        $config = $this->processConfiguration(new Configuration(), $configs);
        $container->setParameter('roadiz_api.admin.enabled', $config['admin']['enabled']);
        $container->setParameter('roadiz_api.admin.token_default_lifetime', $config['admin']['token_default_lifetime']);
        $container->setParameter('roadiz_api.admin.token_max_lifetime', $config['admin']['token_max_lifetime']);
        $container->setParameter('roadiz_api.admin.tree_max_nodes', $config['admin']['tree_max_nodes']);

        $loader = new YamlFileLoader($container, new FileLocator(\dirname(__DIR__, 2).'/config'));
        $loader->load('services.yaml');
    }

    private function isAdminEnabled(ContainerBuilder $container): bool
    {
        /*
         * Prepend runs before env placeholders are supported: an %env()% value is
         * rejected here, which keeps the switch static.
         */
        $configs = $container->getParameterBag()->resolveValue($container->getExtensionConfig($this->getAlias()));
        $config = $this->processConfiguration(new Configuration(), $configs);

        return true === $config['admin']['enabled'];
    }
}
