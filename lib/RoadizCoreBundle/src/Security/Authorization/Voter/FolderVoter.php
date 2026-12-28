<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Security\Authorization\Voter;

use RZ\Roadiz\CoreBundle\Entity\Folder;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Make access decisions on each folder action, from the documents roles.
 *
 * This is overridable from project by inheriting this class and overriding service.
 *
 * CREATE is voted on the parent folder, ATTACH on the folder receiving documents.
 *
 * @extends Voter<'READ'|'CREATE'|'ATTACH'|'EDIT'|'MOVE'|'DELETE', Folder>
 */
class FolderVoter extends Voter
{
    public const string READ = 'READ';
    public const string CREATE = 'CREATE';
    public const string ATTACH = 'ATTACH';
    public const string EDIT = 'EDIT';
    public const string MOVE = 'MOVE';
    public const string DELETE = 'DELETE';

    private const array ATTRIBUTES = [
        self::READ,
        self::CREATE,
        self::ATTACH,
        self::EDIT,
        self::MOVE,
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
        return is_a($subjectType, Folder::class, true);
    }

    #[\Override]
    protected function supports(string $attribute, mixed $subject): bool
    {
        return $this->supportsAttribute($attribute) && $subject instanceof Folder;
    }

    /**
     * @param Folder $subject
     */
    #[\Override]
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        if (self::DELETE === $attribute && $subject->isLocked()) {
            $vote?->addReason('Locked folders cannot be deleted.');

            return false;
        }

        $role = self::DELETE === $attribute ? 'ROLE_ACCESS_DOCUMENTS_DELETE' : 'ROLE_ACCESS_DOCUMENTS';
        if (!$this->accessDecisionManager->decide($token, [$role])) {
            $vote?->addReason(sprintf('You must be granted with %s.', $role));

            return false;
        }

        return true;
    }
}
