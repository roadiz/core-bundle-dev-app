<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Security\Authorization\Voter;

use RZ\Roadiz\CoreBundle\Entity\Attribute;
use RZ\Roadiz\CoreBundle\Entity\AttributeGroup;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Make access decisions on each attribute and attribute group action, from the attributes roles.
 *
 * - READ, CREATE and EDIT on an attribute, and every action on an attribute group: ROLE_ACCESS_ATTRIBUTES.
 * - DELETE on an attribute: ROLE_ACCESS_ATTRIBUTES_DELETE.
 *
 * CREATE is voted on the attribute or group to create: listing, importing or opening the creation form
 * has no subject and requires ROLE_ACCESS_ATTRIBUTES. Attribute documents and translations are edited
 * with their attribute. Attribute values of a node are decided by NodeVoter::EDIT_ATTRIBUTE.
 *
 * @extends Voter<'READ'|'CREATE'|'EDIT'|'DELETE', Attribute|AttributeGroup>
 */
final class AttributeVoter extends Voter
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
        return is_a($subjectType, Attribute::class, true) || is_a($subjectType, AttributeGroup::class, true);
    }

    #[\Override]
    protected function supports(string $attribute, mixed $subject): bool
    {
        return ($subject instanceof Attribute || $subject instanceof AttributeGroup)
            && \in_array($attribute, self::ATTRIBUTES, true);
    }

    #[\Override]
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $role = self::DELETE === $attribute && $subject instanceof Attribute
            ? 'ROLE_ACCESS_ATTRIBUTES_DELETE'
            : 'ROLE_ACCESS_ATTRIBUTES';

        if (!$this->accessDecisionManager->decide($token, [$role])) {
            $vote?->addReason(\sprintf('You must be granted with %s.', $role));

            return false;
        }

        return true;
    }
}
