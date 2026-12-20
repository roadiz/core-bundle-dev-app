<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Behavior\Fixtures\State;

use RZ\Roadiz\ApiBundle\Tests\Behavior\Fixtures\Entity\BehaviorGadget;
use RZ\Roadiz\ApiBundle\Tests\Behavior\Fixtures\Entity\BehaviorThing;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * READ: back-office users; EDIT: ROLE_ACCESS_TAGS (the `editor` persona).
 *
 * @extends Voter<'READ'|'EDIT', BehaviorThing|BehaviorGadget>
 */
final class BehaviorThingVoter extends Voter
{
    public function __construct(
        private readonly AccessDecisionManagerInterface $accessDecisionManager,
    ) {
    }

    #[\Override]
    protected function supports(string $attribute, mixed $subject): bool
    {
        return ($subject instanceof BehaviorThing || $subject instanceof BehaviorGadget) && \in_array($attribute, ['READ', 'EDIT'], true);
    }

    #[\Override]
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        return $this->accessDecisionManager->decide($token, ['READ' === $attribute ? 'ROLE_BACKEND_USER' : 'ROLE_ACCESS_TAGS']);
    }
}
