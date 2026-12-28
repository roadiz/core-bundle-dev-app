<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Api\TreeWalker\Definition;

use Doctrine\ORM\QueryBuilder;
use RZ\Roadiz\CoreBundle\Api\TreeWalker\NodeSourceWalkerContext;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use RZ\Roadiz\CoreBundle\Repository\EntityRepository;
use RZ\Roadiz\CoreBundle\Repository\NodesSourcesRepository;

trait NodeSourceDefinitionTrait
{
    /**
     * @return array<NodeType> $nodeTypes
     */
    abstract protected function getNodeTypes(NodeTypes $nodeTypesBag): array;

    protected function getQueryBuilder(
        NodesSources $parent,
        bool $onlyVisible = true,
    ): QueryBuilder {
        if (!$this->context instanceof NodeSourceWalkerContext) {
            throw new \InvalidArgumentException('Context should be instance of '.NodeSourceWalkerContext::class);
        }

        $nodeTypes = $this->getNodeTypes($this->context->getNodeTypesBag());
        if (1 === count($nodeTypes)) {
            $nodeType = array_shift($nodeTypes);
            $entityName = $this->context->getNodeTypeClassLocator()->getSourceEntityFullQualifiedClassName($nodeType);
        } else {
            $entityName = NodesSources::class;
        }

        /** @var NodesSourcesRepository $repository */
        $repository = $this->context->getRepository($entityName);

        $alias = 'o';
        $qb = $repository->alterQueryBuilderWithAuthorizationChecker(
            $repository->createQueryBuilder($alias),
            $alias
        );
        $repository->joinNodeOnce($qb, $alias);
        // Same realm rules as every other node-source read: children_count follows
        if ($this->context->isRealmFiltered()) {
            $repository->filterByDeniedRealms($qb);
        }
        $qb->select([$alias, EntityRepository::NODE_ALIAS, 'ua'])
            // Fetch-join URL aliases: URL generation would load them once per walker item
            ->leftJoin($alias.'.urlAliases', 'ua')
            ->andWhere(EntityRepository::NODE_ALIAS.'.parent = :parent')
            ->andWhere($alias.'.translation = :translation')
            ->addOrderBy(EntityRepository::NODE_ALIAS.'.position', 'ASC')
            ->setParameter('parent', $parent->getNode())
            ->setParameter('translation', $parent->getTranslation());

        if ($onlyVisible) {
            $qb->andWhere(EntityRepository::NODE_ALIAS.'.visible = :visible')
                ->setParameter('visible', true);
        }
        if (NodesSources::class === $entityName) {
            $qb->andWhere($qb->expr()->orX(
                ...array_values(array_map(
                    fn (NodeType $nodeType) => $qb->expr()->isInstanceOf($alias, $this->context->getNodeTypeClassLocator()->getSourceEntityFullQualifiedClassName($nodeType)),
                    $nodeTypes
                ))
            ));
        }

        return $qb;
    }
}
