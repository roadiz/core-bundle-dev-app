<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\User;

use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Effect\UniqueViolations;
use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Event\User\UserJoinedGroupEvent;
use RZ\Roadiz\CoreBundle\Repository\UserRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Chroot\NodeChrootResolver;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\GroupVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\UserVoter;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use RZ\Roadiz\CoreBundle\Security\RecentAuthentication;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Creates users, changes their identifiers, password, locale, details, account state (enabled, locked, expiration
 * dates) and chroot, and deletes them, on behalf of an actor.
 *
 * Votes ROLE_ACCESS_USERS and GroupVoter::ASSIGN on each group given at creation, UserVoter (EDIT, EDIT_DETAIL,
 * EDIT_SECURITY, EDIT_CHROOT, DELETE) on the user, and NodeVoter::READ on a new chroot, which a chrooted actor never
 * removes. A user created by a chrooted manager inherits its chroot, and a chrooted manager never sets the password,
 * email or username of another user: new users without password are invited by email. An operation leaving no active
 * superadmin account (enabled, not locked, not expired) is refused, whoever the actor, and only the system deletes the
 * account of the actor itself.
 *
 * Changing the email, username or password of its own account requires its current password. checkUpdate() only asks for
 * it; update() alone verifies it, logs and limits the wrong ones: a check, dry runs included, never tells whether it is
 * right. An account without password (SSO) requires a recent login in the session of the request instead: an API token or
 * an impersonated user never has one.
 *
 * Values are validated on a detached copy; passwords are never part of a check result nor of a violation. Changes are
 * saved in one transaction; user events are dispatched by the Doctrine listeners during the flush, personal tokens are
 * revoked there too, and the invitation and notification emails are sent after the commit. A user created with groups
 * dispatches UserJoinedGroupEvent for each of them after the flush.
 */
