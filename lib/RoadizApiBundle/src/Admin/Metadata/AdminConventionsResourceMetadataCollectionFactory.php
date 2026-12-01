<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Metadata;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;

/**
 * Conventions of every administration operation (`roadiz_api.admin: true`), whatever the
 * project's API Platform defaults, so that third-party admin resources get them too:
 *
 * - RFC 7807 errors (`application/problem+json`);
 * - stable output: null values are serialized (`skip_null_values: false`);
 * - field selection with `properties[]` (PropertyFilter);
 * - collections paginated with a client `itemsPerPage` bounded by
 *   `paginationMaximumItemsPerPage` (the operation's, else MAXIMUM_ITEMS_PER_PAGE).
 *
 * Admin providers paginate with AdminPagination.
 */
final readonly class AdminConventionsResourceMetadataCollectionFactory implements ResourceMetadataCollectionFactoryInterface
{
    public const string PROPERTY_FILTER = 'roadiz_api.admin.property_filter';
    public const int MAXIMUM_ITEMS_PER_PAGE = 100;

    public function __construct(
        private ResourceMetadataCollectionFactoryInterface $decorated,
    ) {
    }

    #[\Override]
    public function create(string $resourceClass): ResourceMetadataCollection
    {
        $collection = $this->decorated->create($resourceClass);
        foreach ($collection as $index => $resource) {
            $operations = $resource->getOperations();
            if (null === $operations) {
                continue;
            }
            foreach ($operations as $name => $operation) {
                if (!$operation instanceof HttpOperation || true !== ($operation->getExtraProperties()['roadiz_api.admin'] ?? null)) {
                    continue;
                }
                $operation = $operation
                    ->withExtraProperties([...$operation->getExtraProperties(), 'rfc_7807_compliant_errors' => true])
                    ->withNormalizationContext([...($operation->getNormalizationContext() ?? []), 'skip_null_values' => false])
                    ->withFilters(array_values(array_unique([...($operation->getFilters() ?? []), self::PROPERTY_FILTER])));
                if ($operation instanceof CollectionOperationInterface) {
                    $operation = $operation
                        ->withPaginationEnabled(true)
                        ->withPaginationClientItemsPerPage(true)
                        ->withPaginationMaximumItemsPerPage($operation->getPaginationMaximumItemsPerPage() ?? self::MAXIMUM_ITEMS_PER_PAGE);
                }
                $operations->add($name, $operation);
            }
            $collection[$index] = $resource->withOperations($operations);
        }

        return $collection;
    }
}
