<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use RZ\Roadiz\ApiBundle\Admin\Node\ProposedChildTypes;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNodeTypeParents;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use RZ\Roadiz\CoreBundle\Node\ChildTypePolicy;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `GET /api/admin/node_types/{name}/parents`: node-types whose `children-nodes` fields propose the
 * node-type (ProposedChildTypes, fields filtered by NodeTypeFieldVoter::VIEW) and allow it
 * (ChildTypePolicy, `allowedChildren`), and whether the actor may create at the root. Null (404) for an unknown node-type.
 *
 * @implements ProviderInterface<AdminNodeTypeParents>
 *
 * @internal
 */
final readonly class NodeTypeParentsProvider implements ProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private DecoratedNodeTypes $nodeTypes,
        private ProposedChildTypes $proposedChildTypes,
        private ChildTypePolicy $childTypePolicy,
        private AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ?AdminNodeTypeParents
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $this->adminAuthentication->getUser();

        $name = $uriVariables['name'] ?? null;
        $nodeType = \is_string($name) ? $this->nodeTypes->get($name) : null;
        // The bag is also keyed by node-source class names.
        if (!$nodeType instanceof NodeType || $nodeType->getName() !== $name) {
            return null;
        }

        $parents = [];
        foreach ($this->nodeTypes->allSorted() as $parent) {
            if (
                \in_array($name, $this->proposedChildTypes->fieldDefaults($parent->getName()), true)
                && $this->childTypePolicy->isAllowedByNodeType($parent->getName(), $name)
            ) {
                $parents[] = $parent->getName();
            }
        }

        return new AdminNodeTypeParents(
            $nodeType,
            $name,
            $parents,
            !$this->adminAuthentication->isReadOnly() && $this->authorizationChecker->isGranted(NodeVoter::CREATE_AT_ROOT),
        );
    }
}
