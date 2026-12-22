<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\User;

use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\ImportViolation;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Effect\UniqueViolations;
use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Event\User\UserJoinedGroupEvent;
use RZ\Roadiz\CoreBundle\Event\User\UserLeavedGroupEvent;
use RZ\Roadiz\CoreBundle\Repository\GroupRepository;
use RZ\Roadiz\CoreBundle\Repository\UserRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\GroupVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\UserVoter;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Creates, renames and deletes user groups, changes their roles, and imports or exports them; changes the specific
 * roles and the groups of users, and the members of groups; on behalf of an actor.
 *
 * Votes ROLE_ACCESS_GROUPS to create, import or export, GroupVoter (EDIT, EDIT_ROLES, EDIT_USERS, DELETE, ASSIGN) on
 * the group, and UserVoter (EDIT_ROLES, EDIT_GROUPS) on the user: changing the roles of a group or deleting it requires
 * every role it reaches and the right to change the groups of each of its members. Only roles the actor holds are
 * given or taken away (superadmins hold them all), and setGroupRoles() and setUserRoles() refuse a role unknown to the
 * role hierarchy unless the group or the user already has it (the system may give any role). An operation leaving no
 * active superadmin account is refused, whoever the actor.
 *
 * Changes are saved in one transaction. Groups dispatch no event of their own. Every membership change dispatches
 * UserJoinedGroupEvent or UserLeavedGroupEvent after the flush; deleting a group dispatches UserLeavedGroupEvent for
 * each member before the removal is flushed, while the group still has its id.
 */
