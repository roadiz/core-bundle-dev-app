<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Realm;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Effect\UniqueViolations;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Repository\RealmNodeRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\RealmManagementVoter;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Creates, updates and deletes realms on behalf of an actor, as the back-office form does.
 *
 * Votes RealmManagementVoter (CREATE on the new realm, EDIT on the realm before and after the change, DELETE). Values
 * are validated on a detached copy: entity constraints (unique name and serialization group, the credential of the
 * type), a type and a behaviour among the known ones, a changed role among the roles the actor holds (an unheld stored
 * role is kept), and a serialization group changed by superadmins only (it widens the API normalization context).
 * On update, only the changed values are validated (and the credential of a changed type): a stored one may predate
 * a constraint.
 * The password is write-only (see RealmInput): a check result only tells that a new one is given. Changes are saved
 * in one transaction; realm decisions and the HTTP caches of the protected nodes are invalidated after the commit
 * (RealmCacheInvalidationSubscriber). Deleting a realm makes its nodes leave it.
 */
final readonly class RealmManager
{
    private const array TYPES = [RealmInterface::TYPE_PLAIN_PASSWORD, RealmInterface::TYPE_ROLE, RealmInterface::TYPE_USER];
    private const array BEHAVIOURS = [RealmInterface::BEHAVIOUR_NONE, RealmInterface::BEHAVIOUR_DENY, RealmInterface::BEHAVIOUR_HIDE_BLOCKS];

    /**
     * @param array<string, string|list<string>> $rolesHierarchy
     */
    public function __construct(
        private ValidatorInterface $validator,
        private ManagerRegistry $managerRegistry,
        private ActorAuthorizationChecker $authorizationChecker,
        private TransactionRunner $transactionRunner,
        private RealmNodeRepository $realmNodeRepository,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
        #[Autowire(param: 'security.role_hierarchy.roles')]
        private array $rolesHierarchy = [],
    ) {
    }

    /**
     * @throws AccessDeniedException when the actor may not create the realm
     */
    public function checkCreate(Actor $actor, RealmInput $input): CheckResult
    {
        return $this->plan($actor, null, $input)[0];
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not create the realm
     * @throws ValidationFailedException when a value is invalid
     */
    public function create(Actor $actor, RealmInput $input): Realm
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        [$result, $realm] = $this->plan($actor, null, $input);
        $result->throwIfInvalid($input);

        return $this->transactionRunner->run(function () use ($actor, $realm): Realm {
            $this->manager()->persist($realm);
            $this->manager()->flush();
            $this->log($actor, 'realm.%name%.created', $realm);

            return $realm;
        });
    }

    /**
     * @throws AccessDeniedException when the actor may not change the realm
     */
    public function checkUpdate(Actor $actor, Realm $realm, RealmInput $input): CheckResult
    {
        return $this->plan($actor, $realm, $input)[0];
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not change the realm
     * @throws ValidationFailedException when a value is invalid
     */
    public function update(Actor $actor, Realm $realm, RealmInput $input): Realm
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        [$result, $copy] = $this->plan($actor, $realm, $input);
        $result->throwIfInvalid($input);
        if ([] === $result->changes) {
            return $realm;
        }

        return $this->transactionRunner->run(function () use ($actor, $realm, $input, $copy): Realm {
            self::apply($realm, $input, $copy);
            $this->log($actor, 'realm.%name%.updated', $realm);

            return $realm;
        });
    }

    /**
     * Warns about the nodes that would leave the realm.
     *
     * @throws AccessDeniedException when the actor may not delete the realm
     */
    public function checkDelete(Actor $actor, Realm $realm): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, RealmManagementVoter::DELETE, $realm);
        $count = $this->realmNodeRepository->count(['realm' => $realm]);

        return new CheckResult(changes: [
            self::path($realm).'name' => ['from' => $realm->getName(), 'to' => null],
        ], warnings: $count > 0 ? [$this->translator->trans('realm.delete.nodes_left.%count%', ['%count%' => $count])] : []);
    }

    /**
     * Its realm nodes are deleted by the database (inherited ones included).
     *
     * @throws ReadOnlyActorException when the actor is read-only
     * @throws AccessDeniedException  when the actor may not delete the realm
     */
    public function delete(Actor $actor, Realm $realm): void
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkDelete($actor, $realm);

        $this->transactionRunner->run(function () use ($actor, $realm): void {
            $this->log($actor, 'realm.%name%.deleted', $realm);
            $this->manager()->remove($realm);
        });
    }

    /**
     * @return array{CheckResult, Realm} the check result and the detached realm holding the new values
     */
    private function plan(Actor $actor, ?Realm $realm, RealmInput $input): array
    {
        $newPassword = !\in_array($input->plainPassword, [null, ''], true);
        $copy = self::apply(new Realm(), $input, $newPassword ? null : $realm);
        if (null === $realm) {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, RealmManagementVoter::CREATE, $copy);
        } else {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, RealmManagementVoter::EDIT, $realm);
            $this->authorizationChecker->denyAccessUnlessGranted($actor, RealmManagementVoter::EDIT, $copy);
        }

        $violations = UniqueViolations::withoutOwnDuplicates($this->validator->validate($copy), $realm);
        if (!\in_array($copy->getType(), self::TYPES, true)) {
            $violations->add($this->violation($copy, 'The value you selected is not a valid choice.', 'type', $copy->getType()));
        }
        if (!\in_array($copy->getBehaviour(), self::BEHAVIOURS, true)) {
            $violations->add($this->violation($copy, 'The value you selected is not a valid choice.', 'behaviour', $copy->getBehaviour()));
        }
        // As the back-office role list: only a known role the actor holds may be set; a stored one is kept.
        $role = $copy->getRole();
        if (null !== $role && $role !== $realm?->getRole() && !$this->canSetRole($actor, $role)) {
            $violations->add($this->violation($copy, 'The value you selected is not a valid choice.', 'role', $role));
        }
        if ($copy->getSerializationGroup() !== $realm?->getSerializationGroup() && !$this->authorizationChecker->isGranted($actor, 'ROLE_SUPERADMIN')) {
            $violations->add($this->violation($copy, 'realm.serialization_group.superadmin_only', 'serializationGroup', $copy->getSerializationGroup()));
        }

        $from = null !== $realm ? self::values($realm) : [];
        $changes = [];
        foreach (self::values($copy) as $field => $to) {
            if (($from[$field] ?? null) !== $to) {
                $changes[self::path($realm).$field] = ['from' => $from[$field] ?? null, 'to' => $to];
            }
        }
        // The password is never part of a check result: a given one is a change, equal to the stored one or not.
        if ($newPassword) {
            $changes[self::path($realm).'plainPassword'] = ['from' => null, 'to' => null];
        }
        if (null !== $realm) {
            // A stored value may predate a constraint: only the changed values are validated, and the credential of a
            // changed type.
            $typeChanged = $copy->getType() !== $realm->getType();
            $violations = new ConstraintViolationList(array_values(array_filter(
                iterator_to_array($violations),
                fn (ConstraintViolationInterface $violation): bool => isset($changes[self::path($realm).$violation->getPropertyPath()])
                    || ($typeChanged && \in_array($violation->getPropertyPath(), ['role', 'users', 'plainPassword'], true)),
            )));
        }

        return [new CheckResult($violations, $changes), $copy];
    }

    /**
     * Sets the values of the input on $realm, and the hashed password of $passwordHolder, else the new one.
     */
    private static function apply(Realm $realm, RealmInput $input, ?Realm $passwordHolder): Realm
    {
        $group = null !== $input->serializationGroup ? trim($input->serializationGroup) : null;
        // setName() derives a group when there is none: the given group is set after it.
        $realm->setName($input->name)
            ->setType($input->type)
            ->setBehaviour($input->behaviour)
            ->setRole('' !== $input->role ? $input->role : null)
            ->setSerializationGroup('' !== $group ? $group : null)
            ->setUsers(new ArrayCollection(array_values($input->users->toArray())));
        if (null !== $passwordHolder) {
            $realm->copyPasswordFrom($passwordHolder);
        } elseif (!\in_array($input->plainPassword, [null, ''], true)) {
            $realm->setPlainPassword($input->plainPassword);
        }

        return $realm;
    }

    /**
     * @return array<string, mixed> the values compared by a check, the password aside
     */
    private static function values(Realm $realm): array
    {
        $users = array_map(fn (User $user): ?int => $user->getId(), $realm->getUsers()->toArray());
        sort($users);

        return [
            'name' => $realm->getName(),
            'type' => $realm->getType(),
            'behaviour' => $realm->getBehaviour(),
            'role' => $realm->getRole(),
            'serializationGroup' => $realm->getSerializationGroup(),
            'users' => $users,
        ];
    }

    /**
     * A role of the role hierarchy the actor holds; the system sets any role.
     */
    private function canSetRole(Actor $actor, string $role): bool
    {
        if ($actor->isSystem()) {
            return true;
        }
        $hierarchy = $this->rolesHierarchy;
        $known = array_keys($hierarchy);
        array_walk_recursive($hierarchy, function (string $sub) use (&$known): void {
            $known[] = $sub;
        });

        return \in_array($role, $known, true) && $this->authorizationChecker->isGranted($actor, $role);
    }

    private static function path(?Realm $realm): string
    {
        return sprintf('realms/%s/', $realm?->getId() ?? 'new');
    }

    private function log(Actor $actor, string $message, Realm $realm): void
    {
        $context = ['entity' => $realm];
        if ($actor->isSystem()) {
            $context['username'] = 'system';
        }
        $this->logger->info($this->translator->trans($message, ['%name%' => $realm->getName()]), $context);
    }

    private function violation(Realm $root, string $message, string $path, mixed $invalidValue): ConstraintViolation
    {
        return new ConstraintViolation($this->translator->trans($message, [], 'validators'), $message, [], $root, $path, $invalidValue);
    }

    private function manager(): ObjectManager
    {
        return $this->managerRegistry->getManagerForClass(Realm::class)
            ?? throw new \LogicException('No entity manager for realms.');
    }
}
