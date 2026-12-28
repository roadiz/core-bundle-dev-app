<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminFolder;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminFolderTreeNode;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminTag;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminTagTreeNode;
use RZ\Roadiz\ApiBundle\Repository\AdminFolderRepository;
use RZ\Roadiz\ApiBundle\Repository\AdminTagRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\FolderVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\TagVoter;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Folder and tag trees: `GET /api/admin/folders/tree` and `GET /api/admin/tags/tree` (root items,
 * paginated, sorted by position then id), `GET /api/admin/folders/{id}/tree` and
 * `GET /api/admin/tags/{id}/tree` (null, so 404, unless FolderVoter::READ or TagVoter::READ is
 * granted). Items come with their children down to `depth` (default 1), at most
 * `childrenPerPage` (default 50) per item; `childrenNext` links the next page of the children
 * listing (`/api/admin/folders?parent=`, `/api/admin/tags?parent=`) of a partial level. These
 * voters only need the role of the collection: children are not filtered. A tree of more than
 * `roadiz_api.admin.tree_max_nodes` items is a 422, refused before its items are loaded.
 *
 * @implements AdminFilteredCollectionProviderInterface<AdminFolderTreeNode|AdminTagTreeNode>
 *
 * @internal
 */
final readonly class LeafTreeProvider implements AdminFilteredCollectionProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AuthorizationCheckerInterface $authorizationChecker,
        private AdminFolderRepository $folderRepository,
        private AdminTagRepository $tagRepository,
        private AdminPagination $pagination,
        private UrlGeneratorInterface $urlGenerator,
        private AdminLeafTreeLoader $treeLoader,
    ) {
    }

    /**
     * @return TraversablePaginator<AdminFolderTreeNode|AdminTagTreeNode>|AdminFolderTreeNode|AdminTagTreeNode|null
     */
    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TraversablePaginator|AdminFolderTreeNode|AdminTagTreeNode|null
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $this->adminAuthentication->getUser();
        $filters = $context['filters'] ?? [];
        $depth = AdminQueryFilters::integer($filters, 'depth', 1, 0, 999999);
        $perPage = AdminQueryFilters::integer($filters, 'childrenPerPage', NodeTreeProvider::CHILDREN_PER_PAGE, 1, NodeTreeProvider::MAX_CHILDREN_PER_PAGE);
        $repository = AdminTagTreeNode::class === $operation->getClass() ? $this->tagRepository : $this->folderRepository;

        if (!$operation instanceof CollectionOperationInterface) {
            $id = AdminQueryFilters::itemId($uriVariables['id'] ?? null);
            $root = null !== $id ? $repository->find($id) : null;
            $readable = match (true) {
                $root instanceof Folder => $this->authorizationChecker->isGranted(FolderVoter::READ, $root),
                $root instanceof Tag => $this->authorizationChecker->isGranted(TagVoter::READ, $root),
                default => false,
            };

            return $readable && null !== $root ? $this->build([$root], $depth, $perPage)[0] : null;
        }

        $roots = $this->pagination->paginateQuery(
            $repository->createAdminListQueryBuilder(['root' => true], ['position' => 'ASC']),
            fn (Folder|Tag $root) => $root,
            $operation,
            $context,
        );

        return new TraversablePaginator(
            new \ArrayIterator($this->build(iterator_to_array($roots, false), $depth, $perPage)),
            $roots->getCurrentPage(),
            $roots->getItemsPerPage(),
            $roots->getTotalItems(),
        );
    }

    /**
     * @param non-empty-list<Folder>|non-empty-list<Tag>|list<never> $roots
     *
     * @return list<AdminFolderTreeNode|AdminTagTreeNode>
     */
    private function build(array $roots, int $depth, int $perPage): array
    {
        if ([] === $roots) {
            return [];
        }
        [$children, $counts] = $this->treeLoader->load(
            $roots,
            $depth,
            $perPage,
            'lower "depth" or "childrenPerPage", or list children with the "parent" filter.',
        );

        return array_map(fn (Folder|Tag $root) => $this->toResource($root, $children, $counts, $perPage), $roots);
    }

    /**
     * @param array<int, list<Folder|Tag>> $children
     * @param array<int, int>              $counts
     */
    private function toResource(Folder|Tag $item, array $children, array $counts, int $perPage): AdminFolderTreeNode|AdminTagTreeNode
    {
        $id = (int) $item->getId();
        $count = $counts[$id] ?? 0;
        // Next children page: page 1 when no child is loaded, page 2 after the first loaded page.
        $nextPage = match (true) {
            0 === $count => null,
            !isset($children[$id]) => 1,
            \count($children[$id]) < $count => 2,
            default => null,
        };
        $loaded = isset($children[$id])
            ? array_map(fn (Folder|Tag $child) => $this->toResource($child, $children, $counts, $perPage), $children[$id])
            : null;
        $next = null !== $nextPage
            ? $this->urlGenerator->generate(
                $item instanceof Tag ? 'admin_tags_get_collection' : 'admin_folders_get_collection',
                ['parent' => $id, 'order' => ['position' => 'asc'], 'page' => $nextPage, 'itemsPerPage' => $perPage],
            )
            : null;

        if ($item instanceof Tag) {
            /** @var list<AdminTagTreeNode>|null $tagChildren children of a tag are tags */
            $tagChildren = $loaded;

            return new AdminTagTreeNode(
                $item, $id, $item->getTagName(), AdminTag::nameOf($item), AdminTag::nameLocaleOf($item), $item->getColor(), $item->isVisible(),
                $item->isLocked(), $item->getPosition(), $count, $tagChildren, $next,
            );
        }

        /** @var list<AdminFolderTreeNode>|null $folderChildren children of a folder are folders */
        $folderChildren = $loaded;

        return new AdminFolderTreeNode(
            $item, $id, $item->getFolderName(), AdminFolder::nameOf($item), AdminFolder::nameLocaleOf($item), $item->getColor(), $item->isVisible(),
            $item->isLocked(), $item->getPosition(), $count, $folderChildren, $next,
        );
    }
}
