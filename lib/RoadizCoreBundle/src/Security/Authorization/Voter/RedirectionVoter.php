<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Security\Authorization\Voter;

use RZ\Roadiz\CoreBundle\Entity\Redirection;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Make access decisions on each redirection action, from the ROLE_ACCESS_REDIRECTIONS role.
 *
 * CREATE is voted on the redirection to create: listing redirections or opening the creation
 * form has no subject and requires ROLE_ACCESS_REDIRECTIONS.
 * The node-source a redirection points to is not checked.
 *
 * @extends Voter<'READ'|'CREATE'|'EDIT'|'DELETE', Redirection>
 */
final class RedirectionVoter extends Voter
{
    public const string READ = 'READ';
    public const string CREATE = 'CREATE';
    public const string EDIT = 'EDIT';
    public const string DELETE = 'DELETE';

    private const array ATTRIBUTES = [
        self::READ,
        self::CREATE,
        self::EDIT,
        self::DELETE,
    ];

    public function __construct(
        private readonly AccessDecisionManagerInterface $accessDecisionManager,
    ) {
    }

    #[\Override]
    public function supportsAttribute(string $attribute): bool
    {
        return \in_array($attribute, self::ATTRIBUTES, true);
    }

    #[\Override]
    public function supportsType(string $subjectType): bool
    {
        return is_a($subjectType, Redirection::class, true);
    }

    #[\Override]
    protected function supports(string $attribute, mixed $subject): bool
    {
        return $this->supportsAttribute($attribute) && $subject instanceof Redirection;
    }

    #[\Override]
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        if (!$this->accessDecisionManager->decide($token, ['ROLE_ACCESS_REDIRECTIONS'])) {
            $vote?->addReason('You must be granted with ROLE_ACCESS_REDIRECTIONS.');

            return false;
        }

        return true;
    }
}
