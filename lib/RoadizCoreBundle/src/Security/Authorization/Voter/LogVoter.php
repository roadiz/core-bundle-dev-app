<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Security\Authorization\Voter;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Logger\Entity\Log;
use RZ\Roadiz\CoreBundle\Security\Authorization\Chroot\NodeChrootResolver;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Make access decisions on each log entry of the back-office history.
 *
 * READ on an entry of a node or a node-source requires NodeVoter::READ_LOGS on its node
 * (ROLE_ACCESS_NODES or ROLE_ACCESS_LOGS, inside the user chroot but not on it); when the node
 * or node-source no longer exists, ROLE_ACCESS_LOGS without chroot. READ on any other entry requires
 * ROLE_ACCESS_LOGS, or being its author (users see their own history).
 *
 * Log entries are never created, edited or deleted from the back-office.
 *
 * @extends Voter<'READ', Log>
 */
final class LogVoter extends Voter
{
    public const string READ = 'READ';

    public function __construct(
        private readonly AccessDecisionManagerInterface $accessDecisionManager,
        private readonly NodeChrootResolver $chrootResolver,
        private readonly ManagerRegistry $managerRegistry,
    ) {
    }

    #[\Override]
    public function supportsAttribute(string $attribute): bool
    {
        return self::READ === $attribute;
    }

    #[\Override]
    public function supportsType(string $subjectType): bool
    {
        return is_a($subjectType, Log::class, true);
    }

    #[\Override]
    protected function supports(string $attribute, mixed $subject): bool
    {
        return $this->supportsAttribute($attribute) && $subject instanceof Log;
    }

    #[\Override]
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $entityClass = $subject->getEntityClass();
        if (null !== $entityClass && (is_a($entityClass, Node::class, true) || is_a($entityClass, NodesSources::class, true))) {
            return $this->canReadNodeLog($subject, $entityClass, $token, $vote);
        }

        if ($this->accessDecisionManager->decide($token, ['ROLE_ACCESS_LOGS'])) {
            return true;
        }

        $user = $token->getUser();
        if ($user instanceof User && null !== $subject->getUserId() && (string) $user->getId() === (string) $subject->getUserId()) {
            $vote?->addReason('Users can see their own history.');

            return true;
        }

        $vote?->addReason('You must be granted with ROLE_ACCESS_LOGS, or be the author of this entry.');

        return false;
    }

    private function canReadNodeLog(Log $log, string $entityClass, TokenInterface $token, ?Vote $vote): bool
    {
        $node = $this->findNode($entityClass, $log->getEntityId());
        if (null !== $node) {
            if (!$this->accessDecisionManager->decide($token, [NodeVoter::READ_LOGS], $node)) {
                $vote?->addReason('You cannot read the logs of this node.');

                return false;
            }

            return true;
        }

        // The node or node-source no longer exists: its place in the user chroot cannot be checked.
        if (!$this->accessDecisionManager->decide($token, ['ROLE_ACCESS_LOGS'])) {
            $vote?->addReason('You must be granted with ROLE_ACCESS_LOGS.');

            return false;
        }
        if (null !== $this->chrootResolver->getChroot($token->getUser())) {
            $vote?->addReason('The node or node-source of this entry no longer exists and you have a chroot.');

            return false;
        }

        return true;
    }

    private function findNode(string $entityClass, int|string|null $entityId): ?Node
    {
        if (null === $entityId) {
            return null;
        }
        if (is_a($entityClass, Node::class, true)) {
            return $this->managerRegistry->getRepository(Node::class)->find($entityId);
        }

        return $this->managerRegistry->getRepository(NodesSources::class)->find($entityId)?->getNode();
    }
}
