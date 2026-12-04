<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Security\Authorization\Voter;

use RZ\Roadiz\CoreBundle\Entity\Tag;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Make access decisions on each tag action, from the tags roles.
 *
 * CREATE is voted on the parent tag: creating a tag at root has no subject and requires ROLE_ACCESS_TAGS.
 * ATTACH is voted on the tag given to a node, with ROLE_ACCESS_NODES or ROLE_ACCESS_TAGS, as linking an
 * existing tag to a node in the back-office; the node itself is checked with NodeVoter::EDIT_TAGS.
 *
 * @extends Voter<'READ'|'CREATE'|'EDIT'|'DELETE'|'ATTACH', Tag>
 */
final class TagVoter extends Voter
{
    public const string READ = 'READ';
    public const string CREATE = 'CREATE';
    public const string EDIT = 'EDIT';
    public const string DELETE = 'DELETE';
    public const string ATTACH = 'ATTACH';

    private const array ATTRIBUTES = [
        self::READ,
        self::CREATE,
        self::EDIT,
        self::DELETE,
        self::ATTACH,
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
        return is_a($subjectType, Tag::class, true);
    }

    #[\Override]
    protected function supports(string $attribute, mixed $subject): bool
    {
        return $this->supportsAttribute($attribute) && $subject instanceof Tag;
    }

    /**
     * @param Tag $subject
     */
    #[\Override]
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        if (self::DELETE === $attribute && $subject->isLocked()) {
            $vote?->addReason('Locked tags cannot be deleted.');

            return false;
        }

        $roles = match ($attribute) {
            self::DELETE => ['ROLE_ACCESS_TAGS_DELETE'],
            self::ATTACH => ['ROLE_ACCESS_NODES', 'ROLE_ACCESS_TAGS'],
            default => ['ROLE_ACCESS_TAGS'],
        };
        foreach ($roles as $role) {
            if ($this->accessDecisionManager->decide($token, [$role])) {
                return true;
            }
        }
        $vote?->addReason(sprintf('You must be granted with one of %s.', implode(', ', $roles)));

        return false;
    }
}
