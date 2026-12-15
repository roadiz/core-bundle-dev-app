<?php

declare(strict_types=1);

namespace RZ\Roadiz\TwoFactorBundle\Security;

use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\DeferredEffects;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\UserVoter;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use RZ\Roadiz\TwoFactorBundle\Entity\TwoFactorUser;
use RZ\Roadiz\TwoFactorBundle\Notifier\TwoFactorResetNotification;
use RZ\Roadiz\TwoFactorBundle\Security\Provider\TwoFactorUserProviderInterface;
use Symfony\Component\Notifier\NotifierInterface;
use Symfony\Component\Notifier\Recipient\Recipient;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Resets the two-factor authentication of a user on behalf of an actor, so that a user who lost their
 * authenticator app can log in with their password alone and set it up again.
 *
 * Votes UserVoter::EDIT_SECURITY on the user: only a superadmin resets its own account or another superadmin.
 * The removal is logged with the actor and dispatches UserTwoFactorChangedEvent in the transaction, which revokes
 * the user's personal API tokens when the API bundle is installed. The user is notified by email after the commit.
 *
 * A user disabling their own two-factor authentication goes through disableOwn(): logged and revoking their
 * personal API tokens the same way, without notification.
 */
final readonly class TwoFactorResetter
{
    public function __construct(
        private TwoFactorUserProviderInterface $twoFactorUserProvider,
        private ActorAuthorizationChecker $authorizationChecker,
        private TransactionRunner $transactionRunner,
        private DeferredEffects $deferredEffects,
        private NotifierInterface $notifier,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @throws AccessDeniedException when the actor may not change the security of the user
     */
    public function checkReset(Actor $actor, User $user): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, UserVoter::EDIT_SECURITY, $user);

        if (null === $this->twoFactorUserProvider->getFromUser($user)) {
            $message = 'user.two_factor.not_configured';

            return new CheckResult(new ConstraintViolationList([
                new ConstraintViolation($this->translator->trans($message), $message, [], $user, '', null),
            ]));
        }

        $warnings = [$this->translator->trans('two_factor.reset.revokes_personal_tokens')];
        if (!empty($user->getEmail())) {
            $warnings[] = $this->translator->trans('two_factor.reset.notifies_user');
        }

        return new CheckResult(
            changes: [sprintf('users/%s/twoFactorAuthentication', $user->getId()) => ['from' => true, 'to' => false]],
            warnings: $warnings,
        );
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not change the security of the user
     * @throws ValidationFailedException when the user has no two-factor authentication
     */
    public function reset(Actor $actor, User $user): void
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkReset($actor, $user)->throwIfInvalid($user);

        $this->transactionRunner->run(function () use ($actor, $user): void {
            $twoFactorUser = $this->twoFactorUserProvider->getFromUser($user);
            if (!$twoFactorUser instanceof TwoFactorUser) {
                throw new \LogicException('Two-factor authentication was removed while being reset.');
            }
            $this->twoFactorUserProvider->disable($twoFactorUser);
            $this->log($actor, $user, 'user.%name%.two_factor.reset');

            $email = $user->getEmail();
            if (!empty($email)) {
                $resetAt = new \DateTimeImmutable();
                $this->deferredEffects->defer(fn () => $this->notify($user, $email, $resetAt));
            }
        });
    }

    /**
     * Disables the two-factor authentication of the actor's own account, from their account page.
     *
     * @throws ReadOnlyActorException when the actor is read-only
     * @throws AccessDeniedException  when the actor is not the user, or impersonates them
     */
    public function disableOwn(Actor $actor, User $user): void
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        if (
            $actor->isSystem()
            || $actor->token instanceof SwitchUserToken
            || $actor->token->getUserIdentifier() !== $user->getUserIdentifier()
        ) {
            throw new AccessDeniedException('Only the user may disable their own two-factor authentication.');
        }

        $this->transactionRunner->run(function () use ($actor, $user): void {
            $twoFactorUser = $this->twoFactorUserProvider->getFromUser($user);
            if (!$twoFactorUser instanceof TwoFactorUser) {
                return;
            }
            $this->twoFactorUserProvider->disable($twoFactorUser);
            $this->log($actor, $user, 'user.%name%.two_factor.disabled');
        });
    }

    private function notify(User $user, string $email, \DateTimeImmutable $resetAt): void
    {
        try {
            $this->notifier->send(new TwoFactorResetNotification(
                $user,
                $resetAt,
                $this->translator->trans('two_factor.reset.notification', locale: $user->getLocale()),
            ), new Recipient($email));
        } catch (\Exception $e) {
            // The reset is committed: a mailer failure must not hide it.
            $this->logger->error('Unable to send two-factor authentication reset notification', [
                'exception' => $e::class,
                'message' => $e->getMessage(),
                'entity' => $user,
            ]);
        }
    }

    private function log(Actor $actor, User $user, string $message): void
    {
        $context = ['entity' => $user];
        if ($actor->isSystem()) {
            $context['username'] = 'system';
        }
        $this->logger->info($this->translator->trans($message, [
            '%name%' => $user->getUsername(),
        ]), $context);
    }
}
