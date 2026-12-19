<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Node;

use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\CoreBundle\Entity\Node;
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
        $node = $this->nodeRepository->find($id);
        if (null === $node || !$this->authorizationChecker->isGranted(NodeVoter::READ, $node)) {
            throw new NotFoundHttpException(\sprintf('Node %d not found.', $id));
        }

        return $node;
    }
}
