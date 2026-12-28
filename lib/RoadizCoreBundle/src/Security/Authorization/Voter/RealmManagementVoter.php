<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Security\Authorization\Voter;

use RZ\Roadiz\CoreBundle\Entity\Realm;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Make access decisions on each realm management action, from the ROLE_ACCESS_REALMS role.
 *
 * This voter does not decide the lowercase `read` attribute: RealmVoter decides
 * whether a visitor can access the content protected by a realm.
 * CREATE is voted on the realm to create: listing realms or opening the creation
 * form has no subject and requires ROLE_ACCESS_REALMS.
 * Joining or leaving a realm on a node is decided by NodeVoter::EDIT_REALMS on the node.
 *
 * @extends Voter<'READ'|'CREATE'|'EDIT'|'DELETE', Realm>
 */
final class RealmManagementVoter extends Voter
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
        return is_a($subjectType, Realm::class, true);
    }

    #[\Override]
    protected function supports(string $attribute, mixed $subject): bool
    {
        return $this->supportsAttribute($attribute) && $subject instanceof Realm;
    }

    #[\Override]
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        if (!$this->accessDecisionManager->decide($token, ['ROLE_ACCESS_REALMS'])) {
            $vote?->addReason('You must be granted with ROLE_ACCESS_REALMS.');

            return false;
        }

        return true;
    }
}
