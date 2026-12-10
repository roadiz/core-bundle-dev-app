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
use RZ\Roadiz\CoreBundle\Repository\FolderRepository;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\FolderVoter;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `GET /api/admin/documents[/{id}]`: documents the actor may read, raw copies excluded. The item
 * is null (404) unless readable (see AdminDocumentNormalizer::canRead()). The collection is
 * filtered in the query (AdminDocumentRepository) so that totals only count readable documents;
 * an unreadable `folder` is a 404, invalid filters are a 400.
 *
 * @implements AdminFilteredCollectionProviderInterface<AdminDocument>
 */
final readonly class DocumentProvider implements AdminFilteredCollectionProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AuthorizationCheckerInterface $authorizationChecker,
        private AdminDocumentRepository $documentRepository,
        private FolderRepository $folderRepository,
        private AdminDocumentNormalizer $normalizer,
        private AdminPagination $pagination,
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

        $query = $context['filters'] ?? [];
        $filters = [];
        foreach (['search', 'mimeType', 'embedPlatform'] as $name) {
            if (null !== $value = AdminQueryFilters::string($query, $name)) {
                $filters[$name] = $value;
            }
        }
        foreach (['private', 'orphan', 'duplicate'] as $name) {
            if (null !== $value = AdminQueryFilters::boolean($query, $name)) {
                $filters[$name] = $value;
            }
        }
        // exists[folder]: filed in at least one folder, or in none.
        if (null !== $value = AdminQueryFilters::boolean(AdminQueryFilters::map($query, 'exists'), 'folder')) {
            $filters['hasFolder'] = $value;
        }
        if (null !== $folderId = AdminQueryFilters::string($query, 'folder')) {
            $folder = $this->folderRepository->find(AdminQueryFilters::id($folderId));
            if (null === $folder || !$this->authorizationChecker->isGranted(FolderVoter::READ, $folder)) {
                throw new NotFoundHttpException('Folder not found.');
            }
            // Documents of its sub-folders too, as in the back-office.
            $filters['folders'] = [(int) $folder->getId(), ...array_map(intval(...), $this->folderRepository->findAllChildrenIdFromFolder($folder))];
        }

        return $this->pagination->paginateQuery(
            $this->documentRepository->createAdminListQueryBuilder(
                // CustomFormAnswerVoter::READ of Core only needs this role, for every answer.
                $this->authorizationChecker->isGranted('ROLE_ACCESS_CUSTOMFORMS'),
                $filters,
                AdminQueryFilters::order($query, AdminDocumentRepository::ORDER_FIELDS, 'Documents'),
            ),
            fn (Document $document) => $this->normalizer->toResource($document),
            $operation,
            $context,
        );
    }
}
