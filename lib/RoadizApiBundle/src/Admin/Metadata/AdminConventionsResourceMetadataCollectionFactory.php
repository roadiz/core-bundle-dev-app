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
 *   resource when all its operations are admin ones, so their schemas are not generated either. The declared
 *   `openapi` is kept for the administration documentation (AdminDocumentationResourceMetadataCollectionFactory);
 * - ETag and If-Match (AdminEtag): an unsafe item operation (Put, Patch, Delete, `POST /{id}/{verb}`) gets
 *   `roadiz_api.etag: {item: <name>}`, the item Get of its class whose path is the longest prefix of its own, and that
 *   Get gets its own name. A declared `roadiz_api.etag` (`{item: <Get name>}`, or `false` to disable) is kept. On
 *   the item Get, `{ignore: [<property>…]}` leaves top-level properties computed at read time (e.g. a signed URL)
 *   out of the hash, for the Get and its writes; `false` sends no ETag header with the Get.
 *
 * Admin providers paginate with AdminPagination.
 *
 * An admin operation served outside `/admin/`, or whose class does not implement
 * AdminResourceInterface, is rejected when its metadata is built (LogicException): it would
 * escape the `api_admin` firewall, or the voters' `object.getEntity()` convention. The
 * NotExposed operation API Platform generates for a class without item Get is never served
 * (404) and is not checked here. A `roadiz_api.behaviors` declaration left unexpanded (resource
 * declared with PHP attributes or XML, see AdminBehaviorResourceExtractor) is rejected too.
 *
 * @internal
 */
final readonly class AdminConventionsResourceMetadataCollectionFactory implements ResourceMetadataCollectionFactoryInterface
{
    public const string PROPERTY_FILTER = 'roadiz_api.admin.property_filter';
    public const string ETAG = 'roadiz_api.etag';
    /** Declared `openapi` of the operation, given back in the administration documentation. */
    public const string OPENAPI = 'roadiz_api.openapi';
    public const int MAXIMUM_ITEMS_PER_PAGE = 100;

    public function __construct(
        private ResourceMetadataCollectionFactoryInterface $decorated,
    ) {
    }

    #[\Override]
    public function create(string $resourceClass): ResourceMetadataCollection
    {
        $collection = $this->decorated->create($resourceClass);
        $etags = $this->etags($resourceClass, $collection);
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
                $openapi = $operation->getOpenapi();
                if (!$openapi instanceof Webhook) {
                    $operation = $operation->withOpenapi(false);
                }
                $operation = $operation
                    ->withHideHydraOperation(true)
                    ->withExtraProperties([
                        ...($operation->getExtraProperties() ?? []),
                        'rfc_7807_compliant_errors' => true,
                        ...null !== $openapi ? [self::OPENAPI => $openapi] : [],
                        ...isset($etags[$name]) ? [self::ETAG => $etags[$name]] : [],
                    ])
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

    /**
     * `roadiz_api.etag` of the admin item operations by name: unsafe ones and the Gets they name.
     *
     * @return array<string, array{item: string, ignore?: list<string>}>
     */
    private function etags(string $resourceClass, ResourceMetadataCollection $collection): array
    {
        $gets = [];
        $declaredGets = [];
        $writes = [];
        foreach ($collection as $resource) {
            foreach ($resource->getOperations() ?? [] as $name => $operation) {
                if (
                    !$operation instanceof HttpOperation
                    || $operation instanceof NotExposed
                    || $operation instanceof CollectionOperationInterface
                    || true !== ($operation->getExtraProperties()['roadiz_api.admin'] ?? null)
                ) {
                    continue;
                }
                $path = preg_replace('#\{\._format\}$#', '', ($operation->getRoutePrefix() ?? '').($operation->getUriTemplate() ?? '')) ?? '';
                if ('GET' === $operation->getMethod()) {
                    $gets[(string) $name] = $path;
                    if (\array_key_exists(self::ETAG, $operation->getExtraProperties() ?? [])) {
                        $declaredGets[(string) $name] = $operation->getExtraProperties()[self::ETAG];
                    }
                } elseif (\in_array($operation->getMethod(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
                    $writes[(string) $name] = [$path, $operation->getExtraProperties() ?? []];
                }
            }
        }

        $etags = [];
        foreach ($writes as $name => [$path, $extraProperties]) {
            if (!\array_key_exists(self::ETAG, $extraProperties)) {
                $item = null;
                $length = -1;
                foreach ($gets as $get => $getPath) {
                    if (($path === $getPath || str_starts_with($path, $getPath.'/')) && \strlen($getPath) > $length) {
                        $item = $get;
                        $length = \strlen($getPath);
                    }
                }
                if (null !== $item) {
                    $etags[$name] = ['item' => $item];
                }
                continue;
            }
            $declared = $extraProperties[self::ETAG];
            if (false === $declared) {
                continue;
            }
            if (!\is_array($declared) || !\is_string($declared['item'] ?? null) || !isset($gets[$declared['item']])) {
                throw new \LogicException(\sprintf('Admin operation "%s" of "%s": %s is false or {item: <name of an admin item Get of the class>}.', $name, $resourceClass, self::ETAG));
            }
            $etags[$name] = ['item' => $declared['item']];
        }
        // A Get declaring `roadiz_api.etag: false` keeps it (no ETag header); `{ignore: [<property>…]}` is kept.
        foreach ($etags as ['item' => $item]) {
            $declared = $declaredGets[$item] ?? [];
            if (false === $declared) {
                continue;
            }
            $ignore = \is_array($declared) ? ($declared['ignore'] ?? []) : null;
            if (!\is_array($ignore) || !array_is_list($ignore) || [] !== array_filter($ignore, static fn (mixed $property): bool => !\is_string($property))) {
                throw new \LogicException(\sprintf('Admin operation "%s" of "%s": %s of an item Get is false or {ignore: [<property>…]}.', $item, $resourceClass, self::ETAG));
            }
            /* @var list<string> $ignore */
            $etags[$item] = ['item' => $item, ...[] !== $ignore ? ['ignore' => $ignore] : []];
        }

        return $etags;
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
