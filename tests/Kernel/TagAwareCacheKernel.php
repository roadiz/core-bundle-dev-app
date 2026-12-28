<?php

declare(strict_types=1);

namespace App\Tests\Kernel;

use App\Kernel;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The application kernel with a tag-aware "cache.app" (Redis), in its own cache namespace.
 */
final class TagAwareCacheKernel extends Kernel
{
    #[\Override]
    public function getCacheDir(): string
    {
        return parent::getCacheDir().'_tag_aware_cache';
    }

    #[\Override]
    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        parent::registerContainerConfiguration($loader);
        $loader->load(static function (ContainerBuilder $container): void {
            $container->loadFromExtension('framework', ['cache' => [
                'app' => 'cache.adapter.redis_tag_aware',
                'prefix_seed' => 'roadiz/core-bundle-dev-app/tag-aware-cache',
            ]]);
        });
    }
}
