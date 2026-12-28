<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Search;

use RZ\Roadiz\ApiBundle\Admin\Usage\NodeUsageScope;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\CoreBundle\NodeType\NodeTypeClassLocator;

/**
 * `nodes_sources` search group: node-sources whose title or one of their text fields (string,
 * text, markdown, rich text, email) contains the searched text, of the nodes the actor may read
 * (NodeVoter::READ: ROLE_ACCESS_NODES and chroot, deleted nodes excluded as `/api/admin/nodes`),
 * in the fields it may view (NodeTypeFieldVoter::VIEW). Filters: `nodeTypes`, `locale`, `under`,
 * `statuses`.
 *
 * @internal
 */
final readonly class NodesSourcesSearchContributor implements AdminSearchContributorInterface
{
    private const array TYPES = [FieldType::STRING_T, FieldType::TEXT_T, FieldType::MARKDOWN_T, FieldType::RICHTEXT_T, FieldType::EMAIL_T];

    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private NodeUsageScope $scope,
        private AdminNodeRepository $nodeRepository,
        private NodeTypeClassLocator $classLocator,
    ) {
    }

    #[\Override]
    public function getKey(): string
    {
        return 'nodes_sources';
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Node-sources';
    }

    #[\Override]
    public function search(AdminSearchQuery $query, int $offset, int $limit): array
    {
        $actor = $this->adminAuthentication->getActor();
        $scope = $this->scope->nodeIds($actor, $query->under);
        if ([] === $scope) {
            return [[], 0];
        }

        $fields = [];
        $viewable = $this->scope->viewableFields($actor, fn (NodeTypeField $field) => \in_array($field->getType(), self::TYPES, true)
            && (null === $query->nodeTypes || \in_array($field->getNodeTypeName(), $query->nodeTypes, true)));
        foreach ($viewable as $field) {
            $fields[$field->getNodeTypeName()]['class'] ??= $this->classLocator->getSourceEntityFullQualifiedClassName($field->getNodeType());
            $fields[$field->getNodeTypeName()]['fields'][$field->getName()] = $field->getVarName();
        }

        return $this->nodeRepository->searchNodesSources($query->search, $scope, $fields, array_filter([
            'nodeTypes' => $query->nodeTypes,
            'locale' => $query->locale,
            'statuses' => $query->statuses,
        ], fn (mixed $value) => null !== $value), $offset, $limit);
    }
}
