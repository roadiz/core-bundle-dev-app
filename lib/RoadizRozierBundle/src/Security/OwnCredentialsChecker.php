<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Security;

use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Security\RecentAuthentication;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Proof required to change the email, username or password of its own account: its current password (wrong ones are
 * logged and limited), or a recent login in the session of the request when the account has no password (SSO).
 */
final readonly class OwnCredentialsChecker
{
    public function __construct(
        private PasswordHasherFactoryInterface $passwordHasherFactory,
        private RecentAuthentication $recentAuthentication,
        private Security $security,
        private RequestStack $requestStack,
        private ManagerRegistry $managerRegistry,
        private RateLimiterFactoryInterface $currentPasswordLimiter,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * A refusal reloads the user: the submitted values are already on the entity, and must neither be saved by the
     * next flush (a log entry is one) nor reach the session token.
     *
     * @param string $currentHash stored password: User::setPlainPassword() overwrites the one of the entity
     *
     * @return string|null why the change is refused, as a key of the validators translations
     */
    public function check(User $user, string $currentHash, #[\SensitiveParameter] ?string $currentPassword): ?string
    {
        $isWrongPassword = false;
        if ('' === $currentHash) {
            $refusal = $this->hasRecentLogin() ? null : 'user.credentials.recent_login';
        } elseif (null === $currentPassword || '' === $currentPassword) {
            $refusal = 'current.password.required';
        } else {
            $refusal = $this->verify($user, $currentHash, $currentPassword);
            $isWrongPassword = null !== $refusal;
        }

        if (null !== $refusal) {
            $this->managerRegistry->getManagerForClass(User::class)?->refresh($user);
        }
        if ($isWrongPassword) {
            $this->logger->warning(
                $this->translator->trans('user.%name%.current_password.refused', ['%name%' => $user->getUsername()]),
                ['entity' => $user]
            );
        }

        return $refusal;
    }

    private function verify(User $user, string $currentHash, #[\SensitiveParameter] string $currentPassword): ?string
    {
        $limiter = $this->currentPasswordLimiter->create('user_'.$user->getId());
        if (!$limiter->consume()->isAccepted()) {
            return 'user.current_password.too_many_attempts';
        }
        if (!$this->passwordHasherFactory->getPasswordHasher($user)->verify($currentHash, $currentPassword)) {
            return 'current.password.invalid';
        }
        $limiter->reset();

        return null;
    }

    private function hasRecentLogin(): bool
    {
        $request = $this->requestStack->getMainRequest();

        return null !== $request
            // The login of an impersonated session is the one of the original user.
            && !$this->security->getToken() instanceof SwitchUserToken
            && $this->recentAuthentication->isRecent($request, RecentAuthentication::SUDO_MAX_AGE);
    }
}
