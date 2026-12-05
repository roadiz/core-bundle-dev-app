<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Security\Authorization\Voter;

use RZ\Roadiz\CoreBundle\Entity\NodeTypeDecorator;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Make access decisions on each node-type decorator action, from the ROLE_ACCESS_NODETYPES role.
 *
 * CREATE is voted on the decorator to create: listing decorators or opening the creation
 * form has no subject and requires ROLE_ACCESS_NODETYPES.
 * Seeing a node-type field in a node-source form is decided by NodeTypeFieldVoter on the field.
 *
 * @extends Voter<'READ'|'CREATE'|'EDIT'|'DELETE', NodeTypeDecorator>
 */
final class NodeTypeDecoratorVoter extends Voter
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
        return is_a($subjectType, NodeTypeDecorator::class, true);
    }

    #[\Override]
    protected function supports(string $attribute, mixed $subject): bool
    {
        return $this->supportsAttribute($attribute) && $subject instanceof NodeTypeDecorator;
    }

    #[\Override]
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        if (!$this->accessDecisionManager->decide($token, ['ROLE_ACCESS_NODETYPES'])) {
            $vote?->addReason('You must be granted with ROLE_ACCESS_NODETYPES.');

            return false;
        }

        return true;
    }
}