final readonly class UserGroupManager
{
    /**
     * @param array<string, string|list<string>> $rolesHierarchy
     */
    public function __construct(
        private ValidatorInterface $validator,
        private ManagerRegistry $managerRegistry,
        private GroupRepository $groupRepository,
        private UserRepository $userRepository,
        private ActorAuthorizationChecker $authorizationChecker,
        private TransactionRunner $transactionRunner,
        private EventDispatcherInterface $eventDispatcher,
        private SerializerInterface $serializer,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
        #[Autowire(param: 'security.role_hierarchy.roles')]
        private array $rolesHierarchy = [],
    ) {
    }

    /**
     * @throws AccessDeniedException when the actor may not manage groups
     */
    public function checkCreateGroup(Actor $actor, GroupInput $input): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, 'ROLE_ACCESS_GROUPS');

        return $this->planName(null, $input);
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not manage groups
     * @throws ValidationFailedException when the name is invalid or already used
     */
    public function createGroup(Actor $actor, GroupInput $input): Group
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkCreateGroup($actor, $input)->throwIfInvalid($input->name);

        return $this->transactionRunner->run(function () use ($actor, $input): Group {
            $group = (new Group())->setName($input->name);
            $this->manager()->persist($group);
            $this->manager()->flush();
            $this->log($actor, '%namespace%.%item%.was_created', $group);

            return $group;
        });
    }

    /**
     * @throws AccessDeniedException when the actor may not edit the group
     */
    public function checkUpdateGroup(Actor $actor, Group $group, GroupInput $input): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, GroupVoter::EDIT, $group);

        return $this->planName($group, $input);
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not edit the group
     * @throws ValidationFailedException when the name is invalid or already used
     */
    public function updateGroup(Actor $actor, Group $group, GroupInput $input): Group
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $result = $this->checkUpdateGroup($actor, $group, $input);
        $result->throwIfInvalid($group);
        if ([] === $result->changes) {
            return $group;
        }

        return $this->transactionRunner->run(function () use ($actor, $group, $input): Group {
            $group->setName($input->name);
            $this->log($actor, '%namespace%.%item%.was_updated', $group);

            return $group;
        });
    }

    /**
     * The members lose the roles of the group: the check counts them as a warning.
     *
     * @throws AccessDeniedException when the actor may not delete the group
     */
    public function checkDeleteGroup(Actor $actor, Group $group): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, GroupVoter::DELETE, $group);
        $violations = new ConstraintViolationList();
        if (null !== $violation = $this->lastSuperAdminViolation($group, [])) {
            $violations->add($violation);
        }
        $count = $this->groupRepository->countMembers($group);

        return new CheckResult($violations, [
            self::path($group).'name' => ['from' => $group->getName(), 'to' => null],
        ], $count > 0 ? [$this->translator->trans('group.delete.members_lose_roles', ['%count%' => $count])] : []);
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not delete the group
     * @throws ValidationFailedException when no active superadmin would be left
     */
    public function deleteGroup(Actor $actor, Group $group): void
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkDeleteGroup($actor, $group)->throwIfInvalid($group);

        $this->transactionRunner->run(function () use ($actor, $group): void {
            foreach ($this->groupRepository->findMembers($group) as $member) {
                $member->removeGroup($group);
                $this->eventDispatcher->dispatch(new UserLeavedGroupEvent($member, $group));
            }
            $this->log($actor, '%namespace%.%item%.was_deleted', $group);
            $this->manager()->remove($group);
        });
    }

    /**
     * @param list<string> $roles the roles of the group, replacing its current ones
     *
     * @throws AccessDeniedException when the actor may not change the roles of the group
     */
    public function checkSetGroupRoles(Actor $actor, Group $group, array $roles): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, GroupVoter::EDIT_ROLES, $group);
        $roles = self::normalizeRoles($roles);
        $current = $group->getRoles();
        $added = array_values(array_diff($roles, $current));
        $removed = array_values(array_diff($current, $roles));

        $violations = new ConstraintViolationList();
        if (null !== $violation = $this->notHeldRolesViolation($actor, [...$added, ...$removed], $group)) {
            $violations->add($violation);
        }
        foreach ($this->unknownRoles($actor, $added) as $role) {
            $violations->add($this->violation('role.%role%.unknown', $group, 'roles', ['%role%' => $role]));
        }
        if (null !== $violation = $this->lastSuperAdminViolation($group, $roles)) {
            $violations->add($violation);
        }
        $changes = [] !== $added || [] !== $removed
            ? [self::path($group).'roles' => ['from' => $current, 'to' => $roles]]
            : [];

        return new CheckResult($violations, $changes);
    }

    /**
     * @param list<string> $roles the roles of the group, replacing its current ones
     *
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not change the roles of the group
     * @throws ValidationFailedException when a changed role is not held by the actor, a new role is unknown, or no
     *                                   active superadmin would be left
     */
    public function setGroupRoles(Actor $actor, Group $group, array $roles): Group
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $result = $this->checkSetGroupRoles($actor, $group, $roles);
        $result->throwIfInvalid($group);
        if ([] === $result->changes) {
            return $group;
        }

        return $this->transactionRunner->run(function () use ($actor, $group, $roles): Group {
            $current = $group->getRoles();
            $group->setRoles(self::normalizeRoles($roles));
            foreach (array_diff($group->getRoles(), $current) as $role) {
                $this->logRole($actor, 'role.%role%.linked_group.%group%', $group, $role);
            }
            foreach (array_diff($current, $group->getRoles()) as $role) {
                $this->logRole($actor, 'role.%role%.removed_from_group.%group%', $group, $role);
            }

            return $group;
        });
    }

    /**
     * Checks a groups import: the JSON list export() writes, `[{"name": …, "roles": […]}]`. Each group is matched by
     * name: a new group is created with its roles, an existing group gains the roles it lacks, none is taken away.
     * Every imported role must be held by the actor (listed in one violation), and an existing group gaining roles
     * requires GroupVoter::EDIT_ROLES. Roles unknown to the role hierarchy are imported: exports carry project roles.
     * Violation paths start with the index of the group, e.g. "[2][name]".
     *
     * An import run by the system, which nobody votes, never gives ROLE_SUPERADMIN to an existing group having members
     * who are not superadmins: the role is skipped, with a warning.
     *
     * @throws AccessDeniedException when the actor may not manage groups, or change the roles of an existing group
     */
    public function checkImport(Actor $actor, string $json): CheckResult
    {
        return $this->planImport($actor, $json)[0];
    }

    /**
     * Imports every group of the file in one transaction, or none.
     *
     * @return list<Group> the groups of the file, in its order
     *
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not manage groups, or change the roles of an existing group
     * @throws ValidationFailedException when the file, a group or a role is invalid, or a role is not held
     */
    public function import(Actor $actor, string $json): array
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        [$result, $writes, $groups] = $this->planImport($actor, $json);
        $result->throwIfInvalid(null);

        return $this->transactionRunner->run(function () use ($actor, $result, $writes, $groups): array {
            foreach ($writes as [$stored, $group, $roles]) {
                $group->setRoles([...$group->getRoles(), ...$roles]);
                if (null === $stored) {
                    $this->manager()->persist($group);
                }
            }
            $this->manager()->flush();
            foreach ($result->warnings as $warning) {
                $this->logger->warning($warning, $actor->logContext());
            }
            foreach ($writes as [$stored, $group]) {
                $this->log($actor, null === $stored ? '%namespace%.%item%.was_created' : '%namespace%.%item%.was_updated', $group);
            }

            return $groups;
        });
    }

    /**
     * Exports a group, or every group, with its name and roles, in the format import() reads.
     *
     * @throws AccessDeniedException when the actor may not manage groups
     */
    public function export(Actor $actor, ?Group $group = null): string
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, 'ROLE_ACCESS_GROUPS');

        return $this->serializer->serialize(
            null !== $group ? [$group] : $this->groupRepository->findAll(),
            'json',
            ['groups' => ['group:export']],
        );
    }

    /**
     * @param list<string> $roles the specific roles of the user, replacing its current ones (group roles are kept)
     *
     * @throws AccessDeniedException when the actor may not change the roles of the user
     */
    public function checkSetUserRoles(Actor $actor, User $user, array $roles): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, UserVoter::EDIT_ROLES, $user);
        $roles = self::normalizeRoles($roles);
        $current = $user->getUserRoles();
        $added = array_values(array_diff($roles, $current));
        $removed = array_values(array_diff($current, $roles));

        $violations = new ConstraintViolationList();
        if (null !== $violation = $this->notHeldRolesViolation($actor, [...$added, ...$removed], $user)) {
            $violations->add($violation);
        }
        foreach ($this->unknownRoles($actor, $added) as $role) {
            $violations->add($this->violation('role.%role%.unknown', $user, 'roles', ['%role%' => $role]));
        }
        if (null !== $violation = $this->lastSuperAdminUserViolation($user, $roles, self::userGroups($user))) {
            $violations->add($violation);
        }
        $changes = [] !== $added || [] !== $removed
            ? [self::userPath($user).'roles' => ['from' => $current, 'to' => $roles]]
            : [];

        return new CheckResult($violations, $changes);
    }

    /**
     * @param list<string> $roles the specific roles of the user, replacing its current ones (group roles are kept)
     *
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not change the roles of the user
     * @throws ValidationFailedException when a changed role is not held by the actor, a new role is unknown, or no
     *                                   active superadmin would be left
     */
    public function setUserRoles(Actor $actor, User $user, array $roles): User
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $result = $this->checkSetUserRoles($actor, $user, $roles);
        $result->throwIfInvalid($user);
        if ([] === $result->changes) {
            return $user;
        }

        return $this->transactionRunner->run(function () use ($actor, $user, $roles): User {
            $current = $user->getUserRoles();
            $user->setUserRoles(self::normalizeRoles($roles));
            foreach (array_diff($user->getUserRoles(), $current) as $role) {
                $this->logUser($actor, 'user.%user%.role.%role%.linked', $user, ['%role%' => $role]);
            }
            if ([] !== array_diff($current, $user->getUserRoles())) {
                $this->logUser($actor, 'user.%name%.role_removed', $user);
            }

            return $user;
        });
    }

    /**
     * Groups of a user, from the user pages: each group added or removed requires GroupVoter::ASSIGN.
     *
     * @param list<Group> $groups the groups of the user, replacing its current ones
     *
     * @throws AccessDeniedException when the actor may not change the groups of the user, or assign one of the added
     *                               or removed groups
     */
    public function checkSetUserGroups(Actor $actor, User $user, array $groups): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, UserVoter::EDIT_GROUPS, $user);
        [$added, $removed] = self::groupsDiff($user, $groups);
        foreach ([...$added, ...$removed] as $group) {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, GroupVoter::ASSIGN, $group);
        }

        return $this->planMembership($user, $groups, $added, $removed);
    }

    /**
     * @param list<Group> $groups the groups of the user, replacing its current ones
     *
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not change the groups of the user, or assign one of the
     *                                   added or removed groups
     * @throws ValidationFailedException when no active superadmin would be left
     */
    public function setUserGroups(Actor $actor, User $user, array $groups): User
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkSetUserGroups($actor, $user, $groups)->throwIfInvalid($user);

        return $this->changeMembership($actor, $user, ...self::groupsDiff($user, $groups));
    }

    /**
     * Adds a member to a group, from the group pages.
     *
     * @throws AccessDeniedException when the actor may not change the members of the group or the groups of the user
     */
    public function checkAddMember(Actor $actor, Group $group, User $user): CheckResult
    {
        $this->denyUnlessMembersEditable($actor, $group, $user);
        $groups = [...self::userGroups($user), $group];

        return $this->planMembership($user, $groups, ...self::groupsDiff($user, $groups));
    }

    /**
     * @throws ReadOnlyActorException when the actor is read-only
     * @throws AccessDeniedException  when the actor may not change the members of the group or the groups of the user
     */
    public function addMember(Actor $actor, Group $group, User $user): User
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkAddMember($actor, $group, $user)->throwIfInvalid($user);

        return $this->changeMembership($actor, $user, ...self::groupsDiff($user, [...self::userGroups($user), $group]));
    }

    /**
     * Removes a member from a group, from the group pages.
     *
     * @throws AccessDeniedException when the actor may not change the members of the group or the groups of the user
     */
    public function checkRemoveMember(Actor $actor, Group $group, User $user): CheckResult
    {
        $this->denyUnlessMembersEditable($actor, $group, $user);
        $groups = self::withoutGroup($user, $group);

        return $this->planMembership($user, $groups, ...self::groupsDiff($user, $groups));
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not change the members of the group or the groups of the
     *                                   user
     * @throws ValidationFailedException when no active superadmin would be left
     */
    public function removeMember(Actor $actor, Group $group, User $user): User
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkRemoveMember($actor, $group, $user)->throwIfInvalid($user);

        return $this->changeMembership($actor, $user, ...self::groupsDiff($user, self::withoutGroup($user, $group)));
    }

    /**
     * @return array{CheckResult, list<array{?Group, Group, list<string>}>, list<Group>} the check result, the groups
     *                                                                                   to save (stored group or null, group to save, roles to add) and the groups of the file
     */
    private function planImport(Actor $actor, string $json): array
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, 'ROLE_ACCESS_GROUPS');
        $entries = null;
        $violations = $this->validator->validate($json, [new Assert\NotBlank(), new Assert\Json()]);
        if (0 === $violations->count()) {
            $entries = json_decode($json, true);
            $violations = $this->validator->validate($entries, self::importConstraints());
        }
        if ($violations->count() > 0 || !\is_array($entries)) {
            return [new CheckResult($violations), [], []];
        }
        /** @var list<array{name: string, roles?: array<string>}> $entries */
        $violations = new ConstraintViolationList();
        $changes = [];
        $warnings = [];
        $denied = [];
        $writes = [];
        $groups = [];
        $names = [];
        foreach ($entries as $i => $entry) {
            $roles = self::normalizeRoles(array_values($entry['roles'] ?? []));
            foreach ($roles as $role) {
                if (!$this->holdsRole($actor, $role)) {
                    $denied[$role] = $role;
                }
            }
            $key = UniqueViolations::collationKey($entry['name']);
            if (isset($names[$key])) {
                $violations->add(new ConstraintViolation($this->translator->trans('This value is already used.', [], 'validators'), 'This value is already used.', [], null, sprintf('[%d][name]', $i), $entry['name']));
                continue;
            }
            $names[$key] = true;
            $stored = $this->groupRepository->findOneByName($entry['name']);
            $group = $stored ?? (new Group())->setName($entry['name']);
            $added = array_values(array_diff($roles, $group->getRoles()));
            if ($actor->isSystem() && null !== $stored && \in_array('ROLE_SUPERADMIN', $added, true) && $this->hasMemberNotSuperAdmin($stored)) {
                $added = array_values(array_diff($added, ['ROLE_SUPERADMIN']));
                $warnings[] = $this->translator->trans('group.%group%.import.superadmin_skipped', ['%group%' => $stored->getName()]);
            }
            if (null === $stored) {
                foreach ($this->planName(null, new GroupInput($entry['name']))->violations as $violation) {
                    $violations->add(ImportViolation::atPath($violation, sprintf('[%d]', $i)));
                }
            } elseif ([] !== $added) {
                $this->authorizationChecker->denyAccessUnlessGranted($actor, GroupVoter::EDIT_ROLES, $stored);
            }
            $groups[] = $group;
            if (null === $stored || [] !== $added) {
                $writes[] = [$stored, $group, $added];
                $path = null !== $stored ? self::path($stored) : sprintf('groups/new-%d/', $i);
                $changes[$path.'roles'] = ['from' => $stored?->getRoles() ?? [], 'to' => [...$group->getRoles(), ...$added]];
            }
        }
        if ([] !== $denied) {
            $violations->add($this->violation('group.import.roles_not_granted.%roles%', null, '', ['%roles%' => implode(', ', $denied)]));
        }

        return [new CheckResult($violations, $changes, $warnings), $writes, $groups];
    }

    private function hasMemberNotSuperAdmin(Group $group): bool
    {
        foreach ($this->groupRepository->findMembers($group) as $member) {
            if (!$member->isSuperAdmin()) {
                return true;
            }
        }

        return false;
    }

    private static function importConstraints(): Constraint
    {
        return new Assert\Sequentially([
            new Assert\NotNull(),
            new Assert\Type('list'),
            new Assert\All(new Assert\Collection(fields: [
                'name' => [new Assert\Type('string'), new Assert\NotBlank()],
                'roles' => new Assert\Optional([new Assert\Type('array'), new Assert\All(new Assert\Type('string'))]),
            ], allowExtraFields: true)),
        ]);
    }

    private function planName(?Group $group, GroupInput $input): CheckResult
    {
        $copy = (new Group())->setName($input->name);
        $violations = UniqueViolations::withoutOwnDuplicates($this->validator->validate($copy), $group);
        $changes = $input->name !== $group?->getName()
            ? [self::path($group).'name' => ['from' => $group?->getName(), 'to' => $input->name]]
            : [];

        return new CheckResult($violations, $changes);
    }

    /**
     * Superadmins hold every role; the system gives any role.
     */
    private function holdsRole(Actor $actor, string $role): bool
    {
        return $this->authorizationChecker->isGranted($actor, 'ROLE_SUPERADMIN')
            || $this->authorizationChecker->isGranted($actor, $role);
    }

    /**
     * The violation listing the given or taken away roles the actor does not hold.
     *
     * @param list<string> $roles
     */
    private function notHeldRolesViolation(Actor $actor, array $roles, Group|User $root): ?ConstraintViolation
    {
        $notHeld = array_filter($roles, fn (string $role) => !$this->holdsRole($actor, $role));
        if ([] === $notHeld) {
            return null;
        }

        return $this->violation('role.%roles%.not_held', $root, 'roles', ['%roles%' => implode(', ', $notHeld)]);
    }

    /**
     * Roles not in the role hierarchy, given by another actor than the system.
     *
     * @param list<string> $roles
     *
     * @return list<string>
     */
    private function unknownRoles(Actor $actor, array $roles): array
    {
        if ($actor->isSystem()) {
            return [];
        }
        $hierarchy = $this->rolesHierarchy;
        $known = array_fill_keys(array_keys($hierarchy), true);
        array_walk_recursive($hierarchy, function (string $role) use (&$known): void {
            $known[$role] = true;
        });

        return array_values(array_filter($roles, fn (string $role) => !isset($known[$role])));
    }

    /**
     * The violation refusing to take ROLE_SUPERADMIN away from the members of $group, when no other active superadmin
     * would be left.
     *
     * @param list<string> $roles the roles the group keeps
     */
    private function lastSuperAdminViolation(Group $group, array $roles): ?ConstraintViolation
    {
        if (!\in_array('ROLE_SUPERADMIN', $group->getRoles(), true) || \in_array('ROLE_SUPERADMIN', $roles, true)) {
            return null;
        }
        // ponytail: no lock, two concurrent requests may each pass this count; lock the superadmin rows (SELECT … FOR UPDATE) if it matters.
        if ($this->userRepository->countActiveSuperAdmins([], $group) > 0) {
            return null;
        }

        return $this->violation('user.last_active_superadmin', $group);
    }

    private function denyUnlessMembersEditable(Actor $actor, Group $group, User $user): void
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, GroupVoter::EDIT_USERS, $group);
        $this->authorizationChecker->denyAccessUnlessGranted($actor, UserVoter::EDIT_GROUPS, $user);
    }

    /**
     * @param list<Group> $groups  the groups the user would have
     * @param list<Group> $added
     * @param list<Group> $removed
     */
    private function planMembership(User $user, array $groups, array $added, array $removed): CheckResult
    {
        $violations = new ConstraintViolationList();
        if (null !== $violation = $this->lastSuperAdminUserViolation($user, $user->getUserRoles(), $groups)) {
            $violations->add($violation);
        }
        $changes = [] !== $added || [] !== $removed
            ? [self::userPath($user).'groups' => ['from' => self::groupIds(self::userGroups($user)), 'to' => self::groupIds($groups)]]
            : [];

        return new CheckResult($violations, $changes);
    }

    /**
     * @param list<Group> $added
     * @param list<Group> $removed
     */
    private function changeMembership(Actor $actor, User $user, array $added, array $removed): User
    {
        if ([] === $added && [] === $removed) {
            return $user;
        }

        return $this->transactionRunner->run(function () use ($actor, $user, $added, $removed): User {
            foreach ($removed as $group) {
                $user->removeGroup($group);
            }
            foreach ($added as $group) {
                $user->addGroup($group);
            }
            $this->manager()->flush();
            foreach ($removed as $group) {
                $this->eventDispatcher->dispatch(new UserLeavedGroupEvent($user, $group));
                $this->logUser($actor, 'user.%user%.group.%group%.removed', $user, ['%group%' => $group->getName()]);
            }
            foreach ($added as $group) {
                $this->eventDispatcher->dispatch(new UserJoinedGroupEvent($user, $group));
                $this->logUser($actor, 'user.%user%.group.%group%.linked', $user, ['%group%' => $group->getName()]);
            }

            return $user;
        });
    }

    /**
     * @param list<Group> $groups
     *
     * @return array{list<Group>, list<Group>} the groups added to and removed from the user
     */
    private static function groupsDiff(User $user, array $groups): array
    {
        $current = self::userGroups($user);
        $currentIds = self::groupIds($current);
        $ids = self::groupIds($groups);
        $added = [];
        foreach ($groups as $group) {
            if (!\in_array($group->getId(), $currentIds, true) && !isset($added[$group->getId()])) {
                $added[$group->getId()] = $group;
            }
        }

        return [
            array_values($added),
            array_values(array_filter($current, fn (Group $group) => !\in_array($group->getId(), $ids, true))),
        ];
    }

    /**
     * @return list<Group>
     */
    private static function userGroups(User $user): array
    {
        /** @var list<Group> $groups */
        $groups = array_values($user->getGroups()->toArray());

        return $groups;
    }

    /**
     * @return list<Group>
     */
    private static function withoutGroup(User $user, Group $group): array
    {
        return array_values(array_filter(self::userGroups($user), fn (Group $userGroup) => $userGroup->getId() !== $group->getId()));
    }

    /**
     * @param array<Group> $groups
     *
     * @return list<int|string|null>
     */
    private static function groupIds(array $groups): array
    {
        return array_values(array_unique(array_map(fn (Group $group) => $group->getId(), $groups)));
    }

    /**
     * The violation refusing to take ROLE_SUPERADMIN away from an active $user, directly or with a group, when no
     * other active superadmin would be left.
     *
     * @param array<string> $roles  the specific roles the user would have
     * @param array<Group>  $groups the groups the user would have
     */
    private function lastSuperAdminUserViolation(User $user, array $roles, array $groups): ?ConstraintViolation
    {
        if (!\in_array('ROLE_SUPERADMIN', $user->getRoles(), true) || !UserSecurityInput::fromUser($user)->isActive()) {
            return null;
        }
        foreach ([$roles, ...array_map(fn (Group $group) => $group->getRoles(), $groups)] as $kept) {
            if (\in_array('ROLE_SUPERADMIN', $kept, true)) {
                return null;
            }
        }
        // ponytail: no lock, two concurrent requests may each pass this count; lock the superadmin rows (SELECT … FOR UPDATE) if it matters.
        if ($this->userRepository->countActiveSuperAdmins([$user->getId()]) > 0) {
            return null;
        }

        return $this->violation('user.last_active_superadmin', $user);
    }

    /**
     * @param list<string> $roles
     *
     * @return list<string>
     */
    private static function normalizeRoles(array $roles): array
    {
        return array_values(array_unique(array_filter($roles, fn (string $role) => '' !== $role)));
    }

    private static function path(?Group $group): string
    {
        return sprintf('groups/%s/', $group?->getId() ?? 'new');
    }

    private static function userPath(User $user): string
    {
        return sprintf('users/%s/', $user->getId() ?? 'new');
    }

    /**
     * @param array<string, string|int> $parameters
     */
    private function violation(string $message, Group|User|null $root, string $path = '', array $parameters = []): ConstraintViolation
    {
        return new ConstraintViolation($this->translator->trans($message, $parameters), $message, $parameters, $root, $path, null);
    }

    private function log(Actor $actor, string $message, Group $group): void
    {
        $this->logger->info($this->translator->trans($message, [
            '%name%' => $group->getName(),
            '%item%' => $group->getName(),
            '%namespace%' => $this->translator->trans('group'),
        ]), $actor->logContext($group));
    }

    private function logRole(Actor $actor, string $message, Group $group, string $role): void
    {
        $this->logger->info($this->translator->trans($message, [
            '%role%' => $role,
            '%group%' => $group->getName(),
        ]), $actor->logContext($group));
    }

    /**
     * @param array<string, string> $parameters
     */
    private function logUser(Actor $actor, string $message, User $user, array $parameters = []): void
    {
        $this->logger->info($this->translator->trans($message, [
            '%user%' => $user->getUsername(),
            '%name%' => $user->getUsername(),
            ...$parameters,
        ]), $actor->logContext($user));
    }

    private function manager(): ObjectManager
    {
        return $this->managerRegistry->getManagerForClass(Group::class)
            ?? throw new \LogicException('No entity manager for groups.');
    }
}
