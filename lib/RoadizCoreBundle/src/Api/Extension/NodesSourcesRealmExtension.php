<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Api\Extension;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Extension\QueryItemExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use Doctrine\ORM\QueryBuilder;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use RZ\Roadiz\CoreBundle\Entity\RealmNode;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Realm\RealmResolverInterface;

/**
 * Excludes NodesSources gated by a DENY-behaviour Realm the current user
 * isn't granted, and blocks of nodes gated by a HIDE_BLOCKS one, mirroring
 * AttributeValueRealmExtension's filtering pattern.
 * DENY enforcement previously only ran on /web_response_by_path, leaking
 * realm-protected nodes through GET /api/nodes_sources, /api/pages/{id},
 * /api/articles, etc.
 */
final readonly class NodesSourcesRealmExtension implements QueryCollectionExtensionInterface, QueryItemExtensionInterface
{
    public function __construct(
        private RealmResolverInterface $realmResolver,
        private NodeTypes $nodeTypes,
        private string $generatedEntityNamespacePattern = '#^App\\\GeneratedEntity\\\NS(?:[a-zA-Z]+)$#',
    ) {
    }

    #[\Override]
    public function applyToCollection(
        QueryBuilder $queryBuilder,
        QueryNameGeneratorInterface $queryNameGenerator,
        string $resourceClass,
        ?Operation $operation = null,
        array $context = [],
    ): void {
        $this->addWhere($queryBuilder, $resourceClass);
    }

    #[\Override]
    public function applyToItem(
        QueryBuilder $queryBuilder,
        QueryNameGeneratorInterface $queryNameGenerator,
        string $resourceClass,
        array $identifiers,
        ?Operation $operation = null,
        array $context = [],
    ): void {
        $this->addWhere($queryBuilder, $resourceClass);
    }

    private function addWhere(QueryBuilder $queryBuilder, string $resourceClass): void
    {
        if (
            NodesSources::class !== $resourceClass
            && 0 === preg_match($this->generatedEntityNamespacePattern, $resourceClass)
        ) {
            return;
        }

        $deniedRealms = $this->realmResolver->getDeniedRealms();
        $deniedRealmIds = $this->getRealmIds($deniedRealms, RealmInterface::BEHAVIOUR_DENY);
        if ([] !== $deniedRealmIds) {
            $queryBuilder->andWhere($queryBuilder->expr()->notIn(
                'IDENTITY(o.node)',
                sprintf('SELECT IDENTITY(rn.node) FROM %s rn WHERE rn.realm IN (:deniedRealmIds)', RealmNode::class)
            ))->setParameter('deniedRealmIds', $deniedRealmIds);
        }

        /*
         * A web response hides the blocks of a node under a HIDE_BLOCKS realm the user
         * isn't granted: blocks (non-reachable node-types) must not be listed either.
         */
        $hidingBlocksRealmIds = $this->getRealmIds($deniedRealms, RealmInterface::BEHAVIOUR_HIDE_BLOCKS);
        $blockNodeTypeNames = array_map(
            fn (NodeType $nodeType) => $nodeType->getName(),
            $this->nodeTypes->allReachable(false)
        );
        if ([] === $hidingBlocksRealmIds || [] === $blockNodeTypeNames) {
            return;
        }

        $queryBuilder->andWhere($queryBuilder->expr()->notIn(
            'IDENTITY(o.node)',
            sprintf(
                'SELECT IDENTITY(hbrn.node) FROM %s hbrn INNER JOIN hbrn.node hbn WHERE hbrn.realm IN (:hidingBlocksRealmIds) AND hbn.nodeTypeName IN (:blockNodeTypeNames)',
                RealmNode::class
            )
        ))
            ->setParameter('hidingBlocksRealmIds', $hidingBlocksRealmIds)
            ->setParameter('blockNodeTypeNames', $blockNodeTypeNames);
    }

    /**
     * @param RealmInterface[] $realms
     */
    private function getRealmIds(array $realms, string $behaviour): array
    {
        return array_values(array_map(
            fn (RealmInterface $realm) => $realm->getId(),
            array_filter(
                $realms,
                fn (RealmInterface $realm) => $behaviour === $realm->getBehaviour()
            )
        ));
    }
}
