<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use RZ\Roadiz\ApiBundle\Repository\AdminFolderRepository;
use RZ\Roadiz\ApiBundle\Repository\AdminTagRepository;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Loads folder and tag trees level by level (tree and export endpoints): one count and one
 * children query per level, children sorted by position then id, with their translations.
 * FolderVoter::READ and TagVoter::READ only need the role of the collection: children are not
 * filtered. A tree of more than `roadiz_api.admin.tree_max_nodes` items is a 422, refused
 * before its items are loaded.
 *
 * @internal
 */
final readonly class AdminLeafTreeLoader
{
    public function __construct(
        private AdminFolderRepository $folderRepository,
        private AdminTagRepository $tagRepository,
        #[Autowire(param: 'roadiz_api.admin.tree_max_nodes')]
        private int $maxNodes,
    ) {
    }

    /**
     * @param non-empty-list<Folder>|non-empty-list<Tag> $roots
     * @param int|null                                   $perPage  children loaded per item, null for all of them
     * @param string                                     $tooLarge how to get a smaller tree, appended to the 422 message
     *
     * @return array{array<int, list<Folder|Tag>>, array<int, int>} children by parent id, for the items
     *                                                              whose children are loaded, and children
     *                                                              count by item id, items without children omitted
     */
    public function load(array $roots, int $depth, ?int $perPage, string $tooLarge): array
    {
        $repository = $roots[0] instanceof Tag ? $this->tagRepository : $this->folderRepository;
        $total = \count($roots);
        $counts = [];
        /** @var array<int, list<Folder|Tag>> $children */
        $children = [];
        $level = $roots;
        for ($levelDepth = 0; [] !== $level; ++$levelDepth) {
            $levelCounts = $repository->countChildren(self::ids($level));
            $counts += $levelCounts;
            if ($levelDepth === $depth) {
                break;
            }

            $total += array_sum(array_map(fn (int $count) => min($count, $perPage ?? $count), $levelCounts));
            if ($total > $this->maxNodes) {
                throw new UnprocessableEntityHttpException(\sprintf('The tree has more than %d items: %s', $this->maxNodes, $tooLarge));
            }
            $children += array_fill_keys(self::ids($level), []);
            // Without a per-item cap, the bound checked above caps the children of each item.
            $level = $repository->findChildren(array_keys($levelCounts), $perPage ?? $this->maxNodes);
            foreach ($level as $child) {
                $children[(int) $child->getParent()?->getId()][] = $child;
            }
        }

        return [$children, $counts];
    }

    /**
     * @param array<Folder|Tag> $items
     *
     * @return list<int>
     */
    public static function ids(array $items): array
    {
        return array_values(array_map(fn (Folder|Tag $item) => (int) $item->getId(), $items));
    }
}
