<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Security;

use App\Kernel;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Kernel of the security meta-test: the host application kernel with the administration
 * surface enabled and the meta-test fixtures loaded (resources, routes, entity).
 *
 * It reuses the whole `test` configuration (surface already enabled there, `api_admin`
 * firewall included), with its own container class and cache directory, and adds the
 * meta-test fixtures, which must never reach the regular `test` container. Like every bundle
 * test, it runs inside the monorepo dev app, whose kernel is `App\Kernel`.
 */
final class AdminSurfaceKernel extends Kernel
{
    // Route names of the fixtures declared in Fixtures/routes.yaml.
    public const string FIXTURE_ROUTE_PREFIX = 'roadiz_api_test_fixture_';

    private ?string $hostProjectDir = null;

    #[\Override]
    public function getProjectDir(): string
    {
        // Auto-detection would stop at the bundle composer.json.
        return $this->hostProjectDir ??= (new Kernel($this->environment, $this->debug))->getProjectDir();
    }

    #[\Override]
    public function getCacheDir(): string
    {
        return parent::getCacheDir().'_admin_surface';
    }

    #[\Override]
    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        parent::registerContainerConfiguration($loader);
        $loader->load(static function (ContainerBuilder $container): void {
            $container->loadFromExtension('roadiz_api', ['admin' => ['enabled' => true]]);
            $container->loadFromExtension('api_platform', [
                'mapping' => ['paths' => [__DIR__.'/Fixtures/admin_resources']],
            ]);
            $container->loadFromExtension('framework', [
                'router' => ['resource' => __DIR__.'/Fixtures/routes.yaml', 'type' => 'yaml'],
            ]);
            // Metadata only (no table): a loggable entity proving the versions coverage rule.
            $container->loadFromExtension('doctrine', ['orm' => ['entity_managers' => ['default' => ['mappings' => [
                'RoadizApiTestFixtures' => [
                    'is_bundle' => false,
                    'type' => 'attribute',
                    'dir' => __DIR__.'/Fixtures/Entity',
                    'prefix' => 'RZ\Roadiz\ApiBundle\Tests\Security\Fixtures\Entity',
                ],
            ]]]]]);
        });
    }
}
