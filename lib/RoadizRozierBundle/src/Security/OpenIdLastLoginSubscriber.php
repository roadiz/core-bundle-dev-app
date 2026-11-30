<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Security;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\OpenId\Authentication\OpenIdAuthenticator;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * Records the last login of local users authenticated through OpenID (`requires_local_user`),
 * as RozierAuthenticator does for password logins: OpenIdAuthenticator does not know the User entity.
 */
final readonly class OpenIdLastLoginSubscriber implements EventSubscriberInterface
{
    public function __construct(private ManagerRegistry $managerRegistry)
    {
    }

    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [
            LoginSuccessEvent::class => 'onLoginSuccess',
        ];
    }

    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        $user = $event->getUser();
        if (!$event->getAuthenticator() instanceof OpenIdAuthenticator || !$user instanceof User) {
            return;
        }

        $user->setLastLogin(new \DateTime('now'));
        $this->managerRegistry->getManagerForClass(User::class)?->flush();
    }
}
