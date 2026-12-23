<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Node;

use RZ\Roadiz\ApiBundle\Admin\Resource\AdminPlacementInput;
use RZ\Roadiz\ApiBundle\Admin\State\AdminReferences;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Model\PositionPlacement;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Node ids of a write body: a node the user may read (NodeVoter::READ, chroot included), else a 404, so that a node
 * outside the user's scope is not revealed.
 */
final readonly class AdminNodeReferences
{
    public function __construct(
        private AdminNodeRepository $nodeRepository,
        private AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    /**
     * @throws NotFoundHttpException when the node does not exist or is not readable
     */
    public function get(int $id): Node
    {
        return AdminReferences::readable($this->authorizationChecker, NodeVoter::READ, $this->nodeRepository->find($id), \sprintf('Node %d not found.', $id));
    }

    /**
     * Where to put a new node among its siblings, null when not given.
     *
     * @throws NotFoundHttpException when the sibling does not exist or is not readable
     */
    public function placement(?AdminPlacementInput $placement): ?PositionPlacement
    {
        $sibling = null !== $placement?->sibling ? $this->get($placement->sibling) : null;

        return match ($placement?->position) {
            null => null,
            PositionPlacement::FIRST => PositionPlacement::first(),
            PositionPlacement::BEFORE => PositionPlacement::before($sibling ?? throw new \LogicException('Validated sibling.')),
            PositionPlacement::AFTER => PositionPlacement::after($sibling ?? throw new \LogicException('Validated sibling.')),
            default => PositionPlacement::last(),
        };
    }
}
