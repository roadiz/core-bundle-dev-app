<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Security\Authorization\Voter;

use PHPUnit\Framework\TestCase;
use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\GroupVoter;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManager;
use Symfony\Component\Security\Core\Authorization\Voter\RoleHierarchyVoter;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Component\Yaml\Yaml;

/**
 * Roles are resolved through the real Core role hierarchy, as in the application.
 * Members are checked with the real UserVoter (see UserVoterTest for the nodes used as chroots).
 */
final class GroupVoterTest extends TestCase
{
    private const array ALL = [GroupVoter::EDIT, GroupVoter::EDIT_ROLES, GroupVoter::EDIT_USERS, GroupVoter::DELETE, GroupVoter::ASSIGN];

    private function createVoter(): GroupVoter
    {
        $roleHierarchy = new RoleHierarchy(Yaml::parseFile(__DIR__.'/../../../../config/packages/role_hierarchy.yaml')['security']['role_hierarchy']);

        return new GroupVoter(
            $roleHierarchy,
            accessDecisionManager: new AccessDecisionManager([new RoleHierarchyVoter($roleHierarchy), UserVoterTest::createVoter()]),
        );
    }

    public function testWithoutAccessDecisionManagerMembersCannotBeCheckedSoRolesChangeAndDeletionAreDenied(): void
    {
        $roleHierarchy = new RoleHierarchy(Yaml::parseFile(__DIR__.'/../../../../config/packages/role_hierarchy.yaml')['security']['role_hierarchy']);
        $voter = new GroupVoter($roleHierarchy);
        $actor = UserVoterTest::user('me', ['ROLE_ACCESS_GROUPS', 'ROLE_ACCESS_NODES']);
        $token = new UsernamePasswordToken($actor, 'main', $actor->getRoles());
        $group = $this->group(['ROLE_ACCESS_NODES']);

        $votes = [];
        foreach (self::ALL as $attribute) {
            $votes[$attribute] = VoterInterface::ACCESS_GRANTED === $voter->vote($token, $group, [$attribute]);
        }

        self::assertSame(self::expected([GroupVoter::EDIT, GroupVoter::EDIT_USERS, GroupVoter::ASSIGN]), $votes);
    }

    /**
     * @param list<string> $roles
     */
    private function group(array $roles, User ...$members): Group
    {
        $group = new Group();
        $group->setName('editors');
        $group->setRoles($roles);
        foreach ($members as $member) {
            // Group users is the inverse side: fill both sides as Doctrine would load them.
            $member->addGroup($group);
            $group->getUsers()->add($member);
        }

        return $group;
    }

    /**
     * @param list<string>|null $tokenRoles defaults to the actor roles
     *
     * @return array<string, bool> attribute => granted
     */
    private function votes(User $actor, Group $group, ?array $tokenRoles = null): array
    {
        $voter = $this->createVoter();
        $token = new UsernamePasswordToken($actor, 'main', $tokenRoles ?? $actor->getRoles());
        $votes = [];
        foreach (self::ALL as $attribute) {
            $votes[$attribute] = VoterInterface::ACCESS_GRANTED === $voter->vote($token, $group, [$attribute]);
        }

        return $votes;
    }

    /**
     * @param list<string> $granted
     *
     * @return array<string, bool>
     */
    private static function expected(array $granted): array
    {
        return array_combine(self::ALL, array_map(static fn (string $attribute): bool => \in_array($attribute, $granted, true), self::ALL));
    }

    /**
     * @return iterable<string, array{list<string>, list<string>}>
     */
    public static function roleMatrixProvider(): iterable
    {
        yield 'backend user' => [[], []];
        yield 'group roles only' => [['ROLE_ACCESS_NODES'], [GroupVoter::ASSIGN]];
        yield 'groups without group roles' => [['ROLE_ACCESS_GROUPS'], []];
        yield 'groups and group roles' => [['ROLE_ACCESS_GROUPS', 'ROLE_ACCESS_NODES'], self::ALL];
        yield 'superadmin' => [['ROLE_SUPERADMIN'], self::ALL];
    }

    /**
     * @param list<string> $roles
     * @param list<string> $granted
     *
     * @dataProvider roleMatrixProvider
     */
    public function testRoleMatrix(array $roles, array $granted): void
    {
        $group = $this->group(['ROLE_ACCESS_NODES'], UserVoterTest::user('member'));

        self::assertSame(self::expected($granted), $this->votes(UserVoterTest::user('me', $roles), $group));
    }

    /**
     * @return iterable<string, array{list<string>, bool}>
     */
    public static function readAndCreateProvider(): iterable
    {
        yield 'backend user' => [[], false];
        yield 'group roles only' => [['ROLE_ACCESS_NODES'], false];
        yield 'groups role' => [['ROLE_ACCESS_GROUPS'], true];
        yield 'superadmin' => [['ROLE_SUPERADMIN'], true];
    }

    /**
     * Reading and creating a group only need ROLE_ACCESS_GROUPS, whatever roles the group reaches.
     *
     * @param list<string> $roles
     *
     * @dataProvider readAndCreateProvider
     */
    public function testReadAndCreate(array $roles, bool $granted): void
    {
        $actor = UserVoterTest::user('me', $roles);
        $token = new UsernamePasswordToken($actor, 'main', $actor->getRoles());
        $voter = $this->createVoter();
        $expected = $granted ? VoterInterface::ACCESS_GRANTED : VoterInterface::ACCESS_DENIED;

        self::assertSame($expected, $voter->vote($token, $this->group(['ROLE_SUPERADMIN']), [GroupVoter::READ]));
        self::assertSame($expected, $voter->vote($token, new Group(), [GroupVoter::CREATE]));
    }

