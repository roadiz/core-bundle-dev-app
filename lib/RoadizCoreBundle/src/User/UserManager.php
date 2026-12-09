<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\User;

use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Repository\UserRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\UserVoter;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Changes the account state (enabled, locked, expiration dates) and the chroot of users, and deletes them, on behalf
 * of an actor.
 *
 * Votes UserVoter (EDIT_SECURITY, EDIT_CHROOT, DELETE) on the user, and NodeVoter::READ on a new chroot. An operation
 * leaving no active superadmin account (enabled, not locked, not expired) is refused, whoever the actor, and only the
 * system deletes the account of the actor itself. Changes are saved in one transaction; user events are dispatched by
 * the Doctrine listeners during the flush, and personal tokens of a disabled or locked user are revoked there too.
 */
final readonly class UserManager
{
    public function __construct(
        private ManagerRegistry $managerRegistry,
        private UserRepository $userRepository,
        private ActorAuthorizationChecker $authorizationChecker,
        private TransactionRunner $transactionRunner,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @throws AccessDeniedException when the actor may not change the security of the user
     */
    public function checkUpdateSecurity(Actor $actor, User $user, UserSecurityInput $input): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, UserVoter::EDIT_SECURITY, $user);

        $violations = new ConstraintViolationList();
        if (!$input->isActive() && null !== $violation = $this->lastSuperAdminViolation($user)) {
            $violations->add($violation);
        }
        $from = self::securityValues(UserSecurityInput::fromUser($user));
        $changes = [];
        foreach (self::securityValues($input) as $field => $to) {
            if ($from[$field] !== $to) {
                $changes[self::path($user).$field] = ['from' => $from[$field], 'to' => $to];
            }
        }

        return new CheckResult($violations, $changes);
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not change the security of the user
     * @throws ValidationFailedException when no active superadmin would be left
     */
    public function updateSecurity(Actor $actor, User $user, UserSecurityInput $input): User
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $result = $this->checkUpdateSecurity($actor, $user, $input);
        $result->throwIfInvalid($user);
        if ([] === $result->changes) {
            return $user;
        }

        return $this->transactionRunner->run(function () use ($actor, $user, $input): User {
            $user->setEnabled($input->enabled)
                ->setLocked($input->locked)
                ->setExpiresAt($input->expiresAt)
                ->setCredentialsExpiresAt($input->credentialsExpiresAt);
            $this->log($actor, 'user.%name%.security.updated', $user);

            return $user;
        });
    }

    /**
     * @throws AccessDeniedException when the actor may not change the chroot of the user or read the new chroot
     */
    public function checkUpdateChroot(Actor $actor, User $user, ?Node $chroot): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, UserVoter::EDIT_CHROOT, $user);
        $from = $user->getChroot()?->getId();
        if ($from === $chroot?->getId()) {
            return new CheckResult();
        }
        if (null !== $chroot) {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeVoter::READ, $chroot);
        }

        return new CheckResult(changes: [self::path($user).'chroot' => ['from' => $from, 'to' => $chroot?->getId()]]);
    }

    /**
     * @throws ReadOnlyActorException when the actor is read-only
     * @throws AccessDeniedException  when the actor may not change the chroot of the user or read the new chroot
     */
    public function updateChroot(Actor $actor, User $user, ?Node $chroot): User
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        if ([] === $this->checkUpdateChroot($actor, $user, $chroot)->changes) {
            return $user;
        }

        return $this->transactionRunner->run(function () use ($actor, $user, $chroot): User {
            $user->setChroot($chroot);
            $this->log($actor, 'user.%name%.security.updated', $user);

            return $user;
        });
    }

    /**
     * @throws AccessDeniedException when the actor may not delete the user
     */
    public function checkDelete(Actor $actor, User $user): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, UserVoter::DELETE, $user);

        $violations = new ConstraintViolationList();
        if (self::isOwnAccount($actor, $user)) {
            $violations->add($this->violation('user.cannot_delete_own_account', $user));
        }
        if (null !== $violation = $this->lastSuperAdminViolation($user)) {
            $violations->add($violation);
        }

        return new CheckResult($violations, [
            self::path($user).'username' => ['from' => $user->getUsername(), 'to' => null],
        ]);
    }

    /**
     * Inside a bulk deletion, run each deletion in the same outer transaction: the users already deleted are no
     * longer counted as active superadmins.
     *
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not delete the user
     * @throws ValidationFailedException when it is the account of the actor or the last active superadmin
     */
    public function delete(Actor $actor, User $user): void
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkDelete($actor, $user)->throwIfInvalid($user);

        $this->transactionRunner->run(function () use ($actor, $user): void {
            // Logged while the user still has its id.
            $this->log($actor, '%namespace%.%item%.was_deleted', $user);
            $this->manager()->remove($user);
        });
    }

    /**
     * The violation refusing to remove $user from the active superadmins, when no other one would be left.
     */
    private function lastSuperAdminViolation(User $user): ?ConstraintViolation
    {
        if (!\in_array('ROLE_SUPERADMIN', $user->getRoles(), true) || !UserSecurityInput::fromUser($user)->isActive()) {
            return null;
        }
        // ponytail: no lock, two concurrent requests may each pass this count; lock the superadmin rows (SELECT … FOR UPDATE) if it matters.
        if ($this->userRepository->countActiveSuperAdmins([$user->getId()]) > 0) {
            return null;
        }

        return $this->violation('user.last_active_superadmin', $user);
    }

    /**
     * The token user is the same account: same entity id, or same identifier for a user without entity (SSO).
     */
    private static function isOwnAccount(Actor $actor, User $user): bool
    {
        $tokenUser = $actor->token?->getUser();
        if ($tokenUser instanceof User) {
            return null !== $user->getId() && $tokenUser->getId() === $user->getId();
        }

        return null !== $tokenUser && $tokenUser->getUserIdentifier() === $user->getUserIdentifier();
    }

    /**
     * @return array<string, bool|string|null> JSON-compatible values compared by a check
     */
    private static function securityValues(UserSecurityInput $input): array
    {
        return [
            'enabled' => $input->enabled,
            'locked' => $input->locked,
            'expiresAt' => $input->expiresAt?->format(\DateTimeInterface::ATOM),
            'credentialsExpiresAt' => $input->credentialsExpiresAt?->format(\DateTimeInterface::ATOM),
        ];
    }

    private static function path(User $user): string
    {
        return sprintf('users/%s/', $user->getId() ?? 'new');
    }

    private function violation(string $message, User $user): ConstraintViolation
    {
        return new ConstraintViolation($this->translator->trans($message), $message, [], $user, '', null);
    }

    private function log(Actor $actor, string $message, User $user): void
    {
        $context = ['entity' => $user];
        if ($actor->isSystem()) {
            $context['username'] = 'system';
        }
        $this->logger->info($this->translator->trans($message, [
            '%name%' => $user->getUsername(),
            '%item%' => $user->getUsername(),
            '%namespace%' => $this->translator->trans('user'),
        ]), $context);
    }

    private function manager(): ObjectManager
    {
        return $this->managerRegistry->getManagerForClass(User::class)
            ?? throw new \LogicException('No entity manager for users.');
    }
}
