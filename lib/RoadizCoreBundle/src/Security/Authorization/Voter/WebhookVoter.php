<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Security\Authorization\Voter;

use RZ\Roadiz\CoreBundle\Entity\Webhook;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Make access decisions on each webhook action, from the ROLE_ACCESS_WEBHOOKS role.
 *
 * CREATE is voted on the webhook to create: listing webhooks or opening the creation
 * form has no subject and requires ROLE_ACCESS_WEBHOOKS.
 * TRIGGER is a manual trigger: automatic webhooks are dispatched without any vote.
 *
 * @extends Voter<'READ'|'CREATE'|'EDIT'|'DELETE'|'TRIGGER', Webhook>
 */
final class WebhookVoter extends Voter
{
    public const string READ = 'READ';
    public const string CREATE = 'CREATE';
    public const string EDIT = 'EDIT';
    public const string DELETE = 'DELETE';
    public const string TRIGGER = 'TRIGGER';

    private const array ATTRIBUTES = [
        self::READ,
        self::CREATE,
        self::EDIT,
        self::DELETE,
        self::TRIGGER,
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
        return is_a($subjectType, Webhook::class, true);
    }

    #[\Override]
    protected function supports(string $attribute, mixed $subject): bool
    {
        return $this->supportsAttribute($attribute) && $subject instanceof Webhook;
    }

    #[\Override]
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        if (!$this->accessDecisionManager->decide($token, ['ROLE_ACCESS_WEBHOOKS'])) {
            $vote?->addReason('You must be granted with ROLE_ACCESS_WEBHOOKS.');

            return false;
        }

        return true;
    }
}
