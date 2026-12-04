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
 * - DELETE on an answer: ROLE_ACCESS_CUSTOMFORMS_DELETE.
 * - EXPORT_ANSWERS on a custom form: ROLE_ACCESS_CUSTOMFORMS. The export covers every answer of
 *   the custom form, so it is voted once on the custom form; each exported answer stays readable
 *   with READ.
 *
 * @extends Voter<'READ'|'DELETE'|'EXPORT_ANSWERS', CustomFormAnswer|CustomForm>
 */
final class CustomFormAnswerVoter extends Voter
{
    public const string READ = 'READ';
    public const string DELETE = 'DELETE';
    public const string EXPORT_ANSWERS = 'EXPORT_ANSWERS';

    public function __construct(
        private readonly AccessDecisionManagerInterface $accessDecisionManager,
    ) {
    }

    #[\Override]
    public function supportsAttribute(string $attribute): bool
    {
        return \in_array($attribute, [self::READ, self::DELETE, self::EXPORT_ANSWERS], true);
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
            $subject instanceof CustomFormAnswer => self::READ === $attribute || self::DELETE === $attribute,
            $subject instanceof CustomForm => self::EXPORT_ANSWERS === $attribute,
            default => false,
        };
    }

    #[\Override]
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $role = self::DELETE === $attribute ? 'ROLE_ACCESS_CUSTOMFORMS_DELETE' : 'ROLE_ACCESS_CUSTOMFORMS';

        if (!$this->accessDecisionManager->decide($token, [$role])) {
            $vote?->addReason(\sprintf('You must be granted with %s.', $role));

            return false;
        }

        return true;
    }
}
