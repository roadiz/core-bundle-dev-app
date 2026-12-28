<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Metadata;

use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;

/**
 * Admin PATCH operations declaring no format accept `application/merge-patch+json`, whatever
 * the project's `api_platform.patch_formats`: admin processors implement merge-patch semantics.
 *
 * Runs before API Platform's formats factory, which would otherwise fill the operation with the
 * project's patch formats (and derive the Accept-Patch header from them).
 *
 * @internal
 */
final readonly class AdminPatchFormatsResourceMetadataCollectionFactory implements ResourceMetadataCollectionFactoryInterface
{
    public const array MERGE_PATCH = ['json' => ['application/merge-patch+json']];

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
                if (
                    !$operation instanceof HttpOperation
                    || HttpOperation::METHOD_PATCH !== $operation->getMethod()
                    || true !== ($operation->getExtraProperties()['roadiz_api.admin'] ?? null)
                    || $operation->getFormats()
                    || $operation->getInputFormats()
                ) {
                    continue;
                }
                $operations->add($name, $operation->withInputFormats(self::MERGE_PATCH));
            }
            $collection[$index] = $resource->withOperations($operations);
        }

        return $collection;
    }
}