    public function testGroupRolesAreComparedThroughHierarchy(): void
    {
        // ROLE_BACKEND_USER reaches ROLE_ACCESS_USERS_DETAIL and ROLE_ACCESS_PREVIEW, held by any back-office user.
        $actor = UserVoterTest::user('me', ['ROLE_ACCESS_GROUPS']);

        self::assertSame(self::expected(self::ALL), $this->votes($actor, $this->group(['ROLE_BACKEND_USER'])));
        // ROLE_SUPERADMIN reaches roles the actor lacks.
        self::assertSame(self::expected([]), $this->votes($actor, $this->group(['ROLE_SUPERADMIN'])));
    }

    public function testMembershipIsNotEnough(): void
    {
        // A member whose token no longer holds the group roles.
        $actor = UserVoterTest::user('me', ['ROLE_ACCESS_GROUPS']);
        $group = $this->group(['ROLE_ACCESS_NODES'], $actor);

        self::assertSame(
            self::expected([GroupVoter::EDIT]),
            $this->votes($actor, $group, ['ROLE_BACKEND_USER', 'ROLE_ACCESS_GROUPS']),
        );
    }

    public function testActorMemberOfTheGroupIsNotCheckedAsMember(): void
    {
        $actor = UserVoterTest::user('me', ['ROLE_ACCESS_GROUPS', 'ROLE_ACCESS_NODES']);

        self::assertSame(self::expected(self::ALL), $this->votes($actor, $this->group(['ROLE_ACCESS_NODES'], $actor)));
    }

    /**
     * @return iterable<string, array{User}>
     */
    public static function memberOutOfReachProvider(): iterable
    {
        yield 'member holding a role the actor lacks' => [UserVoterTest::user('member', ['ROLE_ACCESS_DOCUMENTS'], UserVoterTest::node(2))];
        yield 'superadmin member' => [UserVoterTest::user('member', ['ROLE_SUPERADMIN'], UserVoterTest::node(2))];
        yield 'member outside the actor chroot' => [UserVoterTest::user('member', [], UserVoterTest::node(3))];
        yield 'unchrooted member' => [UserVoterTest::user('member')];
    }

    /**
     * @dataProvider memberOutOfReachProvider
     */
    public function testNoRolesChangeNorDeletionWithMemberOutOfReach(User $member): void
    {
        $actor = UserVoterTest::user('me', ['ROLE_ACCESS_GROUPS', 'ROLE_ACCESS_NODES'], UserVoterTest::node(1));
        $group = $this->group(['ROLE_ACCESS_NODES'], UserVoterTest::user('inner', [], UserVoterTest::node(2)), $member);

        self::assertSame(
            self::expected([GroupVoter::EDIT, GroupVoter::EDIT_USERS, GroupVoter::ASSIGN]),
            $this->votes($actor, $group),
        );
    }

    public function testChrootedActorChangesRolesOfGroupWithMembersInsideItsChroot(): void
    {
        $actor = UserVoterTest::user('me', ['ROLE_ACCESS_GROUPS', 'ROLE_ACCESS_NODES'], UserVoterTest::node(1));
        $group = $this->group(['ROLE_ACCESS_NODES'], UserVoterTest::user('inner', [], UserVoterTest::node(2)));

        self::assertSame(self::expected(self::ALL), $this->votes($actor, $group));
    }

    /**
     * @return iterable<string, array{list<string>, bool, bool}>
     */
    public static function legacyProvider(): iterable
    {
        yield 'backend user' => [[], false, false];
        yield 'holding group roles' => [['ROLE_ACCESS_NODES'], false, true];
        yield 'member' => [[], true, true];
        yield 'superadmin' => [['ROLE_SUPERADMIN'], false, true];
    }

    /**
     * Voting with the group as attribute keeps its previous behaviour: no group management role required.
     *
     * @param list<string> $roles
     *
     * @dataProvider legacyProvider
     *
     * @group legacy
     */
    public function testGroupAsAttribute(array $roles, bool $member, bool $granted): void
    {
        $actor = UserVoterTest::user('me', $roles);
        $group = $this->group(['ROLE_ACCESS_NODES'], ...($member ? [$actor] : []));
        $token = new UsernamePasswordToken($actor, 'main', ['ROLE_BACKEND_USER', ...$roles]);

        self::assertSame(
            $granted ? VoterInterface::ACCESS_GRANTED : VoterInterface::ACCESS_DENIED,
            $this->createVoter()->vote($token, null, [$group]),
        );
    }

    public function testUnsupportedAttributeOrSubjectAbstains(): void
    {
        $voter = $this->createVoter();
        $actor = UserVoterTest::user('me', ['ROLE_SUPERADMIN']);
        $token = new UsernamePasswordToken($actor, 'main', $actor->getRoles());

        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, $this->group([]), ['GROUP_UNKNOWN']));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, $this->group([]), ['ROLE_ACCESS_GROUPS']));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, null, ['ROLE_ACCESS_GROUPS']));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, UserVoterTest::user('other'), [GroupVoter::EDIT]));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, null, [GroupVoter::EDIT]));
        self::assertFalse($voter->supportsAttribute('ROLE_ACCESS_GROUPS'));
    }
}
