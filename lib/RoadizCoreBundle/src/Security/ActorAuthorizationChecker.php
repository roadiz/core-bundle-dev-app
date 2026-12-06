<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Security;

use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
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

        $exception = new AccessDeniedException(sprintf('Actor is not granted %s.', $attribute));
        $exception->setAttributes([$attribute]);
        $exception->setSubject($subject);

        throw $exception;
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
}
