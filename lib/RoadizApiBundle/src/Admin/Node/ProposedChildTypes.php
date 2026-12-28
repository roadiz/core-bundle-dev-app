<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Node;

use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNodeTypeField;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeTypeFieldVoter;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Node-types proposed for the children of a node, as the back-office tree proposes them: the
 * defaults of the `children-nodes` fields of its node-type the actor may view
 * (NodeTypeFieldVoter::VIEW), then its stack types. A hint: `allowedChildren` is not applied
 * (ChildTypePolicy::isAllowed() tells the creatable ones), so that an empty list keeps meaning
 * "nothing proposed".
 *
 * @internal
 */
final readonly class ProposedChildTypes
{
    public function __construct(
        private DecoratedNodeTypes $nodeTypes,
        private AdminNodeRepository $nodeRepository,
        private AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    /**
     * @param array<int, string> $nodeTypes node-type names by node id
     *
     * @return array<int, list<string>> proposed node-type names by node id
     */
    public function forNodes(array $nodeTypes): array
    {
        $stackTypes = $this->nodeRepository->findStackTypeNames(array_keys($nodeTypes));
        $defaults = [];
        $proposed = [];
        foreach ($nodeTypes as $id => $nodeTypeName) {
            $defaults[$nodeTypeName] ??= $this->fieldDefaults($nodeTypeName);
            $proposed[$id] = array_values(array_unique([...$defaults[$nodeTypeName], ...$stackTypes[$id] ?? []]));
        }

        return $proposed;
    }

    /**
     * Defaults of the `children-nodes` fields of the node-type the actor may view.
     *
     * @return list<string>
     */
    public function fieldDefaults(string $nodeTypeName): array
    {
        $nodeType = $this->nodeTypes->get($nodeTypeName);
        $types = [];
        foreach ($nodeType instanceof NodeType ? $nodeType->getFields() : [] as $field) {
            if (
                $field instanceof NodeTypeField
                && FieldType::CHILDREN_T === $field->getType()
                && $this->authorizationChecker->isGranted(NodeTypeFieldVoter::VIEW, $field)
            ) {
                $types = [...$types, ...AdminNodeTypeField::fromField($field)->proposedNodeTypes ?? []];
            }
        }

        return $types;
    }
}
