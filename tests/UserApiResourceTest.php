<?php

declare(strict_types=1);

namespace App\Tests;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use ApiPlatform\Symfony\Bundle\Test\Client;
use Doctrine\ORM\EntityManagerInterface;
use JMS\Serializer\SerializationContext;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\Role;
use RZ\Roadiz\CoreBundle\Entity\User;

/**
 * User API resources, as declared by the project config/api_resources/*.yaml files:
 * item reads are checked against the target user, and secret tokens are never serialized.
 */
final class UserApiResourceTest extends ApiTestCase
{
    /**
     * @var array<int>
     */
    private array $userIds = [];

    /**
     * @var array<int>
     */
    private array $roleIds = [];

    protected function tearDown(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        if ([] !== $this->userIds) {
            $em->createQuery('DELETE FROM ' . User::class . ' u WHERE u.id IN (:ids)')
                ->setParameter('ids', $this->userIds)
                ->execute();
        }
        if ([] !== $this->roleIds) {
            $em->createQuery('DELETE FROM ' . Role::class . ' r WHERE r.id IN (:ids)')
                ->setParameter('ids', $this->roleIds)
                ->execute();
        }
        $this->userIds = [];
        $this->roleIds = [];
        $this->clearRoleCache();

        parent::tearDown();
    }

    public function testUserItemDoesNotSerializeSecretToken(): void
    {
        $client = self::createClient();
        $manager = $this->createUser(['ROLE_BACKEND_USER', 'ROLE_ACCESS_USERS']);
        $target = $this->createUser(['ROLE_BACKEND_USER'], 'secret-token-' . uniqid());

        $data = $this->getAs($client, $manager, '/api/users/' . $target->getId());

        self::assertResponseIsSuccessful();
        self::assertArrayNotHasKey('confirmationToken', $data);
        self::assertSame($target->getEmail(), $data['email'] ?? null);
        // Other user_security fields are kept
        self::assertArrayHasKey('enabled', $data);
        self::assertArrayHasKey('locked', $data);
        self::assertArrayHasKey('passwordRequestedAt', $data);
    }

    public function testSerializersDoNotExposeSecretToken(): void
    {
        // Persisted: API Platform normalizers need an IRI, even in plain json format.
        $user = $this->createUser(['ROLE_USER'], 'secret-token-' . uniqid());
        $secrets = [(string) $user->getConfirmationToken(), $user->getPassword()];

        // JMS (exports, projects) with every user group, then without any group.
        $jms = self::getContainer()->get('jms_serializer');
        foreach ([['user', 'user_personal', 'user_security'], null] as $groups) {
            $context = SerializationContext::create();
            if (null !== $groups) {
                $context->setGroups($groups);
            }
            $json = $jms->serialize($user, 'json', $context);
            foreach ($secrets as $secret) {
                self::assertStringNotContainsString($secret, $json);
            }
            self::assertStringContainsString($user->getUsername(), $json);
        }

        // Symfony serializer (API Platform) with every user group, then without any group.
        $serializer = self::getContainer()->get('serializer');
        foreach ([['groups' => ['user', 'user_personal', 'user_security']], []] as $context) {
            $json = $serializer->serialize($user, 'json', $context);
            foreach ($secrets as $secret) {
                self::assertStringNotContainsString($secret, $json);
            }
            self::assertStringContainsString($user->getUsername(), $json);
        }
    }

    public function testUserManagerCannotReadSuperAdmin(): void
    {
        $client = self::createClient();
        $manager = $this->createUser(['ROLE_BACKEND_USER', 'ROLE_ACCESS_USERS']);
        $superAdmin = $this->createUser(['ROLE_SUPERADMIN'], 'secret-token-' . uniqid());

        $this->getAs($client, $manager, '/api/users/' . $superAdmin->getId());

        self::assertResponseStatusCodeSame(403);
    }

    public function testSuperAdminCanReadSuperAdmin(): void
    {
        $client = self::createClient();
        // Super admins are granted every role stored in database.
        $this->getRole('ROLE_ACCESS_USERS');
        $this->clearRoleCache();
        $actor = $this->createUser(['ROLE_SUPERADMIN']);
        $superAdmin = $this->createUser(['ROLE_SUPERADMIN']);

        $this->getAs($client, $actor, '/api/users/' . $superAdmin->getId());

        self::assertResponseIsSuccessful();
    }

    public function testUserCanReadOwnAccount(): void
    {
        $client = self::createClient();
        $user = $this->createUser(['ROLE_USER']);

        $data = $this->getAs($client, $user, '/api/users/' . $user->getId());

        self::assertResponseIsSuccessful();
        self::assertSame($user->getEmail(), $data['email'] ?? null);
    }

    public function testUserCannotReadAnotherAccountWithoutRole(): void
    {
        $client = self::createClient();
        $user = $this->createUser(['ROLE_USER']);
        $other = $this->createUser(['ROLE_USER']);

        $this->getAs($client, $user, '/api/users/' . $other->getId());

        self::assertResponseStatusCodeSame(403);
    }

    public function testMeOutputIsUnchanged(): void
    {
        $client = self::createClient();
        $user = $this->createUser(['ROLE_BACKEND_USER', 'ROLE_ACCESS_USERS'], 'secret-token-' . uniqid());
        $user->setFirstName('Jane');
        $user->setLastName('Doe');
        $user->setLocale('fr');
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $data = $this->getAs($client, $user, '/api/me');

        self::assertResponseIsSuccessful();
        // Snapshot of /api/me payload: it must not change. With the JWT user provider,
        // the token user is not a User entity: no names nor locale, and a generated @id.
        self::assertStringStartsWith('/api/.well-known/genid/', (string) ($data['@id'] ?? ''));
        unset($data['@id']);
        self::assertSame([
            '@context' => '/api/contexts/UserOutput',
            '@type' => 'UserOutput',
            'identifier' => $user->getUsername(),
            'roles' => ['ROLE_BACKEND_USER', 'ROLE_ACCESS_USERS', 'ROLE_USER'],
            'emailValidated' => false,
        ], $data);
    }

    /**
     * @param array<string> $roles
     */
    private function createUser(array $roles, ?string $confirmationToken = null): User
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $user = new User();
        $user->setUsername('user-api-' . uniqid() . '@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used-password-hash');
        foreach ($roles as $roleName) {
            $user->addRoleEntity($this->getRole($roleName));
        }
        $user->setEnabled(true);
        $user->setConfirmationToken($confirmationToken);
        $user->setPasswordRequestedAt(null !== $confirmationToken ? new \DateTime() : null);
        $em->persist($user);
        $em->flush();
        $this->userIds[] = (int) $user->getId();

        return $user;
    }

    private function getRole(string $roleName): Role
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $role = $em->getRepository(Role::class)->findOneBy(['name' => $roleName]);
        if ($role instanceof Role) {
            return $role;
        }
        $role = new Role($roleName);
        $em->persist($role);
        $em->flush();
        $this->roleIds[] = (int) $role->getId();

        return $role;
    }

    private function clearRoleCache(): void
    {
        self::getContainer()->get(EntityManagerInterface::class)
            ->getConfiguration()
            ->getResultCache()
            ?->deleteItem('RZRoleAllBasic');
    }

    /**
     * @return array<string, mixed>
     */
    private function getAs(Client $client, User $user, string $uri): array
    {
        $token = self::getContainer()->get(JWTTokenManagerInterface::class)->create($user);
        $response = $client->request('GET', $uri, [
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
                'Accept' => 'application/ld+json',
            ],
        ]);

        return $response->toArray(false);
    }
}