final readonly class UserManager
{
    public function __construct(
        private ValidatorInterface $validator,
        private ManagerRegistry $managerRegistry,
        private UserRepository $userRepository,
        private ActorAuthorizationChecker $authorizationChecker,
        private TransactionRunner $transactionRunner,
        private NodeChrootResolver $chrootResolver,
        private PasswordHasherFactoryInterface $passwordHasherFactory,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
        private EventDispatcherInterface $eventDispatcher,
        private RecentAuthentication $recentAuthentication,
        private RequestStack $requestStack,
        private bool $useGravatar = false,
        private ?RateLimiterFactoryInterface $currentPasswordLimiter = null,
    ) {
    }

    /**
     * @param list<Group> $groups
     *
     * @throws AccessDeniedException when the actor may not create users or assign one of the groups
     */
    public function checkCreate(Actor $actor, UserInput $input, array $groups = []): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, 'ROLE_ACCESS_USERS');
        foreach ($groups as $group) {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, GroupVoter::ASSIGN, $group);
        }

        $violations = $this->validateIdentity(null, $input);
        if ($input->hasPlainPassword() && !$this->canSetCredentialsOfOthers($actor)) {
            $violations->add($this->violation('user.credentials.invitation_only', null, 'plainPassword'));
        }
        $changes = self::identityChanges(null, $input);
        if ([] !== $groups) {
            $changes['users/new/groups'] = ['from' => [], 'to' => array_map(fn (Group $group) => $group->getId(), $groups)];
        }
        if (null !== $chroot = $this->inheritedChroot($actor)) {
            $changes['users/new/chroot'] = ['from' => null, 'to' => $chroot->getId()];
        }
        $warnings = $input->hasPlainPassword() ? [] : [$this->translator->trans('user.invitation.will_be_sent')];

        return new CheckResult($violations, $changes, $warnings);
    }

    /**
     * Without password, the new user is invited by email to set its own, after the commit.
     *
     * @param list<Group> $groups
     *
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not create users or assign one of the groups
     * @throws ValidationFailedException when a value is invalid
     */
    public function create(Actor $actor, UserInput $input, array $groups = []): User
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkCreate($actor, $input, $groups)->throwIfInvalid($input->username);

        return $this->transactionRunner->run(function () use ($actor, $input, $groups): User {
            $user = self::applyIdentity(new User(), $input);
            $user->setChroot($this->inheritedChroot($actor));
            foreach ($groups as $group) {
                $user->addGroup($group);
            }
            // Hashed or invited by UserLifeCycleSubscriber when persisted.
            $user->sendCreationConfirmationEmail(!$input->hasPlainPassword());
            $this->manager()->persist($user);
            $this->manager()->flush();
            foreach ($groups as $group) {
                $this->eventDispatcher->dispatch(new UserJoinedGroupEvent($user, $group));
            }
            $this->log($actor, '%namespace%.%item%.was_created', $user);

            return $user;
        });
    }

    /**
     * @throws AccessDeniedException when the actor may not edit the user
     */
    public function checkUpdate(Actor $actor, User $user, UserInput $input): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, UserVoter::EDIT, $user);

        $violations = $this->validateIdentity($user, $input);
        $changes = self::identityChanges($user, $input);
        if (self::changesCredentials($user, $changes)) {
            if (!self::isOwnAccount($actor, $user)) {
                if (!$this->canSetCredentialsOfOthers($actor)) {
                    $violations->add($this->violation('user.credentials.invitation_only', $user));
                }
            } elseif ('' === $user->getPassword()) {
                if (!$this->hasRecentLogin($actor)) {
                    $violations->add($this->violation('user.credentials.recent_login', $user, 'currentPassword'));
                }
            } elseif (null === $input->currentPassword || '' === $input->currentPassword) {
                $violations->add(new ConstraintViolation($this->translator->trans('current.password.required', domain: 'validators'), 'current.password.required', [], $user, 'currentPassword', null));
            }
        }
        $warnings = \array_key_exists(self::path($user).'email', $changes)
            ? [$this->translator->trans('user.email.change.warning')]
            : [];

        return new CheckResult($violations, $changes, $warnings);
    }

    /**
     * @throws ReadOnlyActorException       when the actor is read-only
     * @throws AccessDeniedException        when the actor may not edit the user
     * @throws ValidationFailedException    when a value is invalid, or the current password is missing or wrong
     * @throws TooManyRequestsHttpException after too many wrong current passwords
     */
    public function update(Actor $actor, User $user, UserInput $input): User
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $result = $this->checkUpdate($actor, $user, $input);
        $result->throwIfInvalid($user);
        if ([] === $result->changes) {
            return $user;
        }
        if ('' !== $user->getPassword() && self::isOwnAccount($actor, $user) && self::changesCredentials($user, $result->changes)) {
            $this->verifyCurrentPassword($actor, $user, (string) $input->currentPassword);
        }

        return $this->transactionRunner->run(function () use ($actor, $user, $input): User {
            $this->withDefaultPicture(self::applyIdentity($user, $input));
            $this->log($actor, '%namespace%.%item%.was_updated', $user);

            return $user;
        });
    }

    /**
     * @throws AccessDeniedException when the actor may not edit the details of the user
     */
    public function checkUpdateDetails(Actor $actor, User $user, UserDetailsInput $input): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, UserVoter::EDIT_DETAIL, $user);

        $copy = self::applyDetails(new User(), $input);
        $violations = new ConstraintViolationList();
        foreach (array_keys(self::detailsValues($input)) as $field) {
            $violations->addAll($this->validator->validateProperty($copy, $field));
        }
        $from = self::detailsValues(UserDetailsInput::fromUser($user));
        $changes = CheckResult::diff(self::path($user), $from, self::detailsValues($input));

        return new CheckResult($violations, $changes);
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not edit the details of the user
     * @throws ValidationFailedException when a value is invalid
     */
    public function updateDetails(Actor $actor, User $user, UserDetailsInput $input): User
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $result = $this->checkUpdateDetails($actor, $user, $input);
        $result->throwIfInvalid($user);
        if ([] === $result->changes) {
            return $user;
        }

        return $this->transactionRunner->run(function () use ($actor, $user, $input): User {
            $this->withDefaultPicture(self::applyDetails($user, $input));
            $this->log($actor, '%namespace%.%item%.was_updated', $user);

            return $user;
        });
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
        $changes = CheckResult::diff(self::path($user), $from, self::securityValues($input));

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
     * The new chroot is at least as narrow as the actor's own: readable to it (NodeVoter::READ, its chroot or a
     * descendant), and a chrooted actor never removes a chroot.
     *
     * @throws AccessDeniedException when the actor may not change the chroot of the user or read the new chroot
     */
    public function checkUpdateChroot(Actor $actor, User $user, ?Node $chroot): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, UserVoter::EDIT_CHROOT, $user);
        $from = $user->getChroot()?->getId();
        if ($from === $chroot?->getId()) {
            return new CheckResult();
        }
        $violations = new ConstraintViolationList();
        if (null !== $chroot) {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeVoter::READ, $chroot);
        } elseif (!$actor->isSystem() && null !== $this->chrootResolver->getChroot($actor->token->getUser())) {
            $violations->add($this->violation('user.chroot.wider_than_own', $user, 'chroot'));
        }

        return new CheckResult($violations, [self::path($user).'chroot' => ['from' => $from, 'to' => $chroot?->getId()]]);
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not change the chroot of the user or read the new chroot
     * @throws ValidationFailedException when the new chroot is wider than the actor's own
     */
    public function updateChroot(Actor $actor, User $user, ?Node $chroot): User
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $result = $this->checkUpdateChroot($actor, $user, $chroot);
        $result->throwIfInvalid($user);
        if ([] === $result->changes) {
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
     * Entity constraints on a detached copy, without the uniqueness found on $stored itself, and identifiers already
     * used by another account to log in (an email used as username, or the reverse). Password violations never hold
     * the password.
     */
    private function validateIdentity(?User $stored, UserInput $input): ConstraintViolationList
    {
        $copy = self::applyIdentity(new User(), $input);
        $validated = $this->validator->validate($copy);
        $copy->setPlainPassword(null);

        $violations = new ConstraintViolationList();
        foreach (UniqueViolations::withoutOwnDuplicates($validated, $stored) as $violation) {
            $violations->add('plainPassword' === $violation->getPropertyPath() ? self::withoutValue($violation) : $violation);
        }
        if ($input->username !== $stored?->getUsername() && self::isUsedByAnother($this->userRepository->findOneBy(['email' => $input->username]), $stored)) {
            $violations->add($this->violation('user.identifier.already_used', $stored, 'username', $input->username));
        }
        if ($input->email !== $stored?->getEmail() && self::isUsedByAnother($this->userRepository->findOneBy(['username' => $input->email]), $stored)) {
            $violations->add($this->violation('user.identifier.already_used', $stored, 'email', $input->email));
        }

        return $violations;
    }

    private static function isUsedByAnother(?User $found, ?User $stored): bool
    {
        return null !== $found && $found !== $stored;
    }

    private static function withoutValue(ConstraintViolationInterface $violation): ConstraintViolation
    {
        $parameters = $violation->getParameters();
        unset($parameters['{{ value }}']);

        return new ConstraintViolation(
            $violation->getMessage(),
            $violation->getMessageTemplate(),
            $parameters,
            null,
            $violation->getPropertyPath(),
            null,
            $violation->getPlural(),
            $violation->getCode(),
        );
    }

    /**
     * @param array<string, array{from: mixed, to: mixed}> $changes
     */
    private static function changesCredentials(User $user, array $changes): bool
    {
        return [] !== array_intersect_key($changes, array_flip([self::path($user).'password', self::path($user).'email', self::path($user).'username']));
    }

    /**
     * Wrong passwords are logged, as failed logins, and count towards the limit; the right one resets it.
     *
     * @throws ValidationFailedException    when the password is wrong
     * @throws TooManyRequestsHttpException after too many wrong ones
     */
    private function verifyCurrentPassword(Actor $actor, User $user, #[\SensitiveParameter] string $password): void
    {
        $limiter = $this->currentPasswordLimiter?->create('user_'.$user->getUserIdentifier());
        $limit = $limiter?->consume();
        $accepted = null === $limit || $limit->isAccepted();
        if ($accepted && $this->passwordHasherFactory->getPasswordHasher($user)->verify($user->getPassword(), $password)) {
            $limiter?->reset();

            return;
        }

        $this->logger->warning($this->translator->trans('user.%name%.current_password.refused', ['%name%' => $user->getUsername()]), $actor->logContext($user));
        if (!$accepted) {
            throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - time()), $this->translator->trans('user.current_password.too_many_attempts'));
        }
        throw new ValidationFailedException($user, new ConstraintViolationList([new ConstraintViolation($this->translator->trans('current.password.invalid', domain: 'validators'), 'current.password.invalid', [], $user, 'currentPassword', null)]));
    }

    /**
     * The user of the actor logged in recently, in the session of the current request.
     */
    private function hasRecentLogin(Actor $actor): bool
    {
        $request = $this->requestStack->getMainRequest();

        return null !== $request
            // The login of an impersonated session is the one of the original user.
            && !$actor->token instanceof SwitchUserToken
            && $this->recentAuthentication->isRecent($request, RecentAuthentication::SUDO_MAX_AGE);
    }

    /**
     * The system, superadmins and unchrooted user managers set the password, email and username of other users.
     */
    private function canSetCredentialsOfOthers(Actor $actor): bool
    {
        return $actor->isSystem()
            || $this->authorizationChecker->isGranted($actor, 'ROLE_SUPERADMIN')
            || null === $this->chrootResolver->getChroot($actor->token->getUser());
    }

    /**
     * A user manager creates users inside its own chroot, unless it is a superadmin.
     */
    private function inheritedChroot(Actor $actor): ?Node
    {
        if ($actor->isSystem() || $this->authorizationChecker->isGranted($actor, 'ROLE_SUPERADMIN')) {
            return null;
        }

        return $this->chrootResolver->getChroot($actor->token->getUser());
    }

    private static function applyIdentity(User $user, UserInput $input): User
    {
        $user->setEmail($input->email);
        $user->setUsername($input->username);
        $user->setLocale($input->locale);
        if ($input->hasPlainPassword()) {
            $user->setPlainPassword($input->plainPassword);
        }

        return $user;
    }

    /**
     * The password is never part of a check result, nor whether one is set: a given password is always a change,
     * without values.
     *
     * @return array<string, array{from: mixed, to: mixed}>
     */
    private static function identityChanges(?User $user, UserInput $input): array
    {
        $from = null !== $user ? ['email' => $user->getEmail(), 'username' => $user->getUsername(), 'locale' => $user->getLocale()] : [];
        $changes = CheckResult::diff(self::path($user), $from, ['email' => $input->email, 'username' => $input->username, 'locale' => $input->locale]);
        if ($input->hasPlainPassword()) {
            $changes[self::path($user).'password'] = ['from' => null, 'to' => null];
        }

        return $changes;
    }

    private static function applyDetails(User $user, UserDetailsInput $input): User
    {
        $user->setPublicName($input->publicName);
        $user->setFirstName($input->firstName);
        $user->setLastName($input->lastName);
        $user->setCompany($input->company);
        $user->setPictureUrl($input->pictureUrl);

        return $user;
    }

    /**
     * @return array<string, string|null>
     */
    private static function detailsValues(UserDetailsInput $input): array
    {
        return [
            'publicName' => $input->publicName,
            'firstName' => $input->firstName,
            'lastName' => $input->lastName,
            'company' => $input->company,
            'pictureUrl' => $input->pictureUrl,
        ];
    }

    private function withDefaultPicture(User $user): void
    {
        if ($this->useGravatar && empty($user->getPictureUrl())) {
            $user->setPictureUrl($user->getGravatarUrl());
        }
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

        if (null === $tokenUser) {
            return false;
        }
        $identifier = $tokenUser->getUserIdentifier();

        // OpenID accounts are identified by email
        return $identifier === $user->getUsername() || (null !== $user->getEmail() && $identifier === $user->getEmail());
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

    private static function path(?User $user): string
    {
        return sprintf('users/%s/', $user?->getId() ?? 'new');
    }

    private function violation(string $message, ?User $user, string $path = '', ?string $value = null): ConstraintViolation
    {
        return new ConstraintViolation($this->translator->trans($message), $message, [], $user, $path, $value);
    }

    private function log(Actor $actor, string $message, User $user): void
    {
        $this->logger->info($this->translator->trans($message, [
            '%name%' => $user->getUsername(),
            '%item%' => $user->getUsername(),
            '%namespace%' => $this->translator->trans('user'),
        ]), $actor->logContext($user));
    }

    private function manager(): ObjectManager
    {
        return $this->managerRegistry->getManagerForClass(User::class)
            ?? throw new \LogicException('No entity manager for users.');
    }
}
