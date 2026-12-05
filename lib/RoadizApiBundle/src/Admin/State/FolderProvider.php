<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminFolder;
use RZ\Roadiz\ApiBundle\Repository\AdminFolderRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\FolderVoter;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `GET /api/admin/folders[/{id}]`: document folders; the item is null (404) unless
 * FolderVoter::READ is granted. Filters: `search`, `parent`, `order[…]`.
 *
 * @implements AdminFilteredCollectionProviderInterface<AdminFolder>
 */
final readonly class FolderProvider implements AdminFilteredCollectionProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AuthorizationCheckerInterface $authorizationChecker,
        private AdminFolderRepository $folderRepository,
        private AdminPagination $pagination,
    ) {
    }

    /**
     * @return TraversablePaginator<AdminFolder>|AdminFolder|null
     */
    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TraversablePaginator|AdminFolder|null
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $this->adminAuthentication->getUser();

        if (!$operation instanceof CollectionOperationInterface) {
            $id = AdminQueryFilters::itemId($uriVariables['id'] ?? null);
            $folder = null !== $id ? $this->folderRepository->find($id) : null;

            return null !== $folder && $this->authorizationChecker->isGranted(FolderVoter::READ, $folder) ? AdminFolder::fromEntity($folder) : null;
        }

        $query = $context['filters'] ?? [];
        $filters = [];
        if (null !== $search = AdminQueryFilters::string($query, 'search')) {
            $filters['search'] = $search;
        }
        if (null !== $parent = AdminQueryFilters::string($query, 'parent')) {
            $filters['parent'] = AdminQueryFilters::id($parent);
        }

        return $this->pagination->paginateQuery(
            $this->folderRepository->createAdminListQueryBuilder($filters, AdminQueryFilters::order($query, AdminFolderRepository::ORDER_FIELDS, 'Folders')),
            AdminFolder::fromEntity(...),
            $operation,
            $context,
        );
    }
}
