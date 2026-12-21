<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Story\PersonaStory;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * `GET /api/admin/users[/{id}]`, `/users/{id}/logs` and `/roles`: users are filtered as UserVoter::VIEW (superadmins
 * to superadmins, chrooted managers inside their chroot), and never expose a password.
 */
final class UsersTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    private string $token;
    /** @var list<int> */
    private array $users = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->token = 'api-users-'.substr(md5(uniqid('', true)), 0, 10);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        foreach ($this->users as $id) {
            if (null !== $user = $em->find(User::class, $id)) {
                $em->remove($user);
                $em->flush();
            }
        }

        parent::tearDown();
    }

    public function testListingIsFilteredAsView(): void
    {
        $chroot = $this->chroot();
        $plain = $this->createUser('plain');
        $super = $this->createUser('super', ['ROLE_SUPERADMIN']);
        $inside = $this->createUser('inside', [], $chroot);

        self::assertSame([$inside, $plain], $this->listedIds(Persona::USER_MANAGER));
        self::assertSame([$inside, $plain, $super], $this->listedIds(Persona::SUPERADMIN));
        self::assertSame([$inside], $this->listedIds(Persona::USER_MANAGER_CHROOTED));

        $result = $this->send('GET', '/api/admin/users?search='.$this->token.'&enabled=true&order[username]=desc', Persona::USER_MANAGER)->toArray();
        self::assertSame([$plain, $inside], array_column($result['hydra:member'], 'id'));

        $this->send('GET', '/api/admin/users?enabled=maybe', Persona::USER_MANAGER);
        self::assertProblemJson(400);
        $this->send('GET', '/api/admin/users', Persona::EDITOR);
        self::assertProblemJson(403);
        // Without administration, ROLE_ACCESS_USERS is never granted.
        self::createClient()->request('GET', '/api/admin/users', ['auth_bearer' => self::personaApiToken(Persona::ADMIN, administration: false)['secret']]);
        self::assertProblemJson(403);

        $listings = array_column($this->send('GET', '/api/admin/listings', Persona::USER_MANAGER)->toArray()['hydra:member'], 'resourceClass');
        self::assertContains(User::class, $listings);
    }

    public function testItemNeverExposesPasswords(): void
    {
        $plain = $this->createUser('plain', ['ROLE_ACCESS_NODES']);
        $super = $this->createUser('super', ['ROLE_SUPERADMIN']);

        $response = $this->send('GET', '/api/admin/users/'.$plain, Persona::USER_MANAGER);
        $item = $response->toArray();
        self::assertSame([$this->token.'-plain', $this->token.'-plain@example.test', true, true, ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES'], [], null], [
            $item['username'], $item['email'], $item['hasPassword'], $item['enabled'], $item['roles'], $item['groups'], $item['chroot'],
        ]);
        self::assertSame([], array_intersect(['password', 'plainPassword', 'confirmationToken', 'salt'], array_keys($item)));
        self::assertNotEmpty($response->getHeaders()['etag'][0] ?? null);

        // Superadmins to superadmins only, other users to user managers only, own account to anyone.
        $this->send('GET', '/api/admin/users/'.$super, Persona::USER_MANAGER);
        self::assertProblemJson(404);
        $this->send('GET', '/api/admin/users/'.$super, Persona::SUPERADMIN);
        self::assertResponseIsSuccessful();
        $this->send('GET', '/api/admin/users/'.$plain, Persona::EDITOR);
        self::assertProblemJson(404);
        $editor = (int) self::persona(Persona::EDITOR)->getId();
        $own = $this->send('GET', '/api/admin/users/'.$editor, Persona::EDITOR)->toArray();
        self::assertSame(['Persona editor'], array_column($own['groups'], 'name'));
        $this->send('GET', '/api/admin/users/999999999', Persona::SUPERADMIN);
        self::assertProblemJson(404);
    }

    public function testLogsNeedTheHistoryRight(): void
    {
        $plain = $this->createUser('plain');
        $editor = (int) self::persona(Persona::EDITOR)->getId();

        $this->send('GET', '/api/admin/users/'.$editor.'/logs', Persona::EDITOR);
        self::assertResponseIsSuccessful();
        // ROLE_ACCESS_USERS without ROLE_ACCESS_LOGS.
        $this->send('GET', '/api/admin/users/'.$plain.'/logs', Persona::USER_MANAGER);
        self::assertProblemJson(403);
        $this->send('GET', '/api/admin/users/'.$plain.'/logs', Persona::EDITOR);
        self::assertProblemJson(404);
        $this->send('GET', '/api/admin/users/'.$plain.'/logs', Persona::ADMIN);
        self::assertResponseIsSuccessful();
    }

    public function testRolesCatalogue(): void
    {
        $roles = array_column($this->send('GET', '/api/admin/roles', Persona::USER_MANAGER)->toArray()['roles'], 'assignable', 'role');
        self::assertResponseIsSuccessful();
        self::assertTrue($roles['ROLE_ACCESS_USERS']);
        self::assertTrue($roles['ROLE_ACCESS_USERS_DETAIL']);
        self::assertFalse($roles['ROLE_SUPERADMIN']);
        self::assertFalse($roles['ROLE_ACCESS_NODES']);
        $names = array_keys($roles);
        $sorted = $names;
        sort($sorted);
        self::assertSame($sorted, $names);

        $all = array_column($this->send('GET', '/api/admin/roles', Persona::SUPERADMIN)->toArray()['roles'], 'assignable', 'role');
        self::assertSame([true, true], [$all['ROLE_SUPERADMIN'], $all['ROLE_ACCESS_NODES']]);

        $this->send('GET', '/api/admin/roles', Persona::EDITOR);
        self::assertProblemJson(403);
        self::createClient()->request('GET', '/api/admin/roles', ['auth_bearer' => self::personaApiToken(Persona::ADMIN, administration: false)['secret']]);
        self::assertProblemJson(403);
    }

    /**
     * @return list<int> ids of the test users listed to the persona
     */
    private function listedIds(Persona $persona): array
    {
        $result = $this->send('GET', '/api/admin/users?search='.$this->token, $persona)->toArray();
        self::assertResponseIsSuccessful();

        return array_column($result['hydra:member'], 'id');
    }

    private function send(string $method, string $uri, Persona $persona): ResponseInterface
    {
        $this->em()->clear();

        return self::createClient()->request($method, $uri, [
            'auth_bearer' => self::personaApiToken($persona)['secret'],
            'headers' => ['Accept' => 'application/ld+json'],
        ]);
    }

    private function chroot(): Node
    {
        $chroot = $this->em()->getRepository(Node::class)->findOneBy(['nodeName' => PersonaStory::CHROOT_NODE_NAME]);
        self::assertInstanceOf(Node::class, $chroot);

        return $chroot;
    }

    /**
     * @param list<string> $roles
     */
    private function createUser(string $name, array $roles = [], ?Node $chroot = null): int
    {
        $em = $this->em();
        $user = new User();
        $user->setUsername($this->token.'-'.$name);
        $user->setEmail($user->getUsername().'@example.test');
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_BACKEND_USER', ...$roles]);
        $user->setChroot(null !== $chroot ? $em->find(Node::class, $chroot->getId()) : null);
        $em->persist($user);
        $em->flush();
        $this->users[] = (int) $user->getId();

        return (int) $user->getId();
    }

    private function em(): EntityManagerInterface
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }
}
