<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Security\Authorization\Voter;

use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Make access decisions on each custom form and custom form field action, from the custom forms roles.
 *
 * - READ, CREATE, EDIT, DELETE and DUPLICATE on a custom form, and READ, CREATE and EDIT on a field:
 *   ROLE_ACCESS_CUSTOMFORMS. Adding a field to a custom form votes EDIT on the custom form.
 * - DELETE on a field: ROLE_ACCESS_CUSTOMFORMS_DELETE.
 * - EDIT_WEBHOOK on a custom form: ROLE_ACCESS_CUSTOMFORMS_WEBHOOKS.
 * - EDIT_RETENTION on a custom form: ROLE_ACCESS_CUSTOMFORMS_RETENTION.
 *
 * A field of a custom form is also voted on its custom form: READ on a field needs READ on its custom form, CREATE
 * and EDIT need EDIT on it. DELETE on a field only needs its role, as deleting answers does. A field without custom
 * form yet (being created) is only voted by role.
 *
 * CREATE is voted on the custom form or field to create: listing custom forms or opening
 * the creation form has no subject and requires ROLE_ACCESS_CUSTOMFORMS.
 * Custom form answers are decided by CustomFormAnswerVoter.
 *
 * @extends Voter<'READ'|'CREATE'|'EDIT'|'DELETE'|'DUPLICATE'|'EDIT_WEBHOOK'|'EDIT_RETENTION', CustomForm|CustomFormField>
 */
final class CustomFormVoter extends Voter
{
    public const string READ = 'READ';
    public const string CREATE = 'CREATE';
    public const string EDIT = 'EDIT';
    public const string DELETE = 'DELETE';
    public const string DUPLICATE = 'DUPLICATE';
    public const string EDIT_WEBHOOK = 'EDIT_WEBHOOK';
    public const string EDIT_RETENTION = 'EDIT_RETENTION';

    private const array FIELD_ATTRIBUTES = [
        self::READ,
        self::CREATE,
        self::EDIT,
        self::DELETE,
    ];

    private const array ATTRIBUTES = [
        ...self::FIELD_ATTRIBUTES,
        self::DUPLICATE,
        self::EDIT_WEBHOOK,
        self::EDIT_RETENTION,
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
        return is_a($subjectType, CustomForm::class, true) || is_a($subjectType, CustomFormField::class, true);
    }

    #[\Override]
    protected function supports(string $attribute, mixed $subject): bool
    {
        return match (true) {
            $subject instanceof CustomForm => \in_array($attribute, self::ATTRIBUTES, true),
            $subject instanceof CustomFormField => \in_array($attribute, self::FIELD_ATTRIBUTES, true),
            default => false,
        };
    }

    #[\Override]
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $role = match (true) {
            self::EDIT_WEBHOOK === $attribute => 'ROLE_ACCESS_CUSTOMFORMS_WEBHOOKS',
            self::EDIT_RETENTION === $attribute => 'ROLE_ACCESS_CUSTOMFORMS_RETENTION',
            self::DELETE === $attribute && $subject instanceof CustomFormField => 'ROLE_ACCESS_CUSTOMFORMS_DELETE',
            default => 'ROLE_ACCESS_CUSTOMFORMS',
        };

        if (!$this->accessDecisionManager->decide($token, [$role])) {
            $vote?->addReason(\sprintf('You must be granted with %s.', $role));

            return false;
        }

        if ($subject instanceof CustomFormField && self::DELETE !== $attribute && $subject->hasCustomForm()) {
            $formAttribute = self::READ === $attribute ? self::READ : self::EDIT;
            if (!$this->accessDecisionManager->decide($token, [$formAttribute], $subject->getCustomForm())) {
                $vote?->addReason(\sprintf('You must be granted %s on the custom form of the field.', $formAttribute));

                return false;
            }
        }

        return true;
    }
}
