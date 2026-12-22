<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Security\Authorization\Voter;

use PHPUnit\Framework\TestCase;
use RZ\Roadiz\Core\AbstractEntities\NodeInterface;
use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Node\NodeOffspringResolverInterface;
use RZ\Roadiz\CoreBundle\Security\Authorization\Chroot\NodeChrootResolver;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\UserVoter;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManager;
use Symfony\Component\Security\Core\Authorization\Strategy\AccessDecisionStrategyInterface;
use Symfony\Component\Security\Core\Authorization\Strategy\AffirmativeStrategy;
use Symfony\Component\Security\Core\Authorization\Strategy\UnanimousStrategy;
use Symfony\Component\Security\Core\Authorization\Voter\RoleHierarchyVoter;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Yaml\Yaml;

/**
 * Roles are resolved through the real Core role hierarchy, as in the application.
 * Node 1 is the parent of node 2; node 3 is outside both.
 */
final class UserVoterTest extends TestCase
{
    private const array ALL = [
        UserVoter::VIEW,
        UserVoter::EDIT,
        UserVoter::EDIT_DETAIL,
        UserVoter::EDIT_ROLES,
        UserVoter::EDIT_GROUPS,
        UserVoter::EDIT_CHROOT,
        UserVoter::EDIT_SECURITY,
        UserVoter::DELETE,
        UserVoter::VIEW_HISTORY,
    ];

    /**
     * The access decision manager also votes with the created voter, then with the project voters, as in the application.
     */
    public static function createVoter(?AccessDecisionStrategyInterface $strategy = null, VoterInterface ...$projectVoters): UserVoter
    {
        $hierarchy = Yaml::parseFile(__DIR__.'/../../../../config/packages/role_hierarchy.yaml')['security']['role_hierarchy'];
        $chrootResolver = new class implements NodeChrootResolver {
            public function supports(mixed $user): bool
            {
                return $user instanceof User;
            }

            public function getChroot(mixed $user): ?Node
            {
                return $user instanceof User ? $user->getChroot() : null;
            }
        };
        $offspringResolver = new class implements NodeOffspringResolverInterface {
            public function getAllOffspringIds(NodeInterface $ancestor): array
            {
                return 1 === $ancestor->getId() ? [2] : [];
            }
        };

        $voters = new \ArrayObject([new RoleHierarchyVoter(new RoleHierarchy($hierarchy)), ...$projectVoters]);
        $voter = new UserVoter(new AccessDecisionManager($voters, $strategy), $chrootResolver, $offspringResolver);
        $voters->append($voter);

        return $voter;
    }

    public static function node(int $id): Node
    {
        $node = new Node();
        $node->setId($id);

        return $node;
    }

    /**
     * @param list<string> $roles
     */
    public static function user(string $username, array $roles = [], ?Node $chroot = null): User
    {
        $user = new User();
        $user->setUsername($username);
        $user->setUserRoles(['ROLE_BACKEND_USER', ...$roles]);
        $user->setChroot($chroot);

        return $user;
    }

