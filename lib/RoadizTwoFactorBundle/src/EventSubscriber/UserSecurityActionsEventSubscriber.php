<?php

declare(strict_types=1);

namespace RZ\Roadiz\TwoFactorBundle\EventSubscriber;

use RZ\Roadiz\RozierBundle\Event\UserSecurityActionsEvent;
use RZ\Roadiz\TwoFactorBundle\Security\Provider\TwoFactorUserProviderInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Links the security page of a user with two-factor authentication to its reset page, which TwoFactorResetter
 * votes like the security page itself (UserVoter::EDIT_SECURITY).
 */
final readonly class UserSecurityActionsEventSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
        private TwoFactorUserProviderInterface $twoFactorUserProvider,
    ) {
    }

    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [
            UserSecurityActionsEvent::class => 'onUserSecurityActions',
        ];
    }

    public function onUserSecurityActions(UserSecurityActionsEvent $event): void
    {
        if (null === $this->twoFactorUserProvider->getFromUser($event->user)) {
            return;
        }
        $event->addAction(
            'reset_two_factor_authentication',
            $this->urlGenerator->generate('2fa_admin_user_two_factor_reset', ['userId' => $event->user->getId()]),
            'uk-icon-unlock'
        );
    }
}
