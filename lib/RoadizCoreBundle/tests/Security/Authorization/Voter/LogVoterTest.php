<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Security\Authorization\Voter;

use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectRepository;
use Lexik\Bundle\JWTAuthenticationBundle\Security\User\JWTUser;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Logger\Entity\Log;
use RZ\Roadiz\CoreBundle\Node\NodeOffspringResolverInterface;
use RZ\Roadiz\CoreBundle\Security\Authorization\Chroot\NodeChrootResolver;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\LogVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManager;
use Symfony\Component\Security\Core\Authorization\Voter\RoleHierarchyVoter;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Yaml\Yaml;

final class LogVoterTest extends TestCase
{
    private const int CHROOT = 10;
    private const int INSIDE = 20;
    private const int OUTSIDE = 99;
    private const int INSIDE_SOURCE = 200;

    /**
     * @param list<string> $roles
     */
    private function vote(array $roles, mixed $subject, ?int $chrootId = null, ?UserInterface $user = null, string $attribute = LogVoter::READ): int
    {
        /** @var array<string, list<string>> $hierarchy */
        $hierarchy = Yaml::parseFile(__DIR__.'/../../../../config/packages/role_hierarchy.yaml')['security']['role_hierarchy'];
        $roleVoter = new RoleHierarchyVoter(new RoleHierarchy($hierarchy));

        $chroot = null !== $chrootId ? $this->node($chrootId) : null;
        $chrootResolver = $this->createMock(NodeChrootResolver::class);
        $chrootResolver->method('getChroot')->willReturn($chroot);
        $offspringResolver = $this->createMock(NodeOffspringResolverInterface::class);
        $offspringResolver->method('getAllOffspringIds')->willReturn([self::INSIDE]);

        $nodeVoter = new NodeVoter($chrootResolver, $offspringResolver, new AccessDecisionManager([$roleVoter]));
        $voter = new LogVoter(new AccessDecisionManager([$roleVoter, $nodeVoter]), $chrootResolver, $this->managerRegistry());

        $roles = ['ROLE_BACKEND_USER', ...$roles];
        $user ??= new InMemoryUser('test', null, $roles);

        return $voter->vote(new UsernamePasswordToken($user, 'main', $roles), $subject, [$attribute]);
    }

    private function managerRegistry(): ManagerRegistry
    {
        $nodes = [self::CHROOT => $this->node(self::CHROOT), self::INSIDE => $this->node(self::INSIDE), self::OUTSIDE => $this->node(self::OUTSIDE)];
        $source = $this->createMock(NodesSources::class);
        $source->method('getNode')->willReturn($nodes[self::INSIDE]);

        $nodeRepository = $this->createMock(ObjectRepository::class);
        $nodeRepository->method('find')->willReturnCallback(fn (mixed $id) => $nodes[(int) $id] ?? null);
        $sourceRepository = $this->createMock(ObjectRepository::class);
        $sourceRepository->method('find')->willReturnCallback(fn (mixed $id) => self::INSIDE_SOURCE === (int) $id ? $source : null);

        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getRepository')->willReturnCallback(fn (string $class) => Node::class === $class ? $nodeRepository : $sourceRepository);

        return $registry;
    }

    private function node(int $id): Node
    {
        return (new Node())->setId($id);
    }

    private static function log(?string $entityClass = null, int|string|null $entityId = null, int|string|null $userId = null): Log
    {
        return (new Log(Logger::INFO, 'message'))
            ->setEntityClass($entityClass)
            ->setEntityId($entityId)
            ->setUserId($userId);
    }

    /**
     * READ on an entry of a node follows NodeVoter::READ_LOGS on its node; any other entry
     * needs ROLE_ACCESS_LOGS.
     *
     * @return iterable<string, array{list<string>, bool, bool}>
     */
    public static function roleMatrixProvider(): iterable
    {
        yield 'backend user only' => [[], false, false];
        yield 'nodes' => [['ROLE_ACCESS_NODES'], true, false];
        yield 'logs' => [['ROLE_ACCESS_LOGS'], true, true];
        yield 'users' => [['ROLE_ACCESS_USERS'], false, false];
        yield 'superadmin' => [['ROLE_SUPERADMIN'], true, true];
    }

