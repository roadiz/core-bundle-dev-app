<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Admin\Metadata;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\NotExposed;
use ApiPlatform\Metadata\Operations;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use PHPUnit\Framework\TestCase;
use RZ\Roadiz\ApiBundle\Admin\Metadata\AdminConventionsResourceMetadataCollectionFactory as Factory;
use RZ\Roadiz\ApiBundle\Admin\Metadata\AdminPatchFormatsResourceMetadataCollectionFactory as PatchFactory;
use RZ\Roadiz\ApiBundle\Tests\Security\Fixtures\Resource\UnmarkedResource;
use RZ\Roadiz\ApiBundle\Tests\Security\Fixtures\Resource\ValidResource;

final class AdminConventionsResourceMetadataCollectionFactoryTest extends TestCase
{
    public function testAdminOperationsGetConventions(): void
    {
        $admin = ['roadiz_api.admin' => true, 'rfc_7807_compliant_errors' => false];
        $operations = $this->create([
            'admin_collection' => new GetCollection(uriTemplate: '/admin/things', extraProperties: $admin, normalizationContext: ['skip_null_values' => true], paginationClientItemsPerPage: false),
            'admin_bounded_collection' => new GetCollection(uriTemplate: '/admin/things', extraProperties: $admin, paginationMaximumItemsPerPage: 20, filters: ['other_filter']),
            'admin_item' => new Get(uriTemplate: '/things/{id}', routePrefix: '/admin', extraProperties: $admin),
            // Never served: not checked.
            'generated' => new NotExposed(uriTemplate: '/.well-known/genid/{id}', extraProperties: $admin),
            'public_collection' => new GetCollection(paginationClientItemsPerPage: false),
        ]);

        foreach (['admin_collection', 'admin_bounded_collection', 'admin_item'] as $name) {
            $operation = $operations[$name];
            self::assertTrue($operation->getExtraProperties()['rfc_7807_compliant_errors'], $name);
            self::assertFalse($operation->getNormalizationContext()['skip_null_values'] ?? null, $name);
            self::assertContains(Factory::PROPERTY_FILTER, $operation->getFilters() ?? [], $name);
            self::assertFalse($operation->getOpenapi(), $name);
            self::assertTrue($operation->getHideHydraOperation(), $name);
        }
        self::assertTrue($operations['admin_collection']->getPaginationClientItemsPerPage());
        self::assertTrue($operations['admin_collection']->getPaginationEnabled());
        self::assertSame(Factory::MAXIMUM_ITEMS_PER_PAGE, $operations['admin_collection']->getPaginationMaximumItemsPerPage());
        self::assertSame(20, $operations['admin_bounded_collection']->getPaginationMaximumItemsPerPage());
        self::assertSame(['other_filter', Factory::PROPERTY_FILTER], $operations['admin_bounded_collection']->getFilters());
        self::assertNull($operations['admin_item']->getPaginationClientItemsPerPage());

        $public = $operations['public_collection'];
        self::assertFalse($public->getPaginationClientItemsPerPage());
        self::assertNull($public->getFilters());
        self::assertNull($public->getExtraProperties()['rfc_7807_compliant_errors'] ?? null);
        self::assertNull($public->getOpenapi());
        self::assertNull($public->getHideHydraOperation());
    }

    public function testResourceIsHiddenFromHydraOnlyWhenAllItsOperationsAreAdmin(): void
    {
        $admin = ['roadiz_api.admin' => true];
        self::assertTrue($this->createResource(['a' => new Get(uriTemplate: '/admin/things/{id}', extraProperties: $admin), 'b' => new GetCollection(uriTemplate: '/admin/things', extraProperties: $admin)])->getHideHydraOperation());
        self::assertNull($this->createResource(['a' => new Get(uriTemplate: '/admin/things/{id}', extraProperties: $admin), 'b' => new GetCollection()])->getHideHydraOperation());
    }

    public function testAdminOperationOutsideAdminPathIsRejected(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('must start with /admin/');

        $this->create(['admin_outside' => new Get(uriTemplate: '/things/{id}', extraProperties: ['roadiz_api.admin' => true])]);
    }

    public function testAdminOperationOfAnUnmarkedClassIsRejected(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('must implement');

        $this->create(['admin_unmarked' => new Get(uriTemplate: '/admin/things/{id}', extraProperties: ['roadiz_api.admin' => true])], UnmarkedResource::class);
    }

    public function testUnexpandedBehavioursAreRejected(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('roadiz_api.behaviors is only expanded from YAML resource files');

        $this->create(['admin_item' => new Get(uriTemplate: '/admin/things/{id}', extraProperties: ['roadiz_api.admin' => true, 'roadiz_api.behaviors' => ['logs' => null]])]);
    }

    public function testAdminPatchDefaultsToMergePatch(): void
    {
        $admin = ['roadiz_api.admin' => true];
        $operations = $this->create([
            'admin_patch' => new Patch(uriTemplate: '/admin/things/{id}', extraProperties: $admin),
            'admin_patch_declared' => new Patch(uriTemplate: '/admin/things/{id}', inputFormats: ['jsonld' => ['application/ld+json']], extraProperties: $admin),
            'public_patch' => new Patch(),
        ], factory: PatchFactory::class);

        self::assertSame(PatchFactory::MERGE_PATCH, $operations['admin_patch']->getInputFormats());
        self::assertSame(['jsonld' => ['application/ld+json']], $operations['admin_patch_declared']->getInputFormats());
        self::assertNull($operations['public_patch']->getInputFormats());
    }

    /**
     * @param array<string, HttpOperation>                     $operations
     * @param class-string                                     $resourceClass
     * @param class-string<Factory>|class-string<PatchFactory> $factory
     *
     * @return array<string, HttpOperation>
     */
    private function create(array $operations, string $resourceClass = ValidResource::class, string $factory = Factory::class): array
    {
        $result = [];
        foreach ($this->createResource($operations, $resourceClass, $factory)->getOperations() ?? [] as $name => $operation) {
            self::assertInstanceOf(HttpOperation::class, $operation);
            $result[$name] = $operation;
        }

        return $result;
    }

    /**
     * @param array<string, HttpOperation>                     $operations
     * @param class-string                                     $resourceClass
     * @param class-string<Factory>|class-string<PatchFactory> $factory
     */
    private function createResource(array $operations, string $resourceClass = ValidResource::class, string $factory = Factory::class): ApiResource
    {
        $decorated = $this->createStub(ResourceMetadataCollectionFactoryInterface::class);
        $decorated->method('create')->willReturn(new ResourceMetadataCollection($resourceClass, [
            (new ApiResource())->withOperations(new Operations($operations)),
        ]));

        $resource = (new $factory($decorated))->create($resourceClass)[0];
        self::assertNotNull($resource);

        return $resource;
    }
}
