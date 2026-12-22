<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Helper\DoctrineTrait;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Event\User\UserLeavedGroupEvent;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use RZ\Roadiz\CoreBundle\User\GroupInput;
use RZ\Roadiz\CoreBundle\User\UserGroupManager;
use RZ\Roadiz\CoreBundle\User\UserManager;
use RZ\Roadiz\CoreBundle\User\UserSecurityInput;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * UserGroupManager votes GroupVoter for an explicit actor, checks without any effect, only gives or takes away roles
 * the actor holds, never leaves no active superadmin, and imports groups without adding roles unvoted.
 */
final class UserGroupManagerTest extends WebTestCase
{
    use DoctrineTrait;

    private const array GROUP_MANAGER_ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_GROUPS'];

    private KernelBrowser $client;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
    }

    #[\Override]
    protected function tearDown(): void
    {
        static::getContainer()->get('doctrine')->resetManager();
        $em = $this->em();
        foreach (array_reverse($this->created) as [$class, $id]) {
            $entity = $em->find($class, $id);
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }

        parent::tearDown();
    }

    public function testGroupsAreCreatedRenamedAndDeletedWithVotes(): void
    {
        $actor = $this->actor(self::GROUP_MANAGER_ROLES);
        try {
            $this->manager()->checkCreateGroup($this->actor(['ROLE_BACKEND_USER']), new GroupInput('denied'));
            self::fail('Creating a group requires ROLE_ACCESS_GROUPS.');
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
        }
        try {
            $this->manager()->createGroup($this->actor(self::GROUP_MANAGER_ROLES, readOnly: true), new GroupInput('read-only'));
            self::fail('A read-only actor only checks.');
        } catch (ReadOnlyActorException) {
            $this->addToAssertionCount(1);
        }

        $name = 'user-group-manager-'.uniqid();
        $group = $this->manager()->createGroup($actor, new GroupInput($name));
        $this->created[] = [Group::class, (int) $group->getId()];
        self::assertSame(['name'], $this->paths($this->manager()->checkCreateGroup($actor, new GroupInput(strtoupper($name)))->violations));
        self::assertSame(['name'], $this->paths($this->manager()->checkCreateGroup($actor, new GroupInput(''))->violations));

        // Its own name, whatever the case, is not a duplicate.
        $check = $this->manager()->checkUpdateGroup($actor, $group, new GroupInput(strtoupper($name)));
        self::assertTrue($check->isValid());
        $this->manager()->updateGroup($actor, $group, new GroupInput($name.'-renamed'));
        self::assertSame($name.'-renamed', $this->reload($group)?->getName());

        $group = $this->reload($group);
        self::assertInstanceOf(Group::class, $group);
        $id = $group->getId();
        $this->manager()->deleteGroup($actor, $group);
        $this->em()->clear();
        self::assertNull($this->em()->find(Group::class, $id));
    }

    public function testDeletionWarnsAndDispatchesLeaveEventsForEachMember(): void
    {
        $group = $this->createGroup(['ROLE_BACKEND_USER']);
        $members = [$this->createUser(['ROLE_BACKEND_USER'], $group), $this->createUser(['ROLE_BACKEND_USER'], $group)];
        $actor = $this->actor([...self::GROUP_MANAGER_ROLES, 'ROLE_ACCESS_USERS']);

        $check = $this->manager()->checkDeleteGroup($actor, $group);
        self::assertTrue($check->isValid());
        self::assertCount(1, $check->warnings);
        self::assertStringContainsString('2', $check->warnings[0]);

        $groupIds = new \ArrayObject();
        static::getContainer()->get('event_dispatcher')->addListener(
            UserLeavedGroupEvent::class,
            function (UserLeavedGroupEvent $event) use ($groupIds): void {
                // Dispatched while the group still has its id.
                $groupIds[] = $event->getGroup()->getId();
            }
        );
        $groupId = $group->getId();
        $this->manager()->deleteGroup($actor, $group);

        self::assertSame([$groupId, $groupId], $groupIds->getArrayCopy());
        $this->em()->clear();
        self::assertNull($this->em()->find(Group::class, $groupId));
        foreach ($members as $member) {
            self::assertSame([], $this->em()->find(User::class, $member->getId())?->getGroups()->toArray());
        }
    }

    public function testOnlyHeldRolesAreGivenOrTakenAway(): void
    {
        $group = $this->createGroup(['ROLE_BACKEND_USER']);
        $actor = $this->actor([...self::GROUP_MANAGER_ROLES, 'ROLE_ACCESS_NODES']);

        // A role the actor lacks is a violation, not a denial.
        self::assertSame(['roles'], $this->paths($this->manager()->checkSetGroupRoles($actor, $group, ['ROLE_BACKEND_USER', 'ROLE_ACCESS_SETTINGS'])->violations));

        $check = $this->manager()->checkSetGroupRoles($actor, $group, ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES']);
        self::assertSame(['from' => ['ROLE_BACKEND_USER'], 'to' => ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES']], $check->changes['groups/'.$group->getId().'/roles']);
        self::assertSame(['ROLE_BACKEND_USER'], $this->reload($group)?->getRoles(), 'check has no effect');

        $group = $this->reload($group);
        self::assertInstanceOf(Group::class, $group);
        $this->manager()->setGroupRoles($actor, $group, ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES']);
        self::assertSame(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES'], $this->reload($group)?->getRoles());

        // A group whose roles the actor lacks, even partly, is not touched.
        $elevated = $this->createGroup(['ROLE_BACKEND_USER', 'ROLE_ACCESS_SETTINGS']);
        try {
            $this->manager()->checkSetGroupRoles($actor, $elevated, ['ROLE_BACKEND_USER']);
            self::fail('Changing the roles of a group requires every role it reaches.');
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
        }
    }

    public function testRolesOfAGroupAreChangedOnlyIfEveryMemberIsWithinReach(): void
    {
        $group = $this->createGroup(['ROLE_BACKEND_USER']);
        $this->createUser(['ROLE_BACKEND_USER', 'ROLE_ACCESS_SETTINGS'], $group);
        $actor = $this->actor([...self::GROUP_MANAGER_ROLES, 'ROLE_ACCESS_USERS', 'ROLE_ACCESS_NODES']);
        // As in a request: the members are loaded from the database.
        $group = $this->reload($group);
        self::assertInstanceOf(Group::class, $group);

        foreach ([
            fn () => $this->manager()->checkSetGroupRoles($actor, $group, ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES']),
            fn () => $this->manager()->checkDeleteGroup($actor, $group),
            fn () => $this->manager()->checkImport($actor, (string) json_encode([['name' => $group->getName(), 'roles' => ['ROLE_ACCESS_NODES']]])),
        ] as $i => $check) {
            try {
                $check();
                self::fail(sprintf('Operation %d needs to change the groups of a member holding a role the actor lacks.', $i));
            } catch (AccessDeniedException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testMembersAreVotedAsStoredWhateverTheLoadedGroup(): void
    {
        $group = $this->createGroup(['ROLE_BACKEND_USER']);
        $this->createUser(['ROLE_BACKEND_USER', 'ROLE_ACCESS_SETTINGS'], $group);
        // Group::$users, the inverse side, is not updated by User::addGroup().
        self::assertCount(0, $group->getUsers());
        $actor = $this->actor([...self::GROUP_MANAGER_ROLES, 'ROLE_ACCESS_USERS', 'ROLE_ACCESS_NODES']);

        $this->expectException(AccessDeniedException::class);
        $this->manager()->checkDeleteGroup($actor, $group);
    }

    public function testUnknownRolesAreRefusedUnlessKeptOrGivenByTheSystem(): void
    {
        $group = $this->createGroup(['ROLE_BACKEND_USER', 'ROLE_PROJECT_KEPT']);
        $superAdmin = $this->actor(['ROLE_SUPERADMIN']);

        $check = $this->manager()->checkSetGroupRoles($superAdmin, $group, ['ROLE_BACKEND_USER', 'ROLE_PROJECT_KEPT', 'ROLE_TYPO']);
        self::assertSame(['roles'], $this->paths($check->violations));
        self::assertTrue($this->manager()->checkSetGroupRoles($superAdmin, $group, ['ROLE_PROJECT_KEPT'])->isValid());
        self::assertTrue($this->manager()->checkSetGroupRoles(Actor::system(), $group, ['ROLE_PROJECT_NEW'])->isValid());
    }

    public function testLastActiveSuperAdminGroupIsKept(): void
    {
        $group = $this->createGroup(['ROLE_SUPERADMIN']);
        $member = $this->createUser([], $group);
        $other = $this->createGroup(['ROLE_SUPERADMIN']);
        $this->createUser(['ROLE_BACKEND_USER'], $other);

        $this->withOnlyActiveUsers([$member], function () use ($group): void {
            $system = Actor::system();
            self::assertFalse($this->manager()->checkSetGroupRoles($system, $group, ['ROLE_BACKEND_USER'])->isValid());
            self::assertTrue($this->manager()->checkSetGroupRoles($system, $group, ['ROLE_SUPERADMIN', 'ROLE_BACKEND_USER'])->isValid());
            self::assertFalse($this->manager()->checkDeleteGroup($system, $group)->isValid());
            try {
                $this->manager()->deleteGroup($system, $group);
                self::fail('The last active superadmin keeps its group.');
            } catch (ValidationFailedException) {
                $this->addToAssertionCount(1);
            }
        });

        // Another active superadmin, directly: the group may go.
        $this->createUser(['ROLE_SUPERADMIN']);
        $group = $this->em()->find(Group::class, $group->getId());
        self::assertInstanceOf(Group::class, $group);
        self::assertTrue($this->manager()->checkDeleteGroup(Actor::system(), $group)->isValid());
    }

    public function testImportAddsVotedRolesOnlyAndNeverTakesAnyAway(): void
    {
        $existing = $this->createGroup(['ROLE_BACKEND_USER', 'ROLE_ACCESS_TAGS']);
        $newName = 'user-group-manager-new-'.uniqid();
        $actor = $this->actor([...self::GROUP_MANAGER_ROLES, 'ROLE_ACCESS_NODES', 'ROLE_ACCESS_TAGS']);
        $json = (string) json_encode([
            ['name' => strtoupper($existing->getName()), 'roles' => ['ROLE_ACCESS_NODES']],
            ['name' => $newName, 'roles' => ['ROLE_BACKEND_USER', 'ROLE_PROJECT_ROLE']],
        ]);

        $check = $this->manager()->checkImport($actor, $json);
        self::assertSame([''], $this->paths($check->violations), 'ROLE_PROJECT_ROLE is not held');
        self::assertStringContainsString('ROLE_PROJECT_ROLE', (string) $check->violations->get(0)->getMessage());
        self::assertSame(['ROLE_BACKEND_USER', 'ROLE_ACCESS_TAGS'], $this->reload($existing)?->getRoles(), 'check has no effect');
        self::assertNull($this->em()->getRepository(Group::class)->findOneByName($newName));

        $json = (string) json_encode([
            ['name' => strtoupper((string) $this->reload($existing)?->getName()), 'roles' => ['ROLE_ACCESS_NODES']],
            ['name' => $newName, 'roles' => ['ROLE_BACKEND_USER']],
        ]);
        $groups = $this->manager()->import($actor, $json);
        $this->created[] = [Group::class, (int) $groups[1]->getId()];
        self::assertSame(['ROLE_BACKEND_USER', 'ROLE_ACCESS_TAGS', 'ROLE_ACCESS_NODES'], $this->reload($existing)?->getRoles());
        self::assertSame(['ROLE_BACKEND_USER'], $this->em()->getRepository(Group::class)->findOneByName($newName)?->getRoles());

        foreach (['not json', '{"name": "x"}', '[{"roles": []}]', (string) json_encode([['name' => 'a-'.$newName], ['name' => 'A-'.$newName]]), (string) json_encode([['name' => 'É-'.$newName], ['name' => 'e-'.$newName.' ']])] as $invalid) {
            self::assertFalse($this->manager()->checkImport($actor, $invalid)->isValid(), $invalid);
        }
    }

    /**
     * Imports run by the system (installation fixtures) are not voted: the members of an existing group do not become
     * superadmins with them.
     */
    public function testSystemImportNeverMakesMembersSuperAdmins(): void
    {
        $withMember = $this->createGroup(['ROLE_BACKEND_USER']);
        $member = $this->createUser(['ROLE_BACKEND_USER'], $withMember);
        $superAdmins = $this->createGroup(['ROLE_BACKEND_USER']);
        $this->createUser(['ROLE_SUPERADMIN'], $superAdmins);
        $empty = $this->createGroup(['ROLE_BACKEND_USER']);
        $newName = 'user-group-manager-new-'.uniqid();
        $json = (string) json_encode(array_map(
            fn (string $name) => ['name' => $name, 'roles' => ['ROLE_SUPERADMIN', 'ROLE_ACCESS_NODES']],
            [$withMember->getName(), $superAdmins->getName(), $empty->getName(), $newName],
        ));

        $check = $this->manager()->checkImport(Actor::system(), $json);
        self::assertTrue($check->isValid());
        self::assertCount(1, $check->warnings);
        self::assertStringContainsString($withMember->getName(), $check->warnings[0]);
        self::assertSame(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES'], $check->changes['groups/'.$withMember->getId().'/roles']['to']);

        $groups = $this->manager()->import(Actor::system(), $json);
        $this->created[] = [Group::class, (int) $groups[3]->getId()];
        self::assertSame(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES'], $this->reload($withMember)?->getRoles());
        self::assertFalse($this->em()->find(User::class, $member->getId())?->isSuperAdmin());
        foreach ([$superAdmins, $empty, $groups[3]] as $group) {
            self::assertContains('ROLE_SUPERADMIN', $this->reload($group)?->getRoles() ?? []);
        }

        // A superadmin importing the same file decides for itself.
        $check = $this->manager()->checkImport($this->actor(['ROLE_SUPERADMIN']), $json);
        self::assertSame([], $check->warnings);
        self::assertContains('ROLE_SUPERADMIN', $check->changes['groups/'.$withMember->getId().'/roles']['to']);
    }

    /**
     * The roles of a loaded user follow the changes of its groups in the same request (batch).
     */
    public function testUserRolesFollowTheirGroups(): void
    {
        $group = $this->createGroup(['ROLE_BACKEND_USER']);
        $member = $this->createUser([], $group);
        self::assertFalse($member->isSuperAdmin());

        $this->withOnlyActiveUsers([$member], function () use ($group, $member): void {
            $this->manager()->setGroupRoles(Actor::system(), $group, ['ROLE_BACKEND_USER', 'ROLE_SUPERADMIN']);
            self::assertTrue($member->isSuperAdmin());

            $input = UserSecurityInput::fromUser($member);
            $input->enabled = false;
            $check = static::getContainer()->get(UserManager::class)->checkUpdateSecurity(Actor::system(), $member, $input);
            self::assertFalse($check->isValid(), 'the last active superadmin stays enabled');
        });
    }

    public function testExportIsReadByImport(): void
    {
        $group = $this->createGroup(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES']);
        $actor = $this->actor(self::GROUP_MANAGER_ROLES);

        $json = $this->manager()->export($actor, $group);
        self::assertSame([['name' => $group->getName(), 'roles' => ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES']]], json_decode($json, true));
        $check = $this->manager()->checkImport(Actor::system(), $json);
        self::assertTrue($check->isValid());
        self::assertSame([], $check->changes, 'importing an export changes nothing');
    }

    public function testRozierRolePagesGoThroughTheService(): void
    {
        $group = $this->createGroup(['ROLE_BACKEND_USER']);
        $this->client->loginUser($this->createUser([...self::GROUP_MANAGER_ROLES, 'ROLE_ACCESS_NODES']), 'main');

        $crawler = $this->client->request('GET', '/rz-admin/groups/edit/'.$group->getId().'/roles');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="form"]')->form();
        $form['form[role]'] = 'ROLE_ACCESS_NODES';
        $this->client->submit($form);
        self::assertResponseRedirects('/rz-admin/groups/edit/'.$group->getId().'/roles');
        self::assertSame(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES'], $this->reload($group)?->getRoles());

        $crawler = $this->client->request('GET', '/rz-admin/groups/edit/'.$group->getId().'/roles/ROLE_ACCESS_NODES/remove');
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form[name="form"]')->form());
        self::assertResponseRedirects('/rz-admin/groups/edit/'.$group->getId().'/roles');
        self::assertSame(['ROLE_BACKEND_USER'], $this->reload($group)?->getRoles());
    }

    public function testRozierRefusesToDeleteTheLastSuperAdminGroup(): void
    {
        $group = $this->createGroup(['ROLE_SUPERADMIN']);
        $member = $this->createUser([], $group);
        $this->client->loginUser($member, 'main');

        $this->withOnlyActiveUsers([$member], function () use ($group): void {
            $crawler = $this->client->request('GET', '/rz-admin/groups/delete/'.$group->getId());
            self::assertResponseIsSuccessful();
            $this->client->submit($crawler->filter('form[name="form"]')->form());
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('.uk-alert-danger');
            self::assertNotNull($this->em()->find(Group::class, $group->getId()));
        });
    }

    /**
     * Runs $test with every other user locked, then rolls back.
     *
     * @param list<User> $users
     */
    private function withOnlyActiveUsers(array $users, \Closure $test): void
    {
        $ids = array_map(fn (User $user) => (int) $user->getId(), $users);
        try {
            static::getContainer()->get(TransactionRunner::class)->run(function () use ($ids, $test): void {
                $this->em()->getConnection()->executeStatement(
                    sprintf('UPDATE users SET locked = 1 WHERE id NOT IN (%s)', implode(',', $ids)),
                );
                $test();
                throw new \RuntimeException('rolled back');
            });
        } catch (\RuntimeException $exception) {
            if ('rolled back' !== $exception->getMessage()) {
                throw $exception;
            }
        }
        static::getContainer()->get('doctrine')->resetManager();
    }

    /**
     * @return list<string>
     */
    private function paths(ConstraintViolationListInterface $violations): array
    {
        $paths = [];
        foreach ($violations as $violation) {
            $paths[] = $violation->getPropertyPath();
        }

        return array_values(array_unique($paths));
    }

    /**
     * @param list<string> $roles
     */
    private function createGroup(array $roles): Group
    {
        $group = new Group();
        $group->setName('user-group-manager-'.uniqid());
        $group->setRoles($roles);
        $this->em()->persist($group);
        $this->em()->flush();
        $this->created[] = [Group::class, (int) $group->getId()];

        return $group;
    }

    /**
     * @param list<string> $roles
     */
    private function createUser(array $roles, ?Group $group = null): User
    {
        $user = new User();
        $user->setUsername('user-group-manager-'.bin2hex(random_bytes(5)));
        $user->setEmail($user->getUsername().'@example.test');
        $user->setPassword('not-used');
        $user->setUserRoles($roles);
        $user->setEnabled(true);
        if (null !== $group) {
            $user->addGroup($group);
        }
        $this->em()->persist($user);
        $this->em()->flush();
        // Removed before the groups.
        $this->created[] = [User::class, (int) $user->getId()];

        return $user;
    }

    private function reload(Group $group): ?Group
    {
        $this->em()->clear();

        return $this->em()->find(Group::class, $group->getId());
    }

    /**
     * @param list<string> $roles
     */
    private function actor(array $roles, bool $readOnly = false): Actor
    {
        $user = new User();
        $user->setUsername('user-group-manager-actor-'.uniqid());
        $user->setUserRoles($roles);
        $token = new UsernamePasswordToken($user, 'main', $user->getRoles());
        if ($readOnly) {
            $token->setAttribute(Actor::READ_ONLY_ATTRIBUTE, true);
        }

        return Actor::fromToken($token);
    }

    private function manager(): UserGroupManager
    {
        return static::getContainer()->get(UserGroupManager::class);
    }
}
