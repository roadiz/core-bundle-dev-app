<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminCapabilities;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\ApiBundle\RoadizApiBundle;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

/**
 * `GET /api/admin/capabilities[?node={id}]`: subject-less attributes, or node attributes on a
 * node, voted for the current token. A node the actor cannot read is a 404 (not revealed).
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

    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AuthorizationCheckerInterface $authorizationChecker,
        private RoleHierarchyInterface $roleHierarchy,
        private AdminNodeRepository $nodeRepository,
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
            array_values($this->roleHierarchy->getReachableRoleNames($user->getRoles())),
            $node?->getId(),
            $attributes,
        );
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
