<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Security;

use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Component\Security\Core\Authorization\AccessDecision;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Votes for an explicit actor, never for the current security token. The system actor is always granted.
 */
final readonly class ActorAuthorizationChecker
{
    public function __construct(
        private AccessDecisionManagerInterface $accessDecisionManager,
    ) {
    }

    public function isGranted(Actor $actor, string $attribute, mixed $subject = null): bool
    {
        return $actor->isSystem() || $this->accessDecisionManager->decide($actor->token, [$attribute], $subject);
    }

    /**
     * @throws AccessDeniedException
     */
    public function denyAccessUnlessGranted(Actor $actor, string $attribute, mixed $subject = null): void
    {
        if ($this->isGranted($actor, $attribute, $subject)) {
            return;
        }

        throw self::accessDenied($attribute, $subject);
    }

    /**
     * Like denyAccessUnlessGranted(), but only when a voter votes on the attribute and subject: a subject no
     * voter supports (e.g. an entity of a project without voter) is granted.
     *
     * @throws AccessDeniedException
     */
    public function denyAccessUnlessGrantedWhenVoted(Actor $actor, string $attribute, object $subject): void
    {
        if ($actor->isSystem()) {
            return;
        }
        $decision = new AccessDecision();
        // @phpstan-ignore arguments.count (the interface declares $accessDecision as a commented-out argument)
        if ($this->accessDecisionManager->decide($actor->token, [$attribute], $subject, $decision)) {
            return;
        }
        if ([] === array_filter($decision->votes, fn (Vote $vote) => VoterInterface::ACCESS_ABSTAIN !== $vote->result)) {
            return;
        }

        throw self::accessDenied($attribute, $subject);
    }

    /**
     * Operations that write call this first: a read-only actor may only check them.
     *
     * @throws ReadOnlyActorException
     */
    public function denyUnlessWritable(Actor $actor): void
    {
        if ($actor->readOnly) {
            throw new ReadOnlyActorException();
        }
    }

    private static function accessDenied(string $attribute, mixed $subject): AccessDeniedException
    {
        $exception = new AccessDeniedException(sprintf('Actor is not granted %s.', $attribute));
        $exception->setAttributes([$attribute]);
        $exception->setSubject($subject);

        return $exception;
    }
}
