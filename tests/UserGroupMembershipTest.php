<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Helper\EffectsCollectorTrait;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Event\User\UserJoinedGroupEvent;
use RZ\Roadiz\CoreBundle\Event\User\UserLeavedGroupEvent;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\User\UserGroupManager;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\ConstraintViolationListInterface;

/**
 * UserGroupManager changes the specific roles and the groups of users, and the members of groups: only what the actor
 * holds is given or taken away, every membership change dispatches its event, and the last active superadmin keeps
 * its role and its groups.
 */
final class UserGroupMembershipTest extends WebTestCase
{
    use EffectsCollectorTrait;

    private const array USER_MANAGER_ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_USERS'];
    private const array GROUP_MANAGER_ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_USERS', 'ROLE_ACCESS_GROUPS'];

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

    public function testOnlyHeldRolesAreGivenToOrTakenFromAUser(): void
    {
        $target = $this->createUser(['ROLE_BACKEND_USER']);
        $actor = $this->actor([...self::USER_MANAGER_ROLES, 'ROLE_ACCESS_NODES']);

        try {
            $this->manager()->checkSetUserRoles($actor, $target, ['ROLE_BACKEND_USER', 'ROLE_ACCESS_SETTINGS']);
            self::fail('A role the actor lacks is not given.');
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
        }

        $check = $this->manager()->checkSetUserRoles($actor, $target, ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES']);
        self::assertSame(['from' => ['ROLE_BACKEND_USER'], 'to' => ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES']], $check->changes['users/'.$target->getId().'/roles']);
        self::assertSame(['ROLE_BACKEND_USER'], $this->reload($target)?->getUserRoles(), 'check has no effect');

        $target = $this->reload($target);
        self::assertInstanceOf(User::class, $target);
        $this->manager()->setUserRoles($actor, $target, ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES']);
        self::assertSame(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES'], $this->reload($target)?->getUserRoles());

        // Unknown roles: refused unless kept or given by the system.
        $superAdmin = $this->actor(['ROLE_SUPERADMIN']);
        $target = $this->reload($target);
        self::assertInstanceOf(User::class, $target);
        self::assertSame(['roles'], $this->paths($this->manager()->checkSetUserRoles($superAdmin, $target, ['ROLE_TYPO'])->violations));
        self::assertTrue($this->manager()->checkSetUserRoles(Actor::system(), $target, ['ROLE_PROJECT_ROLE'])->isValid());
    }

    public function testGroupsOfAUserAreAssignedOnlyWithinReachAndDispatchEvents(): void
    {
        $kept = $this->createGroup(['ROLE_BACKEND_USER']);
        $added = $this->createGroup(['ROLE_ACCESS_NODES']);
        $elevated = $this->createGroup(['ROLE_ACCESS_SETTINGS']);
        $target = $this->createUser(['ROLE_BACKEND_USER'], [$kept, $elevated]);
        $target = $this->reload($target);
        self::assertInstanceOf(User::class, $target);
        $actor = $this->actor([...self::USER_MANAGER_ROLES, 'ROLE_ACCESS_NODES']);

        try {
            $this->manager()->checkSetUserGroups($actor, $target, [$kept, $elevated, $added]);
            self::fail('The actor cannot change the groups of a user holding a role it lacks.');
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
        }

        $kept = $this->em()->find(Group::class, $kept->getId());
        self::assertNotNull($kept);
        $target = $this->reload($this->createUser(['ROLE_BACKEND_USER'], [$kept]));
        self::assertInstanceOf(User::class, $target);
        $kept = $this->em()->find(Group::class, $kept->getId());
        $added = $this->em()->find(Group::class, $added->getId());
        $elevated = $this->em()->find(Group::class, $elevated->getId());
        self::assertNotNull($kept);
        self::assertNotNull($added);
        self::assertNotNull($elevated);
        try {
            $this->manager()->checkSetUserGroups($actor, $target, [$kept, $elevated]);
            self::fail('A group holding a role the actor lacks is not assigned.');
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
        }

        $joined = self::collectEvents(UserJoinedGroupEvent::class);
        $left = self::collectEvents(UserLeavedGroupEvent::class);
        $check = $this->manager()->checkSetUserGroups($actor, $target, [$added]);
        self::assertSame(['from' => [$kept->getId()], 'to' => [$added->getId()]], $check->changes['users/'.$target->getId().'/groups']);
        self::assertCount(0, $joined, 'check has no effect');

        $this->manager()->setUserGroups($actor, $target, [$added]);
        self::assertCount(1, $joined);
        self::assertSame($added, $joined[0]->getGroup());
        self::assertCount(1, $left);
        self::assertSame($kept, $left[0]->getGroup());
        self::assertSame([$added->getId()], array_map(fn (Group $group) => $group->getId(), $this->reload($target)?->getGroups()->toArray() ?? []));
    }

    public function testMembersAreAddedAndRemovedWithinReachAndDispatchEvents(): void
    {
        $group = $this->createGroup(['ROLE_BACKEND_USER']);
        $member = $this->createUser(['ROLE_BACKEND_USER']);
        $outOfReach = $this->createUser(['ROLE_BACKEND_USER', 'ROLE_ACCESS_SETTINGS']);
        $actor = $this->actor(self::GROUP_MANAGER_ROLES);

        try {
            $this->manager()->checkAddMember($actor, $group, $outOfReach);
            self::fail('A user holding a role the actor lacks is not added.');
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
        }
        try {
            $this->manager()->checkAddMember($this->actor(self::USER_MANAGER_ROLES), $group, $member);
            self::fail('Adding members requires GROUP_EDIT_USERS.');
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
        }

        $joined = self::collectEvents(UserJoinedGroupEvent::class);
        $left = self::collectEvents(UserLeavedGroupEvent::class);
        $this->manager()->addMember($actor, $group, $member);
        $this->manager()->addMember($actor, $group, $member);
        self::assertCount(1, $joined, 'adding a member twice changes nothing');
        $this->manager()->removeMember($actor, $group, $member);
        self::assertCount(1, $left);
        self::assertSame([], $this->reload($member)?->getGroups()->toArray());
    }

    public function testLastActiveSuperAdminKeepsItsRoleAndGroups(): void
    {
        $group = $this->createGroup(['ROLE_SUPERADMIN']);
        $direct = $this->createUser(['ROLE_SUPERADMIN']);
        $member = $this->createUser([], [$group]);
        $system = Actor::system();

        $this->withOnlyActiveUsers([$direct], function () use ($direct): void {
            $direct = $this->em()->find(User::class, $direct->getId());
            self::assertInstanceOf(User::class, $direct);
            self::assertFalse($this->manager()->checkSetUserRoles(Actor::system(), $direct, ['ROLE_BACKEND_USER'])->isValid());
        });
        $this->withOnlyActiveUsers([$member], function () use ($member, $group, $system): void {
            $member = $this->em()->find(User::class, $member->getId());
            $group = $this->em()->find(Group::class, $group->getId());
            self::assertInstanceOf(User::class, $member);
            self::assertInstanceOf(Group::class, $group);
            self::assertFalse($this->manager()->checkSetUserGroups($system, $member, [])->isValid());
            self::assertFalse($this->manager()->checkRemoveMember($system, $group, $member)->isValid());
            // Still a superadmin by its own roles: the group may go.
            $member->setUserRoles(['ROLE_SUPERADMIN']);
            self::assertTrue($this->manager()->checkRemoveMember($system, $group, $member)->isValid());
        });
    }

    public function testConsoleRolesCommandGoesThroughTheService(): void
    {
        $user = $this->createUser(['ROLE_BACKEND_USER']);
        $tester = new CommandTester((new Application(self::$kernel ?? self::bootKernel()))->find('users:roles'));
        $tester->setInputs(['ROLE_ACCESS_NODES', '']);
        self::assertSame(0, $tester->execute(['username' => $user->getUsername(), '--add' => true]));
        self::assertSame(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES'], $this->reload($user)?->getUserRoles());

        $this->withOnlyActiveUsers([$user], function () use ($user): void {
            $user = $this->em()->find(User::class, $user->getId());
            self::assertInstanceOf(User::class, $user);
            $user->setUserRoles(['ROLE_SUPERADMIN']);
            $this->em()->flush();
            $tester = new CommandTester((new Application(self::$kernel ?? self::bootKernel()))->find('users:roles'));
            $tester->setInputs(['ROLE_SUPERADMIN', '']);
            self::assertSame(1, $tester->execute(['username' => $user->getUsername(), '--remove' => true]));
            $this->em()->refresh($user);
            self::assertSame(['ROLE_SUPERADMIN'], $user->getUserRoles());
        });
    }

    public function testRozierPagesGoThroughTheServiceAndDispatchEvents(): void
    {
        $group = $this->createGroup(['ROLE_BACKEND_USER']);
        $target = $this->createUser(['ROLE_BACKEND_USER']);
        $this->client->loginUser($this->createUser([...self::GROUP_MANAGER_ROLES, 'ROLE_ACCESS_NODES']), 'main');
        $joined = self::collectEvents(UserJoinedGroupEvent::class);
        $left = self::collectEvents(UserLeavedGroupEvent::class);

        // Group page: add then remove a member.
        $crawler = $this->client->request('GET', '/rz-admin/groups/edit/'.$group->getId().'/users');
        self::assertResponseIsSuccessful();
        $token = $crawler->filter('input[name="form[_token]"]')->attr('value');
        $this->client->request('POST', '/rz-admin/groups/edit/'.$group->getId().'/users', ['form' => ['userId' => $target->getId(), '_token' => $token]]);
        self::assertResponseRedirects('/rz-admin/groups/edit/'.$group->getId().'/users');
        self::assertCount(1, $joined);

        $crawler = $this->client->request('GET', '/rz-admin/groups/edit/'.$group->getId().'/users/'.$target->getId().'/remove');
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form[name="form"]')->form());
        self::assertResponseRedirects('/rz-admin/groups/edit/'.$group->getId().'/users');
        self::assertCount(1, $left);

        // User page: add a role.
        $crawler = $this->client->request('GET', '/rz-admin/users/edit/'.$target->getId().'/roles');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="form"]')->form();
        $form['form[role]'] = 'ROLE_ACCESS_NODES';
        $this->client->submit($form);
        self::assertResponseRedirects('/rz-admin/users/edit/'.$target->getId().'/roles');
        self::assertSame(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES'], $this->reload($target)?->getUserRoles());

        $crawler = $this->client->request('GET', '/rz-admin/users/edit/'.$target->getId().'/roles/ROLE_ACCESS_NODES/remove');
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('article.content-delete form')->form());
        self::assertResponseRedirects('/rz-admin/users/edit/'.$target->getId().'/roles');
        self::assertSame(['ROLE_BACKEND_USER'], $this->reload($target)?->getUserRoles());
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
        $group->setName('user-group-membership-'.uniqid());
        $group->setRoles($roles);
        $this->em()->persist($group);
        $this->em()->flush();
        $this->created[] = [Group::class, (int) $group->getId()];

        return $group;
    }

    /**
     * @param list<string> $roles
     * @param list<Group>  $groups
     */
    private function createUser(array $roles, array $groups = []): User
    {
        $user = new User();
        $user->setUsername('user-group-membership-'.bin2hex(random_bytes(5)));
        $user->setEmail($user->getUsername().'@example.test');
        $user->setPassword('not-used');
        $user->setUserRoles($roles);
        $user->setEnabled(true);
        foreach ($groups as $group) {
            $user->addGroup($group);
        }
        $this->em()->persist($user);
        $this->em()->flush();
        // Removed before the groups.
        $this->created[] = [User::class, (int) $user->getId()];

        return $user;
    }

    private function reload(User $user): ?User
    {
        $this->em()->clear();

        return $this->em()->find(User::class, $user->getId());
    }

    /**
     * @param list<string> $roles
     */
    private function actor(array $roles): Actor
    {
        $user = new User();
        $user->setUsername('user-group-membership-actor-'.uniqid());
        $user->setUserRoles($roles);

        return Actor::fromToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }

    private function manager(): UserGroupManager
    {
        return static::getContainer()->get(UserGroupManager::class);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
