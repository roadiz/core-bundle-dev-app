<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Metadata\Resource\Factory\ResourceNameCollectionFactoryInterface;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminStats;
use RZ\Roadiz\SolrBundle\Admin\AdminSolrReindex;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * RoadizSolrBundle declares `POST /api/admin/solr/reindex`: without the bundle, its resource, hence its route, does not
 * exist. The router itself is not loaded: the dev app's search resource (config/api_resources/search.yml) needs the
 * bundle's search controller.
 */
final class SolrReindexWithoutSolrBundleTest extends KernelTestCase
{
    #[\Override]
    protected static function getKernelClass(): string
    {
        return WithoutSolrBundleKernel::class;
    }

    public function testResourceIsAbsentWithoutSolrBundle(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        self::assertTrue($container->getParameter('roadiz_api.admin.enabled'));

        $directories = $container->getParameter('api_platform.resource_class_directories');
        self::assertIsArray($directories);
        foreach ($directories as $directory) {
            self::assertStringNotContainsString('RoadizSolrBundle', $directory);
        }
        $resourceNames = $container->get(ResourceNameCollectionFactoryInterface::class);
        self::assertInstanceOf(ResourceNameCollectionFactoryInterface::class, $resourceNames);
        $names = iterator_to_array($resourceNames->create());
        self::assertContains(AdminStats::class, $names);
        self::assertNotContains(AdminSolrReindex::class, $names);
    }
}