    /**
     * @dataProvider roleMatrixProvider
     *
     * @param list<string> $roles
     */
    public function testRoleMatrix(array $roles, bool $nodeEntry, bool $otherEntry): void
    {
        $expected = fn (bool $granted) => $granted ? VoterInterface::ACCESS_GRANTED : VoterInterface::ACCESS_DENIED;

        self::assertSame($expected($nodeEntry), $this->vote($roles, self::log(Node::class, self::OUTSIDE)), 'node entry');
        self::assertSame($expected($nodeEntry), $this->vote($roles, self::log(NodesSources::class, self::INSIDE_SOURCE)), 'node-source entry');
        self::assertSame($expected($otherEntry), $this->vote($roles, self::log(Tag::class, 5)), 'tag entry');
        self::assertSame($expected($otherEntry), $this->vote($roles, self::log()), 'entry without entity');
        self::assertSame($expected($otherEntry), $this->vote($roles, self::log(Node::class, 12345)), 'entry of a removed node');
        self::assertSame($expected($otherEntry), $this->vote($roles, self::log(NodesSources::class)), 'node-source entry without id');
    }

    public function testChrootedUserReadsNodeEntriesInsideChrootOnly(): void
    {
        foreach (['nodes' => ['ROLE_ACCESS_NODES'], 'logs' => ['ROLE_ACCESS_LOGS'], 'superadmin' => ['ROLE_SUPERADMIN']] as $label => $roles) {
            self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote($roles, self::log(Node::class, self::INSIDE), self::CHROOT), $label.' inside');
            self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote($roles, self::log(NodesSources::class, self::INSIDE_SOURCE), self::CHROOT), $label.' source inside');
            // NodeVoter::READ_LOGS excludes the chroot node itself.
            self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($roles, self::log(Node::class, self::CHROOT), self::CHROOT), $label.' on chroot');
            self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($roles, self::log(Node::class, self::OUTSIDE), self::CHROOT), $label.' outside');
            self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($roles, self::log(Node::class, 12345), self::CHROOT), $label.' removed node');
        }
        // Entries of other entities are not restricted by the chroot.
        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote(['ROLE_ACCESS_LOGS'], self::log(Tag::class, 5), self::CHROOT));
    }

    public function testUserReadsOwnEntriesButNotOwnNodeEntriesWithoutNodeLogsAccess(): void
    {
        $user = (new User())->setUsername('me');
        $user->setId(7);
        $user->setUserRoles(['ROLE_BACKEND_USER']);

        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote([], self::log(Tag::class, 5, 7), user: $user), 'own entry');
        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote([], self::log(userId: '7'), user: $user), 'own entry, string id');
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote([], self::log(Tag::class, 5, 8), user: $user), 'another user entry');
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote([], self::log(Node::class, self::OUTSIDE, 7), user: $user), 'own node entry');
    }

    /**
     * Users that are not User entities are never the author of an entry, even with the same name.
     */
    public function testNonEntityUsersNeedLogsRole(): void
    {
        $log = self::log(Tag::class, 5)->setUsername('test');

        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote([], $log, user: new JWTUser('test', ['ROLE_BACKEND_USER'])));
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote([], $log));
        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote(['ROLE_ACCESS_LOGS'], $log, user: new JWTUser('test', ['ROLE_BACKEND_USER', 'ROLE_ACCESS_LOGS'])));
    }

    public function testAbstainsOnUnsupportedSubjectOrAttribute(): void
    {
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], null));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], Log::class));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], $this->node(self::INSIDE)));
        foreach (['EDIT', 'DELETE', 'READ_LOGS'] as $attribute) {
            self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], self::log(), attribute: $attribute), $attribute);
        }
    }
}
