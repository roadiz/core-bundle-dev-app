<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Security\Authorization\Voter;

use RZ\Roadiz\CoreBundle\Entity\Document;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Make access decisions on each document action, from the documents roles.
 *
 * Reading or attaching a custom form answer attachment (derived documents included) is also delegated
 * to CustomFormAnswerVoter.
 *
 * This is overridable from project by inheriting this class and overriding service.
 *
 * @extends Voter<'READ'|'READ_PRIVATE'|'DOWNLOAD'|'ATTACH'|'EDIT'|'RENAME'|'TOGGLE_PRIVATE'|'EDIT_LIMITATIONS'|'EDIT_CREATION_DATE'|'DELETE', Document>
 */
class DocumentVoter extends Voter
{
    public const string READ = 'READ';
    public const string READ_PRIVATE = 'READ_PRIVATE';
    public const string DOWNLOAD = 'DOWNLOAD';
    public const string ATTACH = 'ATTACH';
    public const string EDIT = 'EDIT';
    public const string RENAME = 'RENAME';
    public const string TOGGLE_PRIVATE = 'TOGGLE_PRIVATE';
    public const string EDIT_LIMITATIONS = 'EDIT_LIMITATIONS';
    public const string EDIT_CREATION_DATE = 'EDIT_CREATION_DATE';
    public const string DELETE = 'DELETE';

    private const array ATTRIBUTES = [
        self::READ,
        self::READ_PRIVATE,
        self::DOWNLOAD,
        self::ATTACH,
        self::EDIT,
        self::RENAME,
        self::TOGGLE_PRIVATE,
        self::EDIT_LIMITATIONS,
        self::EDIT_CREATION_DATE,
        self::DELETE,
    ];

    /**
     * @param array<string, array<string>> $rolesHierarchy
     */
    public function __construct(
        private readonly AccessDecisionManagerInterface $accessDecisionManager,
        #[Autowire(param: 'security.role_hierarchy.roles')]
        private readonly array $rolesHierarchy = [],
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
        return is_a($subjectType, Document::class, true);
    }

    #[\Override]
    protected function supports(string $attribute, mixed $subject): bool
    {
        return $this->supportsAttribute($attribute) && $subject instanceof Document;
    }

    /**
     * @param Document $subject
     */
    #[\Override]
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        if (!$this->isGrantedAllRoles($token, $this->getRequiredRoles($attribute), $vote)) {
            return false;
        }

        if (\in_array($attribute, [self::READ, self::READ_PRIVATE, self::DOWNLOAD, self::ATTACH], true)) {
            foreach ($subject->getCustomFormAttachmentAnswers() as $answer) {
                if (!$this->accessDecisionManager->decide($token, [CustomFormAnswerVoter::READ], $answer)) {
                    $vote?->addReason('Document is attached to a custom form answer you cannot read.');

                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @return list<string>
     */
    protected function getRequiredRoles(string $attribute): array
    {
        return match ($attribute) {
            self::DELETE => ['ROLE_ACCESS_DOCUMENTS_DELETE'],
            self::EDIT_LIMITATIONS => ['ROLE_ACCESS_DOCUMENTS_LIMITATIONS'],
            self::EDIT_CREATION_DATE => ['ROLE_ACCESS_DOCUMENTS', 'ROLE_ACCESS_DOCUMENTS_CREATION_DATE'],
            // Changing privacy moves the stored file between private and public storages: it requires
            // ROLE_ACCESS_DOCUMENTS_PRIVACY, unless the role hierarchy does not declare this role yet.
            self::TOGGLE_PRIVATE => $this->isRoleDeclared('ROLE_ACCESS_DOCUMENTS_PRIVACY')
                ? ['ROLE_ACCESS_DOCUMENTS', 'ROLE_ACCESS_DOCUMENTS_PRIVACY']
                : ['ROLE_ACCESS_DOCUMENTS'],
            default => ['ROLE_ACCESS_DOCUMENTS'],
        };
    }

    /**
     * @param list<string> $roles
     */
    protected function isGrantedAllRoles(TokenInterface $token, array $roles, ?Vote $vote = null): bool
    {
        foreach ($roles as $role) {
            if (!$this->accessDecisionManager->decide($token, [$role])) {
                $vote?->addReason(sprintf('You must be granted with %s.', $role));

                return false;
            }
        }

        return true;
    }

    private function isRoleDeclared(string $role): bool
    {
        return \array_key_exists($role, $this->rolesHierarchy)
            || \in_array($role, array_merge(...array_values($this->rolesHierarchy)), true);
    }
}
