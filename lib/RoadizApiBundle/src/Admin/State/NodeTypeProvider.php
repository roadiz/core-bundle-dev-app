<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use ApiPlatform\State\ProviderInterface;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNodeType;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNodeTypeField;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeTypeFieldVoter;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `GET /api/admin/node_types[/{name}]`: node-type schemas read from DecoratedNodeTypes (as the
 * back-office forms), sorted by name, each field filtered by NodeTypeFieldVoter::VIEW.
 *
 * @implements ProviderInterface<AdminNodeType>
 *
 * @internal
 */
final readonly class NodeTypeProvider implements ProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private DecoratedNodeTypes $nodeTypes,
        private AuthorizationCheckerInterface $authorizationChecker,
        private AdminPagination $pagination,
    ) {
    }

    /**
     * @return TraversablePaginator<AdminNodeType>|AdminNodeType|null
     */
    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TraversablePaginator|AdminNodeType|null
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $this->adminAuthentication->getUser();

        if ($operation instanceof CollectionOperationInterface) {
            return $this->pagination->paginateArray($this->nodeTypes->allSorted(), $this->toResource(...), $operation, $context);
        }

        $name = $uriVariables['name'] ?? null;
        $nodeType = \is_string($name) ? $this->nodeTypes->get($name) : null;
        // The bag is also keyed by node-source class names.
        if (!$nodeType instanceof NodeType || $nodeType->getName() !== $name) {
            return null;
        }

        return $this->toResource($nodeType);
    }

    private function toResource(NodeType $nodeType): AdminNodeType
    {
        $fields = [];
        foreach ($nodeType->getFields() as $field) {
            if ($field instanceof NodeTypeField && $this->authorizationChecker->isGranted(NodeTypeFieldVoter::VIEW, $field)) {
                $fields[] = AdminNodeTypeField::fromField($field);
            }
        }

        $sharedBlock = $nodeType->getSharedBlock();
        if (null !== $sharedBlock) {
            $sharedBlock = \in_array($sharedBlock['field'], array_column($fields, 'name'), true)
                ? ['field' => $sharedBlock['field'], 'container' => $sharedBlock['container'] ?? null]
                : null;
        }

        return new AdminNodeType(
            $nodeType,
            $nodeType->getName(),
            $nodeType->getDisplayName(),
            $nodeType->getDescription(),
            $nodeType->getColor(),
            $nodeType->isVisible(),
            $nodeType->isNodesVisibleByDefault(),
            $nodeType->getAllowedChildren(),
            $nodeType->isPublishable(),
            $nodeType->isReachable(),
            $nodeType->isHidingNodes(),
            $nodeType->isHidingNonReachableNodes(),
            $nodeType->isHighlighted(),
            $nodeType->isSearchable(),
            $nodeType->isAttributable(),
            $nodeType->getDefaultTtl(),
            $fields,
            $sharedBlock,
        );
    }
}
