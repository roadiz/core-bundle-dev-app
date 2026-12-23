<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Usage;

use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\CoreBundle\Node\NodeOffspringResolverInterface;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Chroot\NodeChrootResolver;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeTypeFieldVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;

/**
 * What the usage and search contributors listing nodes may show, applied in their queries: the nodes of
 * NodeVoter::READ (ROLE_ACCESS_NODES, inside the actor's chroot, every status) and the node-type
 * fields of NodeTypeFieldVoter::VIEW.
 *
 * @internal
 */
final readonly class NodeUsageScope
{
    public function __construct(
        private ActorAuthorizationChecker $authorizationChecker,
        private NodeChrootResolver $chrootResolver,
        private NodeOffspringResolverInterface $offspringResolver,
        private DecoratedNodeTypes $nodeTypes,
    ) {
    }

    /**
     * Ids of the nodes the actor may read: null for every node, an empty list for none.
     *
     * @param Node|null $under restricts the nodes to its subtree (itself included); it must be
     *                         readable (NodeVoter::READ), hence inside the chroot
     *
     * @return list<int>|null
     */
    public function nodeIds(Actor $actor, ?Node $under = null): ?array
    {
        if (!$this->authorizationChecker->isGranted($actor, NodeVoter::SEARCH)) {
            return [];
        }
        $root = $under ?? $this->chrootResolver->getChroot($actor->token?->getUser());

        return null !== $root ? array_values($this->offspringResolver->getAllOffspringIds($root)) : null;
    }

    /**
     * Node-type fields accepted by the filter that the actor may view.
     *
     * @param callable(NodeTypeField): bool $filter
     *
     * @return list<NodeTypeField>
     */
    public function viewableFields(Actor $actor, callable $filter): array
    {
        $fields = [];
        foreach ($this->nodeTypes->all() as $nodeType) {
            foreach ($nodeType->getFields() as $field) {
                if ($field instanceof NodeTypeField && $filter($field) && $this->authorizationChecker->isGranted($actor, NodeTypeFieldVoter::VIEW, $field)) {
                    $fields[] = $field;
                }
            }
        }

        return $fields;
    }

    /**
     * Names of the fields of this type the actor may view.
     *
     * @return array<string, list<string>> field names by node-type name
     */
    public function viewableFieldNames(Actor $actor, FieldType $type): array
    {
        $names = [];
        foreach ($this->viewableFields($actor, fn (NodeTypeField $field) => $type === $field->getType()) as $field) {
            $names[$field->getNodeTypeName()][] = $field->getName();
        }

        return $names;
    }

    /**
     * Names of the fields declared by the `sharedBlock` key of node-types that the actor may view.
     *
     * @return array<string, list<string>> field names (one) by placement node-type name
     */
    public function sharedBlockFieldNames(Actor $actor): array
    {
        $names = [];
        foreach ($this->nodeTypes->all() as $nodeType) {
            $field = $nodeType->getFieldByName($nodeType->getSharedBlock()['field'] ?? '');
            if (null !== $field && $this->authorizationChecker->isGranted($actor, NodeTypeFieldVoter::VIEW, $field)) {
                $names[$nodeType->getName()] = [$field->getName()];
            }
        }

        return $names;
    }
}
