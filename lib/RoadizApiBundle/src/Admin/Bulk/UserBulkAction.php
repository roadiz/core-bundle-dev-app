<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Bulk;

use RZ\Roadiz\ApiBundle\Repository\AdminUserRepository;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Repository\UserRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\UserVoter;
use RZ\Roadiz\CoreBundle\User\UserManager;
use RZ\Roadiz\CoreBundle\User\UserSecurityInput;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Enables (`enable`), disables (`disable`) or deletes (`delete`) the users of the `User` listing, through
 * UserManager::updateSecurity() (UserVoter::EDIT_SECURITY) and UserManager::delete() (UserVoter::DELETE), as the
 * back-office bulk actions. A user the service refuses (its own account, the last active superadmin) is refused; a
 * selection to disable or delete holding every active superadmin is a violation (422, dry run included).
 *
 * @experimental the contract may still change
 */
final readonly class UserBulkAction implements AdminBulkActionInterface
{
    public function __construct(
        private UserManager $userManager,
        private TransactionRunner $transactionRunner,
        private ActorAuthorizationChecker $authorizationChecker,
        private AdminUserRepository $userRepository,
        private UserRepository $coreUserRepository,
        private TranslatorInterface $translator,
    ) {
    }

    #[\Override]
    public static function getResourceClass(): string
    {
        return User::class;
    }

    #[\Override]
    public static function getOperation(): ?string
    {
        return null;
    }

    #[\Override]
    public static function getNames(): array
    {
        return ['enable', 'disable', 'delete'];
    }

    #[\Override]
    public function resolveParameters(Actor $actor, string $name, array $parameters): array
    {
        return ['action' => $name];
    }

    #[\Override]
    public function findReadable(Actor $actor, array $ids): array
    {
        return array_values(array_filter(
            $this->userRepository->findByIds($ids),
            fn (User $user) => $this->authorizationChecker->isGranted($actor, UserVoter::VIEW, $user),
        ));
    }

    #[\Override]
    public function isGranted(Actor $actor, object $item, array $parameters): bool
    {
        \assert($item instanceof User);
        try {
            return $this->checkOne($actor, $item, $parameters)->isValid();
        } catch (AccessDeniedException) {
            return false;
        }
    }

    #[\Override]
    public function check(Actor $actor, array $items, array $parameters): CheckResult
    {
        $violations = new ConstraintViolationList();
        $changes = [];
        foreach (self::users($items) as $user) {
            $check = $this->checkOne($actor, $user, $parameters);
            $violations->addAll($check->violations);
            $changes = [...$changes, ...$check->changes];
        }
        if ('enable' !== $parameters['action'] && $this->leavesNoActiveSuperAdmin(self::users($items))) {
            $violations->add(new ConstraintViolation($this->translator->trans('user.last_active_superadmin'), 'user.last_active_superadmin', [], null, 'ids', null));
        }

        return new CheckResult($violations, $changes);
    }

    #[\Override]
    public function apply(Actor $actor, array $items, array $parameters): void
    {
        // One transaction: a user changed earlier no longer counts as an active superadmin for the next ones.
        $this->transactionRunner->run(function () use ($actor, $items, $parameters): void {
            foreach (self::users($items) as $user) {
                if ('delete' === $parameters['action']) {
                    $this->userManager->delete($actor, $user);
                } else {
                    $this->userManager->updateSecurity($actor, $user, self::input($user, $parameters));
                }
            }
        });
    }

    /**
     * Whether disabling or deleting these users together would leave no active superadmin: each one alone may pass.
     *
     * @param list<User> $users
     */
    private function leavesNoActiveSuperAdmin(array $users): bool
    {
        $superAdmins = array_filter(
            $users,
            fn (User $user) => \in_array('ROLE_SUPERADMIN', $user->getRoles(), true) && UserSecurityInput::fromUser($user)->isActive(),
        );

        // ponytail: no lock, as UserManager: two concurrent requests may each pass this count.
        return [] !== $superAdmins
            && 0 === $this->coreUserRepository->countActiveSuperAdmins(array_map(fn (User $user) => $user->getId(), $users));
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function checkOne(Actor $actor, User $user, array $parameters): CheckResult
    {
        return 'delete' === $parameters['action']
            ? $this->userManager->checkDelete($actor, $user)
            : $this->userManager->checkUpdateSecurity($actor, $user, self::input($user, $parameters));
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private static function input(User $user, array $parameters): UserSecurityInput
    {
        $input = UserSecurityInput::fromUser($user);
        $input->enabled = 'enable' === $parameters['action'];

        return $input;
    }

    /**
     * @param list<object> $items
     *
     * @return list<User>
     */
    private static function users(array $items): array
    {
        return array_map(fn (object $item) => $item instanceof User ? $item : throw new \LogicException('Not a user.'), $items);
    }
}
