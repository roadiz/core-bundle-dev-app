<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Security\Authorization\Voter;

use RZ\Roadiz\CoreBundle\Entity\Translation;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Make access decisions on each site translation action, from the ROLE_ACCESS_TRANSLATIONS role.
 *
 * CREATE is voted on the translation to create: listing translations or opening the creation
 * form has no subject and requires ROLE_ACCESS_TRANSLATIONS.
 * DELETE is granted on the default translation: refusing its deletion is a validation rule
 * of the deletion itself, not an access decision.
 *
 * @extends Voter<'READ'|'CREATE'|'EDIT'|'DELETE'|'MAKE_DEFAULT', Translation>
 */
final class TranslationVoter extends Voter
{
    public const string READ = 'READ';
    public const string CREATE = 'CREATE';
    public const string EDIT = 'EDIT';
    public const string DELETE = 'DELETE';
    public const string MAKE_DEFAULT = 'MAKE_DEFAULT';

    private const array ATTRIBUTES = [
        self::READ,
        self::CREATE,
        self::EDIT,
        self::DELETE,
        self::MAKE_DEFAULT,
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
        return is_a($subjectType, Translation::class, true);
    }

    #[\Override]
    protected function supports(string $attribute, mixed $subject): bool
    {
        return $this->supportsAttribute($attribute) && $subject instanceof Translation;
    }

    #[\Override]
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        if (!$this->accessDecisionManager->decide($token, ['ROLE_ACCESS_TRANSLATIONS'])) {
            $vote?->addReason('You must be granted with ROLE_ACCESS_TRANSLATIONS.');

            return false;
        }

        return true;
    }
}
