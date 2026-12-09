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
use RZ\Roadiz\CoreBundle\Event\User\UserLeavedGroupEvent;
use RZ\Roadiz\CoreBundle\Repository\GroupRepository;
use RZ\Roadiz\CoreBundle\Repository\UserRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\GroupVoter;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Creates, renames and deletes user groups, changes their roles, and imports or exports them, on behalf of an actor.
 *
 * Votes ROLE_ACCESS_GROUPS to create, import or export, and GroupVoter (EDIT, EDIT_ROLES, DELETE) on the group:
 * changing the roles of a group or deleting it requires every role it reaches and the right to change the groups of
 * each of its members. Only roles the actor holds are given or taken away (superadmins hold them all), and
 * setGroupRoles() refuses a role unknown to the role hierarchy unless the group already has it (the system may give
 * any role). An operation leaving no active superadmin account is refused, whoever the actor.
 *
 * Changes are saved in one transaction. Groups dispatch no event of their own; deleting a group dispatches
 * UserLeavedGroupEvent for each member before the removal is flushed, while the group still has its id.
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
     * @throws AccessDeniedException when the actor may not change the roles of the group, or give or take away one of
     *                               the changed roles
     */
    public function checkSetGroupRoles(Actor $actor, Group $group, array $roles): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, GroupVoter::EDIT_ROLES, $group);
        $roles = self::normalizeRoles($roles);
        $current = $group->getRoles();
        $added = array_values(array_diff($roles, $current));
        $removed = array_values(array_diff($current, $roles));
        foreach ([...$added, ...$removed] as $role) {
            if (!$this->holdsRole($actor, $role)) {
                throw new AccessDeniedException(sprintf('You cannot give or take away the role "%s".', $role));
            }
        }

        $violations = new ConstraintViolationList();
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
     * @throws AccessDeniedException     when the actor may not change the roles of the group, or give or take away one
     *                                   of the changed roles
     * @throws ValidationFailedException when a new role is unknown, or no active superadmin would be left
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

        return $this->transactionRunner->run(function () use ($actor, $writes, $groups): array {
            foreach ($writes as [$stored, $group, $roles]) {
                $group->setRoles([...$group->getRoles(), ...$roles]);
                if (null === $stored) {
                    $this->manager()->persist($group);
                }
            }
            $this->manager()->flush();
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
                $violations->add(new ConstraintViolation('This value is already used.', 'This value is already used.', [], null, sprintf('[%d][name]', $i), $entry['name']));
                continue;
            }
            $names[$key] = true;
            $stored = $this->groupRepository->findOneByName($entry['name']);
            $group = $stored ?? (new Group())->setName($entry['name']);
            $added = array_values(array_diff($roles, $group->getRoles()));
            if (null === $stored) {
                foreach ($this->planName(null, new GroupInput($entry['name']))->violations as $violation) {
                    $violations->add(self::atIndex($violation, $i));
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

        return [new CheckResult($violations, $changes), $writes, $groups];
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

    private static function atIndex(ConstraintViolationInterface $violation, int $i): ConstraintViolation
    {
        $property = $violation->getPropertyPath();

        return new ConstraintViolation(
            $violation->getMessage(),
            $violation->getMessageTemplate(),
            $violation->getParameters(),
            null,
            sprintf('[%d]', $i).('' !== $property ? '['.$property.']' : ''),
            $violation->getInvalidValue(),
            $violation->getPlural(),
            $violation->getCode(),
        );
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

    /**
     * @param array<string, string|int> $parameters
     */
    private function violation(string $message, ?Group $group, string $path = '', array $parameters = []): ConstraintViolation
    {
        return new ConstraintViolation($this->translator->trans($message, $parameters), $message, $parameters, $group, $path, null);
    }

    private function log(Actor $actor, string $message, Group $group): void
    {
        $this->logger->info($this->translator->trans($message, [
            '%name%' => $group->getName(),
            '%item%' => $group->getName(),
            '%namespace%' => $this->translator->trans('group'),
        ]), $this->context($actor, $group));
    }

    private function logRole(Actor $actor, string $message, Group $group, string $role): void
    {
        $this->logger->info($this->translator->trans($message, [
            '%role%' => $role,
            '%group%' => $group->getName(),
        ]), $this->context($actor, $group));
    }

    /**
     * @return array<string, mixed>
     */
    private function context(Actor $actor, Group $group): array
    {
        $context = ['entity' => $group];
        if ($actor->isSystem()) {
            $context['username'] = 'system';
        }

        return $context;
    }

    private function manager(): ObjectManager
    {
        return $this->managerRegistry->getManagerForClass(Group::class)
            ?? throw new \LogicException('No entity manager for groups.');
    }
}
