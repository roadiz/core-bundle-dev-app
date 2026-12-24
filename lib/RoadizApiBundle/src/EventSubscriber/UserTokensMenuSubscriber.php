<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\EventSubscriber;

use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\RozierBundle\Event\UserActionsMenuEvent;
use RZ\Roadiz\RozierBundle\Event\UserSecurityActionsEvent;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Links the user panel to the personal API tokens of the current user, and the security page of a user to theirs (for
 * superadmins). Registered by RoadizApiExtension, only with RoadizRozierBundle and when the surface is enabled.
 *
 * @internal
 */
final readonly class UserTokensMenuSubscriber implements EventSubscriberInterface
{
    private const string ICON = 'uk-icon-code';

    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
        private Security $security,
    ) {
    }

    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [
            UserActionsMenuEvent::class => 'onUserActionsMenu',
            UserSecurityActionsEvent::class => 'onUserSecurityActions',
        ];
    }

    public function onUserActionsMenu(UserActionsMenuEvent $event): void
    {
        // As ApiTokenPagesController: a single sign-on account without User entity has no token.
        if (!$this->security->getUser() instanceof User || $this->security->isGranted('IS_IMPERSONATOR')) {
            return;
        }
        $event->addAction('api_token.list.title', $this->urlGenerator->generate('roadiz_api_tokens'), self::ICON);
    }

    public function onUserSecurityActions(UserSecurityActionsEvent $event): void
    {
        if (!$this->security->isGranted('ROLE_SUPERADMIN') || $this->security->isGranted('IS_IMPERSONATOR')) {
            return;
        }
        $event->addAction(
            'api_token.list.title',
            $this->urlGenerator->generate('roadiz_api_user_tokens', ['userId' => $event->user->getId()]),
            self::ICON,
        );
    }
}
