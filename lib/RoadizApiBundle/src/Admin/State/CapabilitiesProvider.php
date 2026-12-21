<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use RZ\Roadiz\ApiBundle\Admin\Extension\AdminExtensions;
use RZ\Roadiz\ApiBundle\Admin\Node\ProposedChildTypes;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminCapabilities;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\ApiBundle\RoadizApiBundle;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use RZ\Roadiz\CoreBundle\Node\ChildTypePolicy;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

/**
 * `GET /api/admin/capabilities[?node={id}]`: subject-less attributes, or node attributes on a
 * node, voted for the current token, and what it may create there. A node the actor cannot read
 * is a 404 (not revealed).
 *
 * @implements ProviderInterface<AdminCapabilities>
 */
final readonly class CapabilitiesProvider implements ProviderInterface
{
    /** Attribute => whether it grants a write. */
    private const array ATTRIBUTES = [
        NodeVoter::SEARCH => false,
        NodeVoter::READ_AT_ROOT => false,
        NodeVoter::CREATE_AT_ROOT => true,
    ];

    /** Node attribute => whether it grants a write. */
    private const array NODE_ATTRIBUTES = [
        NodeVoter::READ => false,
        NodeVoter::READ_LOGS => false,
        NodeVoter::CREATE => true,
        NodeVoter::DUPLICATE => true,
        NodeVoter::EDIT_CONTENT => true,
        NodeVoter::EDIT_BASE_CONTENT => true,
        NodeVoter::EDIT_SETTING => true,
        NodeVoter::EDIT_STATUS => true,
        NodeVoter::EDIT_TAGS => true,
        NodeVoter::EDIT_REALMS => true,
        NodeVoter::EDIT_ATTRIBUTE => true,
        NodeVoter::DELETE => true,
        NodeVoter::PUBLISH => true,
        NodeVoter::UNPUBLISH => true,
        NodeVoter::ARCHIVE => true,
        NodeVoter::UNDELETE => true,
        NodeVoter::MOVE => true,
        NodeVoter::EDIT_HOME => true,
        NodeVoter::TRANSTYPE => true,
        NodeVoter::TRANSLATE => true,
    ];

    /**
     * Entities created without a parent => role required by their creation (the managers of
     * Core, at root for tags and folders).
     */
    private const array CREATABLE_ENTITIES = [
        'attribute_groups' => 'ROLE_ACCESS_ATTRIBUTES',
        'attributes' => 'ROLE_ACCESS_ATTRIBUTES',
        'custom_forms' => 'ROLE_ACCESS_CUSTOMFORMS',
        'documents' => 'ROLE_ACCESS_DOCUMENTS',
        'folders' => 'ROLE_ACCESS_DOCUMENTS',
        'groups' => 'ROLE_ACCESS_GROUPS',
        'node_type_decorators' => 'ROLE_ACCESS_NODETYPES',
        'realms' => 'ROLE_ACCESS_REALMS',
        'setting_groups' => 'ROLE_ACCESS_SETTINGS',
        'settings' => 'ROLE_ACCESS_SETTINGS',
        'tags' => 'ROLE_ACCESS_TAGS',
        'translations' => 'ROLE_ACCESS_TRANSLATIONS',
        'users' => 'ROLE_ACCESS_USERS',
        'webhooks' => 'ROLE_ACCESS_WEBHOOKS',
    ];

    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AuthorizationCheckerInterface $authorizationChecker,
        private RoleHierarchyInterface $roleHierarchy,
        private AdminNodeRepository $nodeRepository,
        private DecoratedNodeTypes $nodeTypes,
        private ProposedChildTypes $proposedChildTypes,
        private ChildTypePolicy $childTypePolicy,
        private AdminExtensions $adminExtensions,
    ) {
    }

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): AdminCapabilities
    {
        $user = $this->adminAuthentication->getUser();
        $readOnly = $this->adminAuthentication->isReadOnly();
        $node = $this->getNode($context['filters']['node'] ?? null);
        $attributes = [];
        foreach (null !== $node ? self::NODE_ATTRIBUTES : self::ATTRIBUTES as $attribute => $write) {
            $attributes[$attribute] = !($write && $readOnly) && $this->authorizationChecker->isGranted($attribute, $node);
        }

        return new AdminCapabilities(
            $user,
            RoadizApiBundle::API_VERSION,
            // Like `creatable.entities`: created without a parent, so nothing under a node.
            $this->adminExtensions->describe($this->adminAuthentication->getActor(), !$readOnly && null === $node),
            array_values($this->roleHierarchy->getReachableRoleNames($this->adminAuthentication->getRoleNames())),
            $node?->getId(),
            $attributes,
            $readOnly ? ['nodeTypes' => [], 'entities' => []] : $this->creatable($node),
        );
    }

    /**
     * Node-types and entities the actor may create: at the root, the visible node-types (as the
     * back-office creation form) and the entities of CREATABLE_ENTITIES; under a node, the
     * node-types proposed for its children (as the back-office tree) its node-type allows
     * (ChildTypePolicy), empty when none.
     *
     * @return array{nodeTypes: list<string>, entities: list<string>}
     */
    private function creatable(?Node $node): array
    {
        $nodeTypes = match (true) {
            null !== $node => $this->authorizationChecker->isGranted(NodeVoter::CREATE, $node)
                ? array_values(array_filter(
                    $this->proposedChildTypes->forNodes([(int) $node->getId() => $node->getNodeTypeName()])[(int) $node->getId()],
                    fn (string $name) => $this->childTypePolicy->isAllowed($node, $name),
                ))
                : [],
            $this->authorizationChecker->isGranted(NodeVoter::CREATE_AT_ROOT) => array_map(fn (NodeType $nodeType) => $nodeType->getName(), $this->nodeTypes->allVisible()),
            default => [],
        };
        sort($nodeTypes);

        return [
            'nodeTypes' => $nodeTypes,
            'entities' => null !== $node ? [] : array_keys(array_filter(self::CREATABLE_ENTITIES, fn (string $role) => $this->authorizationChecker->isGranted($role))),
        ];
    }

    private function getNode(mixed $id): ?Node
    {
        if (null === $id) {
            return null;
        }
        if (!\is_string($id) || 1 !== preg_match('/^[1-9]\d*$/', $id)) {
            throw new BadRequestHttpException('"node" must be a node id.');
        }
        $node = $this->nodeRepository->find((int) $id);
        if (null === $node || !$this->authorizationChecker->isGranted(NodeVoter::READ, $node)) {
            throw new NotFoundHttpException('Node not found.');
        }

        return $node;
    }
}
