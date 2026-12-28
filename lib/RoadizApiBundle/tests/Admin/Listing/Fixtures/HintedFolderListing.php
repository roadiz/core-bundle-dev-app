<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Admin\Listing\Fixtures;

use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use RZ\Roadiz\ApiBundle\Admin\Listing\AbstractQueryBuilderListing;
use RZ\Roadiz\ApiBundle\Admin\Listing\AdminFacetedListingInterface;
use RZ\Roadiz\ApiBundle\Admin\Listing\QueryBuilderFacetsTrait;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Repository\FolderRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;

/**
 * Folders whose name starts with a prefix, only the visible ones with the VisibleFolderWalker hint.
 */
final readonly class HintedFolderListing extends AbstractQueryBuilderListing implements AdminFacetedListingInterface
{
    use QueryBuilderFacetsTrait;

    public function __construct(
        private FolderRepository $repository,
        private string $prefix,
        private bool $hint,
    ) {
    }

    #[\Override]
    public static function getResourceClass(): string
    {
        return Folder::class;
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Folders';
    }

    #[\Override]
    public function getDescription(): string
    {
        return 'Folders.';
    }

    #[\Override]
    public function getFilters(): array
    {
        return [];
    }

    #[\Override]
    public function isGranted(Actor $actor): bool
    {
        return true;
    }

    #[\Override]
    public function row(object|array $item): array
    {
        \assert($item instanceof Folder);

        return ['id' => (int) $item->getId(), 'label' => $item->getFolderName()];
    }

    #[\Override]
    protected function createQueryBuilder(Actor $actor, array $query): QueryBuilder
    {
        return $this->repository->createQueryBuilder('f')
            ->andWhere('f.folderName LIKE :prefix')
            ->setParameter('prefix', $this->prefix.'%')
            ->addOrderBy('f.id');
    }

    #[\Override]
    protected function createQuery(QueryBuilder $queryBuilder): Query
    {
        $query = parent::createQuery($queryBuilder);

        return $this->hint ? $query->setHint(Query::HINT_CUSTOM_OUTPUT_WALKER, VisibleFolderWalker::class) : $query;
    }

    private function facetItem(): string
    {
        return 'f.id';
    }

    private function facetExpressions(): array
    {
        return ['visible' => ['value' => 'f.visible', 'cast' => boolval(...)]];
    }
}
