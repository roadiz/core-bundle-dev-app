<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Preview\EventSubscriber;

use Doctrine\Persistence\ManagerRegistry;
use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTAuthenticatedEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTCreatedEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Events;
use Lexik\Bundle\JWTAuthenticationBundle\Security\Authenticator\Token\JWTPostAuthenticationToken;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Preview\Exception\PreviewNotAllowedException;
use RZ\Roadiz\CoreBundle\Preview\PreviewChrootResolver;
use RZ\Roadiz\CoreBundle\Preview\PreviewResolverInterface;
use RZ\Roadiz\CoreBundle\Preview\User\PreviewUser;
use RZ\Roadiz\CoreBundle\Security\Authorization\Chroot\NodeChrootResolver;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Carries the node chroot of a user in its JWTs (`chroot_id` claim), so that
 * preview mode can be restricted to the chroot subtree, and marks the JWTs issued
 * for a PreviewUser (`preview` claim), so that they never act as a back-office user.
 *
 * The claim is frozen until the JWT expires: a chroot change only applies to JWTs issued afterward.
 */
final class JwtChrootSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly NodeChrootResolver $nodeChrootResolver,
        private readonly PreviewResolverInterface $previewResolver,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly ManagerRegistry $managerRegistry,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            Events::JWT_CREATED => 'onJwtCreated',
            Events::JWT_AUTHENTICATED => 'onJwtAuthenticated',
            // After PreviewModeSubscriber role check
            KernelEvents::CONTROLLER => ['onControllerMatched', 9],
        ];
    }

    public function onJwtCreated(JWTCreatedEvent $event): void
    {
        if ($event->getUser() instanceof PreviewUser) {
            $event->setData([...$event->getData(), PreviewUser::JWT_CLAIM => true]);
        }
        $chrootId = $this->resolveChrootId($event->getUser());
        if (null === $chrootId) {
            return;
        }
        $event->setData([...$event->getData(), PreviewChrootResolver::CLAIM => $chrootId]);
    }

    public function onJwtAuthenticated(JWTAuthenticatedEvent $event): void
    {
        if (true === ($event->getPayload()[PreviewUser::JWT_CLAIM] ?? null)) {
            $event->getToken()->setAttribute(PreviewUser::JWT_CLAIM, true);
        }
        $chrootId = $event->getPayload()[PreviewChrootResolver::CLAIM] ?? null;
        if (is_numeric($chrootId)) {
            $event->getToken()->setAttribute(PreviewChrootResolver::CLAIM, (int) $chrootId);
        }
    }

    /**
     * A JWT issued without the claim to a user who is chrooted now cannot be scoped: refuse preview.
     *
     * @throws PreviewNotAllowedException
     */
    public function onControllerMatched(ControllerEvent $event): void
    {
        if (!$event->isMainRequest() || !$this->previewResolver->isPreview()) {
            return;
        }
        $token = $this->tokenStorage->getToken();
        if (!$token instanceof JWTPostAuthenticationToken || $token->hasAttribute(PreviewChrootResolver::CLAIM)) {
            return;
        }
        $user = $this->managerRegistry->getRepository(User::class)->findOneBy([
            'username' => $token->getUserIdentifier(),
        ]);
        if (null !== $user && null !== $this->nodeChrootResolver->getChroot($user)) {
            throw new PreviewNotAllowedException('This token does not allow preview mode, please request a new one.');
        }
    }

    private function resolveChrootId(UserInterface $user): ?int
    {
        $chroot = $this->nodeChrootResolver->getChroot($user);
        if (null !== $chroot) {
            return (int) $chroot->getId();
        }

        /*
         * Preview JWTs (PreviewUser) are issued on behalf of the current user:
         * take the chroot from the current security token.
         */
        $token = $this->tokenStorage->getToken();
        if (null === $token || $token->getUserIdentifier() !== $user->getUserIdentifier()) {
            return null;
        }
        if ($token->hasAttribute(PreviewChrootResolver::CLAIM)) {
            $chrootId = $token->getAttribute(PreviewChrootResolver::CLAIM);

            return is_numeric($chrootId) ? (int) $chrootId : null;
        }

        $chroot = $this->nodeChrootResolver->getChroot($token->getUser());

        return null !== $chroot ? (int) $chroot->getId() : null;
    }
}
