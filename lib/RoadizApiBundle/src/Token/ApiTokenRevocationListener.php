<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Token;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;
use RZ\Roadiz\ApiBundle\Repository\ApiTokenRepository;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Event\User\UserTwoFactorChangedEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Revokes every personal token of a user whose credentials or account state change: password,
 * email, disabling, locking (whatever the path writing the User entity: Rozier, password reset,
 * console, API), and activating or disabling two-factor authentication.
 */
#[AsDoctrineListener(event: Events::preUpdate, priority: self::PRIORITY)]
final readonly class ApiTokenRevocationListener
{
    /**
     * After UserLifeCycleSubscriber (priority 0), which hashes the plain password or restores the
     * stored hash when the submitted password is unchanged: the entity then holds the final hash,
     * while the change set still holds the stored one.
     */
    public const int PRIORITY = -100;

    public function __construct(
        private ApiTokenRepository $apiTokenRepository,
    ) {
    }

    /**
     * Runs inside the flush transaction: the revocation is committed or rolled back with the
     * User change, and nothing else is flushed.
     */
    public function preUpdate(PreUpdateEventArgs $args): void
    {
        $user = $args->getObject();
        if (!$user instanceof User || !self::credentialsChanged($user, $args)) {
            return;
        }

        $this->apiTokenRepository->revokeAllOfUser($user);
    }

    #[AsEventListener]
    public function onTwoFactorChanged(UserTwoFactorChangedEvent $event): void
    {
        $this->apiTokenRepository->revokeAllOfUser($event->getUser());
    }

    private static function credentialsChanged(User $user, PreUpdateEventArgs $args): bool
    {
        return ($args->hasChangedField('password') && $args->getOldValue('password') !== $user->getPassword())
            || $args->hasChangedField('email')
            || ($args->hasChangedField('enabled') && !$user->isEnabled())
            || ($args->hasChangedField('locked') && $user->isLocked());
    }
}