    /**
     * @return array<string, bool> attribute => granted
     */
    private function votes(UserInterface $actor, mixed $subject): array
    {
        $voter = self::createVoter();
        $token = new UsernamePasswordToken($actor, 'main', $actor->getRoles());
        $votes = [];
        foreach (self::ALL as $attribute) {
            $votes[$attribute] = VoterInterface::ACCESS_GRANTED === $voter->vote($token, $subject, [$attribute]);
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
    public static function otherUserMatrixProvider(): iterable
    {
        $manage = [UserVoter::VIEW, UserVoter::EDIT, UserVoter::EDIT_DETAIL, UserVoter::EDIT_ROLES, UserVoter::EDIT_GROUPS, UserVoter::EDIT_SECURITY];

        yield 'backend user' => [[], []];
        yield 'users' => [['ROLE_ACCESS_USERS'], $manage];
        yield 'users and delete' => [['ROLE_ACCESS_USERS', 'ROLE_ACCESS_USERS_DELETE'], [...$manage, UserVoter::DELETE]];
        yield 'users and logs' => [['ROLE_ACCESS_USERS', 'ROLE_ACCESS_LOGS'], [...$manage, UserVoter::VIEW_HISTORY]];
        yield 'delete without users' => [['ROLE_ACCESS_USERS_DELETE'], []];
        yield 'groups' => [['ROLE_ACCESS_GROUPS'], [UserVoter::EDIT_GROUPS]];
        yield 'logs' => [['ROLE_ACCESS_LOGS'], []];
        yield 'superadmin' => [['ROLE_SUPERADMIN'], self::ALL];
    }

    /**
     * @param list<string> $roles
     * @param list<string> $granted
     *
     * @dataProvider otherUserMatrixProvider
     */
    public function testOtherUserMatrix(array $roles, array $granted): void
    {
        self::assertSame(self::expected($granted), $this->votes(self::user('me', $roles), self::user('other')));
    }

    /**
     * @return iterable<string, array{list<string>, list<string>}>
     */
    public static function ownAccountMatrixProvider(): iterable
    {
        $own = [UserVoter::VIEW, UserVoter::EDIT, UserVoter::EDIT_DETAIL, UserVoter::VIEW_HISTORY];

        yield 'backend user' => [[], $own];
        yield 'users managers' => [['ROLE_ACCESS_USERS', 'ROLE_ACCESS_USERS_DELETE', 'ROLE_ACCESS_GROUPS'], [...$own, UserVoter::DELETE]];
        yield 'superadmin' => [['ROLE_SUPERADMIN'], self::ALL];
    }

    /**
     * @param list<string> $roles
     * @param list<string> $granted
     *
     * @dataProvider ownAccountMatrixProvider
     */
    public function testOwnAccountMatrix(array $roles, array $granted): void
    {
        $me = self::user('me', $roles);

        self::assertSame(self::expected($granted), $this->votes($me, $me));
    }

    public function testCreateOnlyNeedsTheUsersRole(): void
    {
        $voter = self::createVoter();
        // A user to create may have no username yet.
        $new = new User();
        foreach ([[[], false], [['ROLE_ACCESS_GROUPS', 'ROLE_ACCESS_LOGS'], false], [['ROLE_ACCESS_USERS'], true], [['ROLE_SUPERADMIN'], true]] as [$roles, $granted]) {
            $actor = self::user('me', $roles, self::node(1));
            $token = new UsernamePasswordToken($actor, 'main', $actor->getRoles());
            self::assertSame($granted ? VoterInterface::ACCESS_GRANTED : VoterInterface::ACCESS_DENIED, $voter->vote($token, $new, [UserVoter::CREATE]), implode(',', $roles));
        }
    }

    public function testOwnAccountIsRecognizedByIdentifierForNonEntityUser(): void
    {
        $actor = new InMemoryUser('me', null, ['ROLE_BACKEND_USER', 'ROLE_ACCESS_USERS']);

        self::assertSame(
            self::expected([UserVoter::VIEW, UserVoter::EDIT, UserVoter::EDIT_DETAIL, UserVoter::VIEW_HISTORY]),
            $this->votes($actor, self::user('me')),
        );
    }

    public function testNoActionOnUserHoldingRoleTheActorLacks(): void
    {
        $actor = self::user('me', ['ROLE_ACCESS_USERS', 'ROLE_ACCESS_USERS_DELETE', 'ROLE_ACCESS_GROUPS', 'ROLE_ACCESS_LOGS']);

        // Viewing and history do not compare roles.
        self::assertSame(
            self::expected([UserVoter::VIEW, UserVoter::VIEW_HISTORY]),
            $this->votes($actor, self::user('other', ['ROLE_ACCESS_NODES'])),
        );
    }

    public function testRolesGivenByGroupsCountAsTargetRoles(): void
    {
        $actor = self::user('me', ['ROLE_ACCESS_USERS', 'ROLE_ACCESS_GROUPS']);
        $group = new Group();
        $group->setRoles(['ROLE_ACCESS_NODES']);
        $target = self::user('other')->addGroup($group);

        self::assertSame(self::expected([UserVoter::VIEW]), $this->votes($actor, $target));
    }

    public function testTargetRolesReachedThroughHierarchyAreHeld(): void
    {
        // ROLE_BACKEND_USER reaches ROLE_ACCESS_USERS_DETAIL and ROLE_ACCESS_PREVIEW.
        $actor = self::user('me', ['ROLE_ACCESS_USERS']);
        $target = self::user('other', ['ROLE_ACCESS_USERS_DETAIL', 'ROLE_ACCESS_PREVIEW']);

        self::assertTrue($this->votes($actor, $target)[UserVoter::EDIT_ROLES]);
    }

    public function testOnlySuperadminActsOnSuperadmin(): void
    {
        $target = self::user('other', ['ROLE_SUPERADMIN']);

        self::assertSame(self::expected([]), $this->votes(self::user('me', ['ROLE_ACCESS_USERS', 'ROLE_ACCESS_USERS_DELETE', 'ROLE_ACCESS_LOGS']), $target));
        self::assertSame(self::expected(self::ALL), $this->votes(self::user('me', ['ROLE_SUPERADMIN']), $target));
    }

    /**
     * @return iterable<string, array{?int, bool}>
     */
    public static function scopeProvider(): iterable
    {
        yield 'unchrooted target' => [null, false];
        yield 'same chroot' => [1, true];
        yield 'chroot inside' => [2, true];
        yield 'chroot outside' => [3, false];
    }

    /**
     * @dataProvider scopeProvider
     */
    public function testChrootedActorOnlyActsInsideItsChroot(?int $targetChroot, bool $inside): void
    {
        $actor = self::user('me', ['ROLE_ACCESS_USERS', 'ROLE_ACCESS_USERS_DELETE', 'ROLE_ACCESS_GROUPS', 'ROLE_ACCESS_LOGS'], self::node(1));
        $target = self::user('other', [], null === $targetChroot ? null : self::node($targetChroot));

        $granted = $inside
            ? [UserVoter::VIEW, UserVoter::EDIT, UserVoter::EDIT_DETAIL, UserVoter::EDIT_ROLES, UserVoter::EDIT_GROUPS, UserVoter::EDIT_SECURITY, UserVoter::DELETE, UserVoter::VIEW_HISTORY]
            // History does not compare scopes.
            : [UserVoter::VIEW_HISTORY];
        self::assertSame(self::expected($granted), $this->votes($actor, $target));
    }

    public function testChrootedSuperadminActsEverywhere(): void
    {
        self::assertSame(
            self::expected(self::ALL),
            $this->votes(self::user('me', ['ROLE_SUPERADMIN'], self::node(1)), self::user('other')),
        );
    }

    /**
     * @return iterable<string, array{User, User, bool}> actor, target, whether it may be impersonated
     */
    public static function impersonationProvider(): iterable
    {
        $actor = self::user('me', ['ROLE_ALLOWED_TO_SWITCH', 'ROLE_ACCESS_NODES']);

        yield 'fewer roles' => [$actor, self::user('other', ['ROLE_ACCESS_NODES']), true];
        yield 'a role the actor lacks' => [$actor, self::user('other', ['ROLE_ACCESS_SETTINGS']), false];
        yield 'superadmin' => [$actor, self::user('other', ['ROLE_SUPERADMIN']), false];
        yield 'superadmin by superadmin' => [self::user('me', ['ROLE_SUPERADMIN']), self::user('other', ['ROLE_SUPERADMIN']), true];
        yield 'outside the chroot of the actor' => [self::user('me', [], self::node(1)), self::user('other'), false];
        yield 'inside the chroot of the actor' => [self::user('me', [], self::node(1)), self::user('other', [], self::node(2)), true];
    }

    /**
     * @dataProvider impersonationProvider
     */
    public function testImpersonationNeverGivesMoreThanTheActorHolds(User $actor, User $target, bool $granted): void
    {
        $token = new UsernamePasswordToken($actor, 'main', $actor->getRoles());

        self::assertSame(
            $granted ? VoterInterface::ACCESS_GRANTED : VoterInterface::ACCESS_DENIED,
            self::createVoter()->vote($token, $target, ['USER_IMPERSONATE']),
        );
    }

    /**
     * Actions voted USER_EDIT until 2.7 still consult the voters of a project deciding it.
     *
     * @dataProvider userEditDependentProvider
     *
     * @param list<string> $roles
     */
    public function testProjectVoterDenyingUserEditIsConsulted(array $roles, string $attribute): void
    {
        $denyUserEdit = new class extends Voter {
            protected function supports(string $attribute, mixed $subject): bool
            {
                return UserVoter::EDIT === $attribute;
            }

            protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
            {
                return false;
            }
        };
        $actor = self::user('me', $roles);
        $token = new UsernamePasswordToken($actor, 'main', $actor->getRoles());
        $vote = static fn (AccessDecisionStrategyInterface $strategy, VoterInterface ...$voters): int => self::createVoter($strategy, ...$voters)
            ->vote($token, self::user('other'), [$attribute]);

        self::assertSame(VoterInterface::ACCESS_GRANTED, $vote(new UnanimousStrategy()), 'No project voter.');
        self::assertSame(VoterInterface::ACCESS_DENIED, $vote(new UnanimousStrategy(), $denyUserEdit), 'Unanimous strategy.');
        self::assertSame(VoterInterface::ACCESS_GRANTED, $vote(new AffirmativeStrategy(), $denyUserEdit), 'Default strategy.');
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function userEditDependentProvider(): iterable
    {
        foreach ([UserVoter::EDIT_ROLES, UserVoter::EDIT_GROUPS, UserVoter::EDIT_SECURITY, UserVoter::DELETE] as $attribute) {
            yield $attribute.' as user manager' => [['ROLE_ACCESS_USERS', 'ROLE_ACCESS_USERS_DELETE'], $attribute];
            yield $attribute.' as superadmin' => [['ROLE_SUPERADMIN'], $attribute];
        }
        yield UserVoter::EDIT_CHROOT.' as superadmin' => [['ROLE_SUPERADMIN'], UserVoter::EDIT_CHROOT];
    }

    public function testUnsupportedAttributeOrSubjectAbstains(): void
    {
        $voter = self::createVoter();
        $actor = self::user('me', ['ROLE_SUPERADMIN']);
        $token = new UsernamePasswordToken($actor, 'main', $actor->getRoles());

        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, self::user('other'), ['USER_UNKNOWN']));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, self::user('other'), ['ROLE_ACCESS_USERS']));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, new Group(), [UserVoter::EDIT]));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, null, [UserVoter::EDIT]));
        self::assertFalse($voter->supportsType(Group::class));
        self::assertFalse($voter->supportsAttribute('GROUP_EDIT'));
    }
}
