<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\DependencyInjection;

use Doctrine\Bundle\MigrationsBundle\DependencyInjection\DoctrineMigrationsExtension;
use PHPUnit\Framework\TestCase;
use RZ\Roadiz\ApiBundle\DependencyInjection\RoadizApiExtension;
use RZ\Roadiz\ApiBundle\Routing\RoadizApiRouteLoader;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class RoadizApiExtensionTest extends TestCase
{
    /**
     * @param array<string, mixed> $config
     */
    private function prepend(array $config, bool $withMigrations = true): ContainerBuilder
    {
        $container = new ContainerBuilder();
        if ($withMigrations) {
            $container->registerExtension(new DoctrineMigrationsExtension());
        }
        $extension = new RoadizApiExtension();
        $container->registerExtension($extension);
        $container->loadFromExtension('roadiz_api', $config);
        $extension->prepend($container);

        return $container;
    }

    public function testDisabledByDefaultAddsNoApiPlatformMapping(): void
    {
        $container = $this->prepend([]);

        self::assertSame([], $container->getExtensionConfig('api_platform'));
    }

    public function testEnabledPrependsAdminResourcesMapping(): void
    {
        $container = $this->prepend(['admin' => ['enabled' => true]]);

        $paths = $container->getExtensionConfig('api_platform')[0]['mapping']['paths'] ?? null;
        self::assertIsArray($paths);
        self::assertCount(1, $paths);
        self::assertSame(realpath(\dirname(__DIR__, 2).'/config/admin_resources'), realpath($paths[0]));
    }

    public function testEnvPlaceholderIsRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->prepend(['admin' => ['enabled' => '%env(bool:ROADIZ_API_ADMIN_ENABLED)%']]);
    }

    public function testMigrationsPathIsPrependedWhenDoctrineMigrationsIsRegistered(): void
    {
        self::assertSame(
            [['migrations_paths' => [RoadizApiExtension::MIGRATIONS_NAMESPACE => '@RoadizApiBundle/migrations']]],
            $this->prepend([])->getExtensionConfig('doctrine_migrations')
        );
        self::assertSame([], $this->prepend([], false)->getExtensionConfig('doctrine_migrations'));
    }

    public function testLoadAlwaysRegistersRouteLoader(): void
    {
        foreach ([false, true] as $enabled) {
            $container = new ContainerBuilder();
            (new RoadizApiExtension())->load([['admin' => ['enabled' => $enabled]]], $container);

            self::assertSame($enabled, $container->getParameter('roadiz_api.admin.enabled'));
            self::assertTrue($container->getDefinition(RoadizApiRouteLoader::class)->hasTag('routing.loader'));
        }
    }
}
