<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Entity\Role;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Preview\PreviewResolverInterface;
use RZ\Roadiz\CoreBundle\Preview\User\PreviewUser;
use RZ\Roadiz\CoreBundle\Realm\RealmResolver;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Granted and denied realms must reflect the credentials of each request:
 * the submitted realm password, the token roles and the exact user identifier.
 * Successive requests must not influence each other.
 */
final class RealmResolverCachingTest extends KernelTestCase
{
    private const REALM_PASSWORD = 'realm-secret';

    /** @var array<object> */
    private array $createdEntities = [];

    protected function setUp(): void
    {
        self::bootKernel();
        static::getContainer()->get('cache.app')->clear();
    }

    protected function tearDown(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        // Remove realms first, then users and roles they reference.
        foreach (array_reverse($this->createdEntities) as $entity) {
            $managed = $em->find($entity::class, $entity->getId());
            if (null !== $managed) {
                $em->remove($managed);
            }
        }
        $em->flush();
        $this->createdEntities = [];
        static::getContainer()->get('cache.app')->clear();

        parent::tearDown();
    }

    public function testPasswordRealmIsEvaluatedForEachAnonymousRequest(): void
    {
        $realm = $this->createRealm(RealmInterface::TYPE_PLAIN_PASSWORD);

        $this->assertRealmGranted(true, $realm, null, ['password' => self::REALM_PASSWORD]);
        $this->assertRealmGranted(false, $realm, null);
    }

    public function testPasswordRealmIsEvaluatedForEachAnonymousRequestReverseOrder(): void
    {
        $realm = $this->createRealm(RealmInterface::TYPE_PLAIN_PASSWORD);

        $this->assertRealmGranted(false, $realm, null);
        $this->assertRealmGranted(true, $realm, null, ['password' => self::REALM_PASSWORD]);
    }

    public function testPreviewTokenDoesNotAffectFullTokenOfSameUser(): void
    {
        $role = $this->createRole();
        $realm = $this->createRealm(RealmInterface::TYPE_ROLE, $role);
        $user = $this->createUser('realm-preview-'.uniqid().'@test.test');
        $previewRole = static::getContainer()->get(PreviewResolverInterface::class)->getRequiredRole();

        $this->assertRealmGranted(false, $realm, new PreviewUser($user->getUserIdentifier(), [$previewRole]), [], [$previewRole]);
        $this->assertRealmGranted(true, $realm, $user, [], ['ROLE_USER', $role->getRole()]);
    }

    public function testRoleChangeIsTakenIntoAccountImmediately(): void
    {
        $role = $this->createRole();
        $realm = $this->createRealm(RealmInterface::TYPE_ROLE, $role);
        $user = $this->createUser('realm-role-'.uniqid().'@test.test');

        $this->assertRealmGranted(false, $realm, $user, [], ['ROLE_USER']);
        $this->assertRealmGranted(true, $realm, $user, [], ['ROLE_USER', $role->getRole()]);
    }

    public function testUserRealmDistinguishesIdentifiersWithSameSlug(): void
    {
        $suffix = uniqid();
        $grantedUser = $this->createUser('a.b.'.$suffix.'@x.test');
        $otherUser = $this->createUser('a-b-'.$suffix.'@x.test');
        $realm = $this->createRealm(RealmInterface::TYPE_USER, null, $grantedUser);

        $this->assertRealmGranted(true, $realm, $grantedUser, [], ['ROLE_USER']);
        $this->assertRealmGranted(false, $realm, $otherUser, [], ['ROLE_USER']);
    }

    /**
     * Simulates one request (query parameters and token) and checks the realm
     * is in the granted list and not in the denied one, or the reverse.
     *
     * @param array<string, string> $query
     * @param array<string>         $roles
     */
    private function assertRealmGranted(bool $expected, Realm $realm, ?UserInterface $user, array $query = [], array $roles = []): void
    {
        $container = static::getContainer();
        $requestStack = $container->get(RequestStack::class);
        $container->get(TokenStorageInterface::class)->setToken(
            null !== $user ? new UsernamePasswordToken($user, 'api', $roles) : null
        );
        $requestStack->push(Request::create('/api/attribute_values', 'GET', $query));
        try {
            $resolver = $container->get(RealmResolver::class);
            $ids = fn (array $realms) => array_map(fn (RealmInterface $r) => $r->getId(), $realms);
            self::assertSame($expected, \in_array($realm->getId(), $ids($resolver->getGrantedRealms()), true), 'Granted realms');
            self::assertSame(!$expected, \in_array($realm->getId(), $ids($resolver->getDeniedRealms()), true), 'Denied realms');
        } finally {
            $requestStack->pop();
            $container->get(TokenStorageInterface::class)->setToken(null);
        }
    }

    private function createRealm(string $type, ?Role $role = null, ?User $realmUser = null): Realm
    {
        $realm = new Realm();
        $realm->setName('realm-resolver-'.uniqid());
        $realm->setType($type);
        $realm->setBehaviour(RealmInterface::BEHAVIOUR_DENY);
        match ($type) {
            RealmInterface::TYPE_PLAIN_PASSWORD => $realm->setPlainPassword(self::REALM_PASSWORD),
            RealmInterface::TYPE_ROLE => $realm->setRoleEntity($role),
            RealmInterface::TYPE_USER => $realm->setUsers(new ArrayCollection(null !== $realmUser ? [$realmUser] : [])),
        };

        return $this->persist($realm);
    }

    private function createRole(): Role
    {
        return $this->persist(new Role('ROLE_REALM_RESOLVER_TEST_'.uniqid()));
    }

    private function createUser(string $username): User
    {
        $user = new User();
        $user->setUsername($username);
        $user->setEmail($username);
        $user->setPassword('not-used');
        $user->setEnabled(true);

        return $this->persist($user);
    }

    /**
     * @template T of object
     *
     * @param T $entity
     *
     * @return T
     */
    private function persist(object $entity): object
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->persist($entity);
        $em->flush();
        $this->createdEntities[] = $entity;

        return $entity;
    }
}
