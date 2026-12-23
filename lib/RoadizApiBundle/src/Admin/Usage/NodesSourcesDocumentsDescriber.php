<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Usage;

use Doctrine\ORM\QueryBuilder;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\NodesSourcesDocuments;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\CoreBundle\Reference\EntityReference;

/**
 * `nodes` usage group of a document: node-sources holding it in a document field
 * (NodesSourcesDocuments), of the nodes the actor may read (chroot), in the fields it may view, as
 * `{node, locale, title, field, hotspot, imageCropAlignment}` (the last two null unless the usage
 * overrides those of the document) sorted by node-source then field.
 *
 * @internal
 */
final readonly class NodesSourcesDocumentsDescriber implements AdminReferrerDescriberInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private NodeUsageScope $scope,
        private AdminNodeRepository $nodeRepository,
    ) {
    }

    #[\Override]
    public function getSourceClass(): string
    {
        return NodesSourcesDocuments::class;
    }

    #[\Override]
    public function getKey(): string
    {
        return 'nodes';
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Node-sources';
    }

    #[\Override]
    public function restrict(QueryBuilder $qb, string $alias, EntityReference $reference): ?string
    {
        $actor = $this->adminAuthentication->getActor();
        $fields = $this->scope->viewableFieldNames($actor, FieldType::DOCUMENTS_T);

        return $this->nodeRepository->restrictNodeSourceReferrers($qb, $alias, $this->scope->nodeIds($actor), $fields) ? $alias.'.id' : null;
    }

    #[\Override]
    public function describe(QueryBuilder $qb, string $alias, string $item, int $offset, int $limit): array
    {
        return $this->nodeRepository->describeNodeSourceReferrers($qb, $alias, $offset, $limit);
    }
}
