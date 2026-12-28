<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use RZ\Roadiz\ApiBundle\Admin\Document\AdminDocumentNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminDocument;
use RZ\Roadiz\ApiBundle\Repository\AdminDocumentRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\Document;

/**
 * `GET /api/admin/documents[/{id}]`: documents the actor may read, raw copies excluded. The item
 * is null (404) unless readable (see AdminDocumentNormalizer::canRead()). The collection is one
 * page of the document listing declared by the operation (see DocumentListing).
 *
 * @implements AdminFilteredCollectionProviderInterface<AdminDocument>
 *
 * @internal
 */
final readonly class DocumentProvider implements AdminFilteredCollectionProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AdminListingCollection $collection,
        private AdminDocumentRepository $documentRepository,
        private AdminDocumentNormalizer $normalizer,
    ) {
    }

    /**
     * @return TraversablePaginator<AdminDocument>|AdminDocument|null
     */
    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TraversablePaginator|AdminDocument|null
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $this->adminAuthentication->getUser();

        if (!$operation instanceof CollectionOperationInterface) {
            $id = AdminQueryFilters::itemId($uriVariables['id'] ?? null);
            $document = null !== $id ? $this->documentRepository->findOneById($id) : null;

            return null !== $document && $this->normalizer->canRead($document) ? $this->normalizer->toResource($document) : null;
        }

        return $this->collection->provide($operation, $context, function (object|array $document): AdminDocument {
            \assert($document instanceof Document);

            return $this->normalizer->toResource($document);
        });
    }
}
