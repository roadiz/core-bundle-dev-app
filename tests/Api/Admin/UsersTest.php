<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Story\PersonaStory;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\ApiBundle\Token\ApiTokenIssuer;
use RZ\Roadiz\ApiBundle\Token\ApiTokenOrigin;
use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * `GET /api/admin/users[/{id}]`, `/users/{id}/logs`, `/users|groups/{id}/effective_roles` and `/roles`: users are filtered as UserVoter::VIEW (superadmins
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
    /** @var list<int> */
    private array $groups = [];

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

        foreach ($this->groups as $id) {
            $em->getConnection()->delete('usergroups', ['id' => $id]);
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

    public function testRolesCatalogueListsIncludedRoles(): void
    {
        $includes = array_column($this->send('GET', '/api/admin/roles', Persona::USER_MANAGER)->toArray()['roles'], 'includes', 'role');

        self::assertContains('ROLE_ACCESS_PREVIEW', $includes['ROLE_BACKEND_USER']);
        self::assertContains('ROLE_BACKEND_USER', $includes['ROLE_SUPERADMIN']);
        self::assertSame([], $includes['ROLE_ACCESS_USERS']);
        // Every included role is in the catalogue.
        self::assertSame([], array_diff(array_merge(...array_values($includes)), array_keys($includes)));
    }

    public function testEffectiveRoles(): void
    {
        $writers = $this->createGroup('writers', ['ROLE_ACCESS_TAGS', 'ROLE_BACKEND_USER']);
        $authors = $this->createGroup('authors', ['ROLE_ACCESS_TAGS']);
        $user = $this->createUser('plain', ['ROLE_ACCESS_NODES'], groups: [$writers, $authors]);
        $uri = '/api/admin/users/'.$user.'/effective_roles';
        $byRole = fn (array $result): array => array_column($result['roles'], null, 'role');

        // Groups are readable: every origin.
        $result = $this->send('GET', $uri, Persona::ADMIN)->toArray();
        self::assertResponseIsSuccessful();
        self::assertSame([$user, true], [$result['id'], $result['complete']]);
        $roles = $byRole($result);
        $writersReference = ['id' => $writers, 'name' => $this->token.' writers'];
        $authorsReference = ['id' => $authors, 'name' => $this->token.' authors'];
        self::assertSame(['role' => 'ROLE_ACCESS_NODES', 'direct' => true, 'groups' => [], 'includedIn' => []], $roles['ROLE_ACCESS_NODES']);
        self::assertSame(['role' => 'ROLE_ACCESS_TAGS', 'direct' => false, 'groups' => [$authorsReference, $writersReference], 'includedIn' => []], $roles['ROLE_ACCESS_TAGS']);
        self::assertSame(['role' => 'ROLE_BACKEND_USER', 'direct' => true, 'groups' => [$writersReference], 'includedIn' => []], $roles['ROLE_BACKEND_USER']);
        self::assertSame(['role' => 'ROLE_ACCESS_PREVIEW', 'direct' => false, 'groups' => [], 'includedIn' => ['ROLE_BACKEND_USER']], $roles['ROLE_ACCESS_PREVIEW']);
        self::assertSame(['role' => 'ROLE_DEFAULT', 'direct' => false, 'groups' => [], 'includedIn' => []], $roles['ROLE_DEFAULT']);
        $stored = $this->em()->find(User::class, $user);
        self::assertInstanceOf(User::class, $stored);
        self::assertEqualsCanonicalizing(
            array_unique(self::getContainer()->get('security.role_hierarchy')->getReachableRoleNames($stored->getRoles())),
            array_keys($roles),
        );

        // ROLE_ACCESS_USERS alone does not read groups: their roles are left out, and it is said.
        $manager = $this->createUser('manager', ['ROLE_ACCESS_USERS']);
        $result = $this->sendAs('GET', $uri, $manager)->toArray();
        self::assertFalse($result['complete']);
        $roles = $byRole($result);
        self::assertArrayNotHasKey('ROLE_ACCESS_TAGS', $roles);
        self::assertSame([], $roles['ROLE_BACKEND_USER']['groups']);
        self::assertStringNotContainsString($this->token.' writers', (string) json_encode($result));
        $this->sendAs('GET', '/api/admin/groups/'.$writers.'/effective_roles', $manager);
        self::assertProblemJson(404);

        // As the user item: superadmins to superadmins only, users outside the chroot never.
        $super = $this->createUser('super', ['ROLE_SUPERADMIN']);
        $this->send('GET', '/api/admin/users/'.$super.'/effective_roles', Persona::USER_MANAGER);
        self::assertProblemJson(404);
        $roles = $byRole($this->send('GET', '/api/admin/users/'.$super.'/effective_roles', Persona::SUPERADMIN)->toArray());
        self::assertSame(['ROLE_BACKEND_USER', 'ROLE_SUPERADMIN'], $roles['ROLE_ACCESS_PREVIEW']['includedIn']);
        $this->send('GET', $uri, Persona::USER_MANAGER_CHROOTED);
        self::assertProblemJson(404);
        $this->send('GET', $uri, Persona::EDITOR);
        self::assertProblemJson(404);
        $this->send('GET', '/api/admin/users/999999999/effective_roles', Persona::SUPERADMIN);
        self::assertProblemJson(404);
        // As /roles, even on its own account.
        $this->send('GET', '/api/admin/users/'.self::persona(Persona::EDITOR)->getId().'/effective_roles', Persona::EDITOR);
        self::assertProblemJson(403);
    }

    public function testGroupEffectiveRoles(): void
    {
        $group = $this->createGroup('writers', ['ROLE_ACCESS_TAGS', 'ROLE_BACKEND_USER']);
        $uri = '/api/admin/groups/'.$group.'/effective_roles';

        $result = $this->send('GET', $uri, Persona::ADMIN)->toArray();
        self::assertResponseIsSuccessful();
        self::assertSame([$group, true], [$result['id'], $result['complete']]);
        $roles = array_column($result['roles'], null, 'role');
        self::assertSame(['role' => 'ROLE_ACCESS_TAGS', 'direct' => true, 'groups' => [], 'includedIn' => []], $roles['ROLE_ACCESS_TAGS']);
        self::assertSame(['ROLE_BACKEND_USER'], $roles['ROLE_ACCESS_PREVIEW']['includedIn']);
        self::assertArrayNotHasKey('ROLE_DEFAULT', $roles);

        $this->send('GET', $uri, Persona::EDITOR);
        self::assertProblemJson(404);
        self::createClient()->request('GET', $uri, ['auth_bearer' => self::personaApiToken(Persona::ADMIN, administration: false)['secret']]);
        self::assertProblemJson(404);
        self::createClient()->request('GET', $uri);
        self::assertProblemJson(401);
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

    private function sendAs(string $method, string $uri, int $userId): ResponseInterface
    {
        $user = $this->em()->find(User::class, $userId);
        self::assertInstanceOf(User::class, $user);
        $secret = self::getContainer()->get(ApiTokenIssuer::class)->issue($user, 'users test', ApiTokenOrigin::CONSOLE, false)['secret'];
        $this->em()->clear();

        return self::createClient()->request($method, $uri, ['auth_bearer' => $secret]);
    }

    /**
     * @param list<string> $roles
     */
    private function createGroup(string $name, array $roles): int
    {
        $group = (new Group())->setName($this->token.' '.$name)->setRoles($roles);
        $this->em()->persist($group);
        $this->em()->flush();
        $this->groups[] = (int) $group->getId();

        return (int) $group->getId();
    }

    private function chroot(): Node
    {
        $chroot = $this->em()->getRepository(Node::class)->findOneBy(['nodeName' => PersonaStory::CHROOT_NODE_NAME]);
        self::assertInstanceOf(Node::class, $chroot);

        return $chroot;
    }

    /**
     * @param list<string> $roles
     * @param list<int>    $groups
     */
    private function createUser(string $name, array $roles = [], ?Node $chroot = null, array $groups = []): int
    {
        $em = $this->em();
        $user = new User();
        $user->setUsername($this->token.'-'.$name);
        $user->setEmail($user->getUsername().'@example.test');
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_BACKEND_USER', ...$roles]);
        $user->setChroot(null !== $chroot ? $em->find(Node::class, $chroot->getId()) : null);
        foreach ($groups as $id) {
            $group = $em->find(Group::class, $id);
            self::assertInstanceOf(Group::class, $group);
            $user->addGroup($group);
        }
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
