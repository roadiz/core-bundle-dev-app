<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Admin\Metadata;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\NotExposed;
use ApiPlatform\Metadata\Operations;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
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

    public function testUnsafeItemOperationsGetTheEtagOfTheirItem(): void
    {
        $admin = ['roadiz_api.admin' => true];
        $operations = $this->create([
            'admin_item' => new Get(uriTemplate: '/admin/things/{id}{._format}', extraProperties: $admin),
            'admin_part' => new Get(uriTemplate: '/things/{id}/parts/{part}', routePrefix: '/admin', extraProperties: $admin),
            'admin_lonely' => new Get(uriTemplate: '/admin/lonely/{id}', extraProperties: $admin),
            'admin_quiet' => new Get(uriTemplate: '/admin/quiet/{id}', extraProperties: [...$admin, Factory::ETAG => false]),
            'admin_signed' => new Get(uriTemplate: '/admin/signed/{id}', extraProperties: [...$admin, Factory::ETAG => ['ignore' => ['signedUrl']]]),
            'admin_signed_patch' => new Patch(uriTemplate: '/admin/signed/{id}', extraProperties: $admin),
            'admin_collection' => new GetCollection(uriTemplate: '/admin/things', extraProperties: $admin),
            'admin_patch' => new Patch(uriTemplate: '/admin/things/{id}', extraProperties: $admin),
            'admin_verb' => new Post(uriTemplate: '/admin/things/{id}/publish', extraProperties: $admin),
            'admin_part_delete' => new Delete(uriTemplate: '/admin/things/{id}/parts/{part}', extraProperties: $admin),
            'admin_quiet_put' => new Put(uriTemplate: '/admin/quiet/{id}', extraProperties: $admin),
            'admin_create' => new Post(uriTemplate: '/admin/things', extraProperties: $admin),
            'admin_disabled' => new Put(uriTemplate: '/admin/things/{id}', extraProperties: [...$admin, Factory::ETAG => false]),
            'admin_declared' => new Patch(uriTemplate: '/admin/elsewhere/{id}', extraProperties: [...$admin, Factory::ETAG => ['item' => 'admin_part']]),
            'public_patch' => new Patch(uriTemplate: '/things/{id}'),
        ]);

        $etags = array_map(static fn (HttpOperation $operation): mixed => $operation->getExtraProperties()[Factory::ETAG] ?? null, $operations);
        self::assertSame([
            'admin_item' => ['item' => 'admin_item'],
            'admin_part' => ['item' => 'admin_part'],
            'admin_lonely' => null,
            'admin_quiet' => false,
            'admin_signed' => ['item' => 'admin_signed', 'ignore' => ['signedUrl']],
            'admin_signed_patch' => ['item' => 'admin_signed'],
            'admin_collection' => null,
            'admin_patch' => ['item' => 'admin_item'],
            'admin_verb' => ['item' => 'admin_item'],
            // The longest prefix.
            'admin_part_delete' => ['item' => 'admin_part'],
            'admin_quiet_put' => ['item' => 'admin_quiet'],
            'admin_create' => null,
            'admin_disabled' => false,
            'admin_declared' => ['item' => 'admin_part'],
            'public_patch' => null,
        ], $etags);
    }

    public function testDeclaredEtagMustNameAnItemGet(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('roadiz_api.etag is false or {item: <name of an admin item Get of the class>}');

        $this->create(['admin_patch' => new Patch(uriTemplate: '/admin/things/{id}', extraProperties: ['roadiz_api.admin' => true, Factory::ETAG => ['item' => 'unknown']])]);
    }

    public function testIgnoredEtagPropertiesAreAList(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('roadiz_api.etag of an item Get is false or {ignore: [<property>…]}');

        $admin = ['roadiz_api.admin' => true];
        $this->create([
            'admin_get' => new Get(uriTemplate: '/admin/things/{id}', extraProperties: [...$admin, Factory::ETAG => ['ignore' => 'signedUrl']]),
            'admin_patch' => new Patch(uriTemplate: '/admin/things/{id}', extraProperties: $admin),
        ]);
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
