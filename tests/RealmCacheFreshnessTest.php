<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Entity\Role;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Realm\RealmResolverInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * A realm saved by any process applies to the next request, whatever a previous
 * request cached about realms.
 */
final class RealmCacheFreshnessTest extends KernelTestCase
{
    private ?int $realmId = null;
    private ?int $userId = null;

    protected function tearDown(): void
    {
        $container = static::getContainer();
        if (null !== $this->realmId) {
            $container->get(EntityManagerInterface::class)
                ->getConnection()
                ->delete('realms', ['id' => $this->realmId]);
        }
        if (null !== $this->userId) {
            $container->get(EntityManagerInterface::class)
                ->getConnection()
                ->delete('users', ['id' => $this->userId]);
        }
        $container->get('cache.app')->clear();

        parent::tearDown();
    }

    public function testNewRealmIsSeenByTheNextRequest(): void
    {
        $container = static::getContainer();
        $container->get('cache.app')->clear();
        $em = $container->get(EntityManagerInterface::class);
        $resolver = $container->get(RealmResolverInterface::class);
        // Anonymous request: decisions about existing realms are computed.
        $resolver->getDeniedRealms();

        $realm = new Realm();
        $realm->setName('freshness-realm-' . uniqid());
        $realm->setType(RealmInterface::TYPE_ROLE);
        $realm->setBehaviour(RealmInterface::BEHAVIOUR_DENY);
        $realm->setRoleEntity($em->getRepository(Role::class)->findOneByName('ROLE_ACCESS_NODES'));
        $em->persist($realm);
        $em->flush();
        $this->realmId = (int) $realm->getId();
        $container->get('services_resetter')->reset();

        $deniedIds = array_map(fn (RealmInterface $denied) => $denied->getId(), $resolver->getDeniedRealms());
        self::assertContains($this->realmId, $deniedIds, 'The next anonymous request is denied the new realm.');
    }

    public function testUserAddedToARealmIsSeenByTheNextRequest(): void
    {
        $container = static::getContainer();
        $container->get('cache.app')->clear();
        $em = $container->get(EntityManagerInterface::class);

        $user = new User();
        $user->setUsername('freshness-user-' . uniqid());
        $user->setEmail(uniqid() . '@example.test');
        $user->setPassword('not-used');
        $em->persist($user);
        $realm = new Realm();
        $realm->setName('freshness-user-realm-' . uniqid());
        $realm->setType(RealmInterface::TYPE_USER);
        $realm->setBehaviour(RealmInterface::BEHAVIOUR_DENY);
        $em->persist($realm);
        $em->flush();
        $this->userId = (int) $user->getId();
        $this->realmId = (int) $realm->getId();

        $this->setToken($user);
        $resolver = $container->get(RealmResolverInterface::class);
        self::assertNotContains($this->realmId, $this->grantedIds($resolver));

        // Only the realm users change.
        $realm->getUsers()->add($user);
        $em->flush();
        $container->get('services_resetter')->reset();
        $this->setToken($user);

        self::assertContains(
            $this->realmId,
            $this->grantedIds($resolver),
            'The next request of this user is granted the realm.'
        );
    }

    private function setToken(User $user): void
    {
        static::getContainer()->get('security.token_storage')->setToken(
            new UsernamePasswordToken($user, 'main', $user->getRoles())
        );
    }

    /**
     * @return list<int|string|null>
     */
    private function grantedIds(RealmResolverInterface $resolver): array
    {
        return array_map(fn (RealmInterface $granted) => $granted->getId(), $resolver->getGrantedRealms());
    }
}
