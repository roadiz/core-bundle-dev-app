<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Security\Authorization\Voter;

use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Make access decisions on custom form answers, from the custom forms roles.
 *
 * - READ on an answer: ROLE_ACCESS_CUSTOMFORMS.
 * - PROCESS on an answer, to mark it as processed or not: ROLE_ACCESS_CUSTOMFORMS.
 * - DELETE on an answer: ROLE_ACCESS_CUSTOMFORMS_DELETE.
 * - EXPORT_ANSWERS on a custom form: ROLE_ACCESS_CUSTOMFORMS. The export covers every answer of
 *   the custom form, so it is voted once on the custom form; each exported answer stays readable
 *   with READ.
 * - DELETE_ANSWERS on a custom form: ROLE_ACCESS_CUSTOMFORMS_DELETE, to delete every answer of the
 *   custom form at once (deleting a custom form that has answers).
 *
 * @extends Voter<'READ'|'PROCESS'|'DELETE'|'EXPORT_ANSWERS'|'DELETE_ANSWERS', CustomFormAnswer|CustomForm>
 */
final class CustomFormAnswerVoter extends Voter
{
    public const string READ = 'READ';
    public const string PROCESS = 'PROCESS';
    public const string DELETE = 'DELETE';
    public const string EXPORT_ANSWERS = 'EXPORT_ANSWERS';
    public const string DELETE_ANSWERS = 'DELETE_ANSWERS';

    public function __construct(
        private readonly AccessDecisionManagerInterface $accessDecisionManager,
    ) {
    }

    #[\Override]
    public function supportsAttribute(string $attribute): bool
    {
        return \in_array($attribute, [self::READ, self::PROCESS, self::DELETE, self::EXPORT_ANSWERS, self::DELETE_ANSWERS], true);
    }

    #[\Override]
    public function supportsType(string $subjectType): bool
    {
        return is_a($subjectType, CustomFormAnswer::class, true) || is_a($subjectType, CustomForm::class, true);
    }

    #[\Override]
    protected function supports(string $attribute, mixed $subject): bool
    {
        return match (true) {
            $subject instanceof CustomFormAnswer => \in_array($attribute, [self::READ, self::PROCESS, self::DELETE], true),
            $subject instanceof CustomForm => self::EXPORT_ANSWERS === $attribute || self::DELETE_ANSWERS === $attribute,
            default => false,
        };
    }

    #[\Override]
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $role = \in_array($attribute, [self::DELETE, self::DELETE_ANSWERS], true) ? 'ROLE_ACCESS_CUSTOMFORMS_DELETE' : 'ROLE_ACCESS_CUSTOMFORMS';

        if (!$this->accessDecisionManager->decide($token, [$role])) {
            $vote?->addReason(\sprintf('You must be granted with %s.', $role));

            return false;
        }

        return true;
    }
}
