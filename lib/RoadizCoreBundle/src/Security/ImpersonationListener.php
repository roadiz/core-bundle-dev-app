<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Security;

use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\UserVoter;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Event\SwitchUserEvent;
use Symfony\Component\Security\Http\SecurityEvents;

/**
 * Impersonating a user (`switch_user` of any firewall) never gives more than the original user holds: UserVoter::IMPERSONATE
 * is voted on the target, after the role of the `switch_user` option.
 */
#[AsEventListener(event: SecurityEvents::SWITCH_USER)]
final readonly class ImpersonationListener
{
    public function __construct(
        private AccessDecisionManagerInterface $accessDecisionManager,
    ) {
    }

    /**
     * @throws AccessDeniedException when the target holds a role, or a node scope, that the original user does not
     */
    public function __invoke(SwitchUserEvent $event): void
    {
        $token = $event->getToken();
        // Leaving an impersonation gives the original token back: always allowed.
        if (
            $token instanceof SwitchUserToken
            && !$this->accessDecisionManager->decide($token->getOriginalToken(), [UserVoter::IMPERSONATE], $event->getTargetUser())
        ) {
            throw new AccessDeniedException('You cannot impersonate this user.');
        }
    }
}
