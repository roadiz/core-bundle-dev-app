<?php

declare(strict_types=1);

namespace App\Tests;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use ApiPlatform\Symfony\Bundle\Test\Client;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\Role;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Roadiz does not serve GraphQL, even when the project configuration enables it
 * (config/packages/test/api_platform.yaml simulates such a project).
 */
final class GraphQlDisabledTest extends ApiTestCase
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
        $em = $this->em();
        if ([] !== $this->userIds) {
            $em->createQuery('DELETE FROM '.User::class.' u WHERE u.id IN (:ids)')
                ->setParameter('ids', $this->userIds)
                ->execute();
        }
        if ([] !== $this->roleIds) {
            $em->createQuery('DELETE FROM '.Role::class.' r WHERE r.id IN (:ids)')
                ->setParameter('ids', $this->roleIds)
                ->execute();
            $em->getConfiguration()->getResultCache()?->deleteItem('RZRoleAllBasic');
        }
        $this->userIds = [];
        $this->roleIds = [];

        parent::tearDown();
    }

    public function testAnonymousGraphQlRequestsAreNotFound(): void
    {
        $client = self::createClient();
        $user = $this->createUser(['ROLE_SUPERADMIN']);
        $hash = $user->getPassword();

        $this->assertGraphQlNotFound($client, '{ users { edges { node { id email } } } }');
        // GET request: not covered by method-based access_control rules on /api.
        $this->assertGraphQlNotFound($client, sprintf(
            'mutation { updateUser(input: {id: "/api/users/%d", plainPassword: "Changed-Pass-456!"}) { user { id } } }',
            $user->getId()
        ));

        $em = $this->em();
        $em->clear();
        $reloaded = $em->find(User::class, $user->getId());
        self::assertInstanceOf(User::class, $reloaded);
        self::assertSame($hash, $reloaded->getPassword());
    }

    public function testAuthenticatedGraphQlRequestsAreNotFound(): void
    {
        $client = self::createClient();
        $user = $this->createUser(['ROLE_SUPERADMIN']);
        $token = $this->service(JWTTokenManagerInterface::class)->create($user);

        $this->assertGraphQlNotFound($client, '{ users { edges { node { id email } } } }', $token);
    }

    public function testGraphQlToolsAreNotFound(): void
    {
        $client = self::createClient();

        // The last route is declared by the project (config/routes.yaml), not by API Platform.
        $paths = ['/api/graphql/graphiql', '/api/graphql/graphql_playground', '/api/docs/graphql_playground'];
        $statuses = [];
        foreach ($paths as $path) {
            $statuses[$path] = $client->request('GET', $path, ['headers' => ['Accept' => 'text/html']])->getStatusCode();
        }

        self::assertSame(array_fill_keys($paths, 404), $statuses);
    }

    public function testPublicRestResourcesAreUnchanged(): void
    {
        $client = self::createClient();

        foreach (['/api/tags', '/api/translations'] as $path) {
            $client->request('GET', $path, ['headers' => ['Accept' => 'application/ld+json']]);
            self::assertResponseIsSuccessful($path);
        }
    }

    private function assertGraphQlNotFound(Client $client, string $query, ?string $token = null): void
    {
        $headers = ['Accept' => 'application/json'];
        if (null !== $token) {
            $headers['Authorization'] = 'Bearer '.$token;
        }

        $response = $client->request('GET', '/api/graphql', ['query' => ['query' => $query], 'headers' => $headers]);
        self::assertSame(404, $response->getStatusCode(), 'GET '.$query);

        $response = $client->request('POST', '/api/graphql', ['json' => ['query' => $query], 'headers' => $headers]);
        self::assertSame(404, $response->getStatusCode(), 'POST '.$query);
    }

    /**
     * @param array<string> $roles
     */
    private function createUser(array $roles): User
    {
        $em = $this->em();
        $user = new User();
        $user->setUsername('graphql-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword($this->service(UserPasswordHasherInterface::class)->hashPassword($user, 'Initial-Pass-123!'));
        foreach ($roles as $roleName) {
            $user->addRoleEntity($this->getRole($roleName));
        }
        $user->setEnabled(true);
        $em->persist($user);
        $em->flush();
        $this->userIds[] = (int) $user->getId();

        return $user;
    }

    /**
     * Roles are not seeded in the 2.5 test database.
     */
    private function getRole(string $roleName): Role
    {
        $em = $this->em();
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

    private function em(): EntityManagerInterface
    {
        return $this->service(EntityManagerInterface::class);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    private function service(string $id): object
    {
        $service = static::getContainer()->get($id);
        self::assertInstanceOf($id, $service);

        return $service;
    }
}
