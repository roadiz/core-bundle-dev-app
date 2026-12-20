<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Metadata;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\NotExposed;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use ApiPlatform\OpenApi\Attributes\Webhook;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminResourceInterface;

/**
 * Conventions of every administration operation (`roadiz_api.admin: true`), whatever the
 * project's API Platform defaults, so that third-party admin resources get them too:
 *
 * - RFC 7807 errors (`application/problem+json`);
 * - stable output: null values are serialized (`skip_null_values: false`);
 * - field selection with `properties[]` (PropertyFilter);
 * - collections paginated with a client `itemsPerPage` bounded by
 *   `paginationMaximumItemsPerPage` (the operation's, else MAXIMUM_ITEMS_PER_PAGE);
 * - left out of the project's public documentation (OpenAPI and Hydra): the operation, and the
 *   resource when all its operations are admin ones, so their schemas are not generated either.
 *
 * Admin providers paginate with AdminPagination.
 *
 * An admin operation served outside `/admin/`, or whose class does not implement
 * AdminResourceInterface, is rejected when its metadata is built (LogicException): it would
 * escape the `api_admin` firewall, or the voters' `object.getEntity()` convention. The
 * NotExposed operation API Platform generates for a class without item Get is never served
 * (404) and is not checked here. A `roadiz_api.behaviors` declaration left unexpanded (resource
 * declared with PHP attributes or XML, see AdminBehaviorResourceExtractor) is rejected too.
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
            $allAdmin = true;
            foreach ($operations as $name => $operation) {
                if (!$operation instanceof HttpOperation || true !== ($operation->getExtraProperties()['roadiz_api.admin'] ?? null)) {
                    $allAdmin = false;
                    continue;
                }
                $this->assertServable($resourceClass, (string) $name, $operation);
                // A Webhook is documentation only and has no route: replacing it would expose the operation.
                if (!$operation->getOpenapi() instanceof Webhook) {
                    $operation = $operation->withOpenapi(false);
                }
                $operation = $operation
                    ->withHideHydraOperation(true)
                    ->withExtraProperties([...($operation->getExtraProperties() ?? []), 'rfc_7807_compliant_errors' => true])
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
            $resource = $resource->withOperations($operations);
            $collection[$index] = $allAdmin && $operations->count() > 0 ? $resource->withHideHydraOperation(true) : $resource;
        }

        return $collection;
    }

    private function assertServable(string $resourceClass, string $name, HttpOperation $operation): void
    {
        if ($operation instanceof NotExposed) {
            return;
        }
        if (\array_key_exists(AdminBehaviorResourceExtractor::EXTRA_PROPERTY, $operation->getExtraProperties() ?? [])) {
            throw new \LogicException(\sprintf('Admin operation "%s" of "%s": %s is only expanded from YAML resource files.', $name, $resourceClass, AdminBehaviorResourceExtractor::EXTRA_PROPERTY));
        }
        if (!is_a($resourceClass, AdminResourceInterface::class, true)) {
            throw new \LogicException(\sprintf('Admin operation "%s" of "%s": the resource class must implement %s.', $name, $resourceClass, AdminResourceInterface::class));
        }
        $path = ($operation->getRoutePrefix() ?? '').($operation->getUriTemplate() ?? '');
        if (!str_starts_with($path, '/admin/')) {
            throw new \LogicException(\sprintf('Admin operation "%s" of "%s": its uriTemplate "%s" must start with /admin/ (served under the api_admin firewall).', $name, $resourceClass, $path));
        }
    }
}
