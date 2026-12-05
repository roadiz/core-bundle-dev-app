<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Admin\Metadata;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Operations;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use PHPUnit\Framework\TestCase;
use RZ\Roadiz\ApiBundle\Admin\Metadata\AdminConventionsResourceMetadataCollectionFactory as Factory;

final class AdminConventionsResourceMetadataCollectionFactoryTest extends TestCase
{
    public function testAdminOperationsGetConventions(): void
    {
        $admin = ['roadiz_api.admin' => true, 'rfc_7807_compliant_errors' => false];
        $operations = $this->create([
            'admin_collection' => new GetCollection(extraProperties: $admin, normalizationContext: ['skip_null_values' => true], paginationClientItemsPerPage: false),
            'admin_bounded_collection' => new GetCollection(extraProperties: $admin, paginationMaximumItemsPerPage: 20, filters: ['other_filter']),
            'admin_item' => new Get(extraProperties: $admin),
            'public_collection' => new GetCollection(paginationClientItemsPerPage: false),
        ]);

        foreach (['admin_collection', 'admin_bounded_collection', 'admin_item'] as $name) {
            $operation = $operations[$name];
            self::assertTrue($operation->getExtraProperties()['rfc_7807_compliant_errors'], $name);
            self::assertFalse($operation->getNormalizationContext()['skip_null_values'] ?? null, $name);
            self::assertContains(Factory::PROPERTY_FILTER, $operation->getFilters() ?? [], $name);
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
    }

    /**
     * @param array<string, HttpOperation> $operations
     *
     * @return array<string, HttpOperation>
     */
    private function create(array $operations): array
    {
        $decorated = $this->createStub(ResourceMetadataCollectionFactoryInterface::class);
        $decorated->method('create')->willReturn(new ResourceMetadataCollection(\stdClass::class, [
            (new ApiResource())->withOperations(new Operations($operations)),
        ]));

        $result = [];
        foreach ((new Factory($decorated))->create(\stdClass::class)[0]->getOperations() ?? [] as $name => $operation) {
            self::assertInstanceOf(HttpOperation::class, $operation);
            $result[$name] = $operation;
        }

        return $result;
    }
}
