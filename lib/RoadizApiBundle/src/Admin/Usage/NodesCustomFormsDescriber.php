<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Usage;

use Doctrine\ORM\QueryBuilder;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\NodesCustomForms;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\CoreBundle\Reference\EntityReference;

/**
 * `nodes` usage group of a custom form: nodes holding it in a `custom-forms` field
 * (NodesCustomForms), among the nodes the actor may read (chroot), in the fields it may view, as
 * `{node, nodeName, title, field}` sorted by node then field.
 *
 * @internal
 */
final readonly class NodesCustomFormsDescriber implements AdminReferrerDescriberInterface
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
        return NodesCustomForms::class;
    }

    #[\Override]
    public function getKey(): string
    {
        return 'nodes';
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Nodes';
    }

    #[\Override]
    public function restrict(QueryBuilder $qb, string $alias, EntityReference $reference): ?string
    {
        $actor = $this->adminAuthentication->getActor();
        $fields = $this->scope->viewableFieldNames($actor, FieldType::CUSTOM_FORMS_T);

        return $this->nodeRepository->restrictNodeReferrers($qb, $alias, 'node', $this->scope->nodeIds($actor), $fields) ? $alias.'.id' : null;
    }

    #[\Override]
    public function describe(QueryBuilder $qb, string $alias, string $item, int $offset, int $limit): array
    {
        return $this->nodeRepository->describeNodeReferrers($qb, $alias, true, $offset, $limit);
    }
}
