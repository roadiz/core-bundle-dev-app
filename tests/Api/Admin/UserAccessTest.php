<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use ApiPlatform\Symfony\Bundle\Test\Client;
use App\Story\Persona;
use App\Story\PersonaStory;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\TestHandler;
use Monolog\LogRecord;
use RZ\Roadiz\ApiBundle\Token\ApiTokenIssuer;
use RZ\Roadiz\ApiBundle\Token\ApiTokenOrigin;
use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * Roles, groups and chroot of users (UserGroupManager, UserManager) and user bulk actions: never more than the actor
 * holds, never leaving no active superadmin.
 */
final class UserAccessTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    private string $token;
    private int $maxLogId = 0;

    #[\Override]
    protected function setUp(): void
    {
        $this->token = 'api-usera-'.substr(md5(uniqid('', true)), 0, 10);
        $this->maxLogId = (int) $this->em()->getConnection()->fetchOne('SELECT COALESCE(MAX(id), 0) FROM log');
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        foreach ($em->getRepository(User::class)->findAll() as $user) {
            if (str_starts_with($user->getUsername(), $this->token)) {
                $em->remove($user);
            }
        }
        $em->flush();
        $em->getConnection()->executeStatement('DELETE FROM log WHERE id > ?', [$this->maxLogId]);

        parent::tearDown();
    }

    public function testRolesAreOnlyGivenWhenHeld(): void
    {
        $plain = $this->createUser('plain');
        $uri = '/api/admin/users/'.$plain;

        $client = self::createClient();
        $client->disableReboot();
        $item = $this->send('PUT', $uri.'/roles', Persona::USER_MANAGER, ['roles' => ['ROLE_BACKEND_USER', 'ROLE_ACCESS_GROUPS', 'ROLE_ACCESS_GROUPS']], client: $client)->toArray();
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['ROLE_BACKEND_USER', 'ROLE_ACCESS_GROUPS'], $item['roles']);
        // Logged by UserGroupManager, with the user as entity.
        $handler = self::getContainer()->get('monolog.handler.test');
        self::assertInstanceOf(TestHandler::class, $handler);
        self::assertNotEmpty(array_filter(
            $handler->getRecords(),
            fn (LogRecord $record) => str_contains($record->message, 'ROLE_ACCESS_GROUPS') && ($record->context['entity'] ?? null) instanceof User,
        ));

        // Not held by the manager, ROLE_SUPERADMIN, or unknown to the role hierarchy.
        foreach ([[Persona::USER_MANAGER, 'ROLE_ACCESS_SETTINGS'], [Persona::USER_MANAGER, 'ROLE_SUPERADMIN'], [Persona::ADMIN, 'ROLE_NOT_IN_THE_HIERARCHY']] as [$persona, $role]) {
            $this->send('PUT', $uri.'/roles', $persona, ['roles' => ['ROLE_BACKEND_USER', $role]]);
            self::assertContains('roles', array_column(self::assertProblemJson(422)['violations'], 'propertyPath'), $role);
        }
        $this->send('PUT', $uri.'/roles', Persona::ADMIN, ['roles' => [12]]);
        self::assertProblemJson(422);

        // Dry run, then If-Match.
        $result = $this->send('PUT', $uri.'/roles?dryRun=1', Persona::ADMIN, ['roles' => ['ROLE_BACKEND_USER']])->toArray();
        self::assertSame(['from' => ['ROLE_BACKEND_USER', 'ROLE_ACCESS_GROUPS'], 'to' => ['ROLE_BACKEND_USER']], $result['changes']['users/'.$plain.'/roles']);
        $etag = $this->etag($uri);
        $response = $this->send('PUT', $uri.'/roles', Persona::ADMIN, ['roles' => ['ROLE_BACKEND_USER']], ['If-Match' => $etag]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame($this->etag($uri), $response->getHeaders()['etag'][0] ?? null);
        $this->send('PUT', $uri.'/roles', Persona::ADMIN, ['roles' => ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES']], ['If-Match' => $etag]);
        self::assertProblemJson(412);

        // A superadmin is not viewable to an administrator; its own roles need a superadmin.
        $this->send('PUT', '/api/admin/users/'.self::persona(Persona::SUPERADMIN)->getId().'/roles', Persona::ADMIN, ['roles' => []]);
        self::assertProblemJson(404);
        $this->send('PUT', '/api/admin/users/'.self::persona(Persona::ADMIN)->getId().'/roles', Persona::ADMIN, ['roles' => ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES']]);
        self::assertProblemJson(403);
        // A user holding roles the manager lacks is viewable, not editable.
        $this->send('PUT', '/api/admin/users/'.self::persona(Persona::ADMIN)->getId().'/roles', Persona::USER_MANAGER, ['roles' => ['ROLE_BACKEND_USER']]);
        self::assertProblemJson(403);
    }

    /**
     * Roles are reloaded at each request: a role taken away applies to the next request, the token is kept.
     */
    public function testRoleLossAppliesToTheNextRequest(): void
    {
        $id = $this->createUser('loses');
        $client = self::createClient();
        $client->disableReboot();
        $this->send('PUT', '/api/admin/users/'.$id.'/roles', Persona::ADMIN, ['roles' => ['ROLE_BACKEND_USER', 'ROLE_ACCESS_USERS']], client: $client);
        self::assertResponseStatusCodeSame(200);
        $secret = $this->issueToken($id);

        $this->send('GET', '/api/admin/users', $secret, client: $client);
        self::assertResponseStatusCodeSame(200);
        $this->send('PUT', '/api/admin/users/'.$id.'/roles', Persona::ADMIN, ['roles' => ['ROLE_BACKEND_USER']], client: $client);
        self::assertResponseStatusCodeSame(200);
        $this->send('GET', '/api/admin/users', $secret, client: $client);
        self::assertProblemJson(403);
        $this->send('GET', '/api/admin/me', $secret, client: $client);
        self::assertResponseStatusCodeSame(200);
    }

    public function testGroupsAreOnlyAssignedWhenReachable(): void
    {
        $plain = $this->createUser('plain');
        $uri = '/api/admin/users/'.$plain.'/groups';
        $managers = $this->group('user_manager');

        $item = $this->send('PUT', $uri, Persona::USER_MANAGER, ['groups' => [$managers, $managers]])->toArray();
        self::assertResponseStatusCodeSame(200);
        self::assertSame([['id' => $managers, 'name' => 'Persona user_manager']], $item['groups']);
        // The `group` filter of the listing.
        $listed = $this->send('GET', '/api/admin/users?search='.$this->token.'&group='.$managers, Persona::ADMIN)->toArray();
        self::assertSame([$plain], array_column($listed['hydra:member'], 'id'));
        self::assertSame(0, $this->send('GET', '/api/admin/users?search='.$this->token.'&group='.$this->group('editor'), Persona::ADMIN)->toArray()['hydra:totalItems']);

        // A group reaching roles the manager lacks is neither given nor taken away.
        $this->send('PUT', $uri, Persona::USER_MANAGER, ['groups' => [$managers, $this->group('editor')]]);
        self::assertProblemJson(403);
        $this->send('PUT', $uri, Persona::ADMIN, ['groups' => [$this->group('admin')]]);
        self::assertResponseStatusCodeSame(200);
        $this->send('PUT', $uri, Persona::USER_MANAGER, ['groups' => []]);
        self::assertProblemJson(403);

        $this->send('PUT', $uri, Persona::ADMIN, ['groups' => [999999999]]);
        self::assertProblemJson(404);
        $this->send('PUT', $uri, Persona::ADMIN, ['groups' => ['x']]);
        self::assertProblemJson(422);
        $this->send('PUT', $uri.'?dryRun=1', Persona::ADMIN, ['groups' => []]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([$this->group('admin')], array_column($this->send('GET', '/api/admin/users/'.$plain, Persona::ADMIN)->toArray()['groups'], 'id'));
    }

    public function testChrootIsSuperAdminOnlyAndNeverWider(): void
    {
        $plain = $this->createUser('plain');
        $uri = '/api/admin/users/'.$plain.'/chroot';
        $chroot = $this->em()->getRepository(Node::class)->findOneBy(['nodeName' => PersonaStory::CHROOT_NODE_NAME]);
        self::assertInstanceOf(Node::class, $chroot);
        $outside = (int) $chroot->getParent()?->getId();
        self::assertGreaterThan(0, $outside);

        foreach ([Persona::USER_MANAGER, Persona::ADMIN] as $persona) {
            $this->send('PUT', $uri, $persona, ['chroot' => $chroot->getId()]);
            self::assertProblemJson(403);
        }
        $item = $this->send('PUT', $uri, Persona::SUPERADMIN, ['chroot' => $outside])->toArray();
        self::assertResponseStatusCodeSame(200);
        self::assertSame($outside, $item['chroot']['id'] ?? null);
        // A missing or misspelt key never clears the chroot.
        foreach ([[], ['node' => $chroot->getId()]] as $body) {
            $this->send('PUT', $uri, Persona::SUPERADMIN, $body);
            self::assertProblemJson(400);
            self::assertSame($outside, $this->send('GET', '/api/admin/users/'.$plain, Persona::SUPERADMIN)->toArray()['chroot']['id'] ?? null);
        }
        self::assertNull($this->send('PUT', $uri, Persona::SUPERADMIN, ['chroot' => null])->toArray()['chroot']);
        $this->send('PUT', $uri, Persona::SUPERADMIN, ['chroot' => 999999999]);
        self::assertProblemJson(404);

        // A chrooted superadmin chooses its chroot or a descendant, and never removes a chroot.
        $chrooted = $this->createUser('chrooted', ['ROLE_BACKEND_USER', 'ROLE_SUPERADMIN'], $chroot);
        $secret = $this->issueToken($chrooted);
        $this->send('PUT', $uri, $secret, ['chroot' => $outside]);
        self::assertProblemJson(404);
        self::assertSame(PersonaStory::CHROOT_NODE_NAME, $this->send('PUT', $uri, $secret, ['chroot' => $chroot->getId()])->toArray()['chroot']['nodeName'] ?? null);
        $this->send('PUT', $uri.'?dryRun=1', $secret, ['chroot' => null]);
        self::assertSame(['chroot'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));
        $this->send('PUT', $uri, $secret, ['chroot' => null]);
        self::assertProblemJson(422);
    }

    public function testBulkActions(): void
    {
        $a = $this->createUser('a');
        $b = $this->createUser('b');
        $admin = (int) self::persona(Persona::ADMIN)->getId();

        $result = $this->send('POST', '/api/admin/users/bulk/disable?dryRun=1', Persona::ADMIN, ['ids' => [$a, $b]])->toArray();
        self::assertSame([true, 2, 2], [$result['dryRun'], $result['matched'], $result['accepted']]);
        self::assertSame(['from' => true, 'to' => false], $result['changes']['users/'.$a.'/enabled']);
        self::assertSame(2, $this->countEnabled([$a, $b]));

        $result = $this->send('POST', '/api/admin/users/bulk/disable', Persona::ADMIN, ['ids' => [$a, $b]])->toArray();
        self::assertSame([false, 2], [$result['dryRun'], $result['accepted']]);
        self::assertSame(0, $this->countEnabled([$a, $b]));
        $result = $this->send('POST', '/api/admin/users/bulk/enable', Persona::ADMIN, ['filters' => ['search' => $this->token, 'enabled' => false]])->toArray();
        self::assertSame([2, 2], [$result['matched'], $result['accepted']]);
        self::assertSame(2, $this->countEnabled([$a, $b]));

        // Read-only tokens only dry run; tokens without administration are refused.
        $this->send('POST', '/api/admin/users/bulk/disable', Persona::ADMIN, ['ids' => [$a]], readOnly: true);
        self::assertProblemJson(403);
        $this->send('POST', '/api/admin/users/bulk/disable?dryRun=1', Persona::ADMIN, ['ids' => [$a]], readOnly: true);
        self::assertResponseStatusCodeSame(200);
        $noAdministration = self::personaApiToken(Persona::ADMIN, administration: false)['secret'];
        foreach (['', '?dryRun=1'] as $query) {
            $this->send('POST', '/api/admin/users/bulk/disable'.$query, $noAdministration, ['ids' => [$a]]);
            self::assertProblemJson(403);
        }

        // Deleting needs ROLE_ACCESS_USERS_DELETE; its own account and unreadable users are refused, the latter
        // without their id.
        self::assertSame(0, $this->send('POST', '/api/admin/users/bulk/delete', Persona::USER_MANAGER, ['ids' => [$a]])->toArray()['accepted']);
        $result = $this->send('POST', '/api/admin/users/bulk/delete', Persona::ADMIN, ['ids' => [$a, $admin, (int) self::persona(Persona::SUPERADMIN)->getId(), 999999999]])->toArray();
        self::assertSame([4, 1, 3, [$admin]], [$result['matched'], $result['accepted'], $result['refused'], $result['refusedIds']]);
        self::assertSame(1, $this->countEnabled([$a, $b]));
    }

    /**
     * Two active superadmins: each may lose its role or account alone, never both.
     */
    public function testLastActiveSuperAdminIsKept(): void
    {
        $first = $this->createUser('sa1', ['ROLE_BACKEND_USER', 'ROLE_SUPERADMIN']);
        $second = $this->createUser('sa2', ['ROLE_BACKEND_USER', 'ROLE_SUPERADMIN']);
        $secret = $this->issueToken($first);
        $locked = $this->lockOtherSuperAdmins([$first, $second]);
        try {
            // Each one alone may be disabled, not both: refused as a whole, dry run included.
            self::assertSame(1, $this->send('POST', '/api/admin/users/bulk/disable?dryRun=1', $secret, ['ids' => [$second]])->toArray()['accepted']);
            foreach (['?dryRun=1', ''] as $query) {
                $this->send('POST', '/api/admin/users/bulk/disable'.$query, $secret, ['ids' => [$first, $second]]);
                self::assertSame(['ids'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'), $query);
            }
            self::assertSame(2, $this->countEnabled([$first, $second]));
            // Its own account is refused, the other superadmin is deleted (dry run): one active superadmin is left.
            $result = $this->send('POST', '/api/admin/users/bulk/delete?dryRun=1', $secret, ['ids' => [$first, $second]])->toArray();
            self::assertSame([1, [$first]], [$result['accepted'], $result['refusedIds']]);

            $this->send('PUT', '/api/admin/users/'.$second.'/roles', $secret, ['roles' => ['ROLE_BACKEND_USER']]);
            self::assertResponseStatusCodeSame(200);
            $this->send('PUT', '/api/admin/users/'.$first.'/roles', $secret, ['roles' => ['ROLE_BACKEND_USER']]);
            self::assertProblemJson(422);
        } finally {
            $this->em()->getConnection()->executeStatement('UPDATE users SET locked = 0 WHERE id IN (?)', [$locked], [ArrayParameterType::INTEGER]);
        }
    }

    public function testTokenWithoutAdministrationChangesNoAccess(): void
    {
        $plain = $this->createUser('plain');
        $admin = (int) self::persona(Persona::ADMIN)->getId();
        $secret = self::personaApiToken(Persona::ADMIN, administration: false)['secret'];

        foreach (['roles' => ['ROLE_BACKEND_USER'], 'groups' => [], 'chroot' => null] as $property => $value) {
            $this->send('PUT', '/api/admin/users/'.$admin.'/'.$property, $secret, [$property => $value]);
            self::assertProblemJson(403);
            $this->send('PUT', '/api/admin/users/'.$plain.'/'.$property, $secret, [$property => $value]);
            self::assertProblemJson(404);
        }
    }

    public function testBatchIsAllOrNothing(): void
    {
        $plain = $this->createUser('plain');
        $this->send('POST', '/api/admin/batch', Persona::ADMIN, ['operations' => [
            ['method' => 'PUT', 'path' => '/api/admin/users/'.$plain.'/roles', 'body' => ['roles' => ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES']]],
            ['method' => 'PUT', 'path' => '/api/admin/users/'.$plain.'/groups', 'body' => ['groups' => [999999999]]],
        ]]);
        self::assertSame(1, self::assertProblemJson(404)['operationIndex'] ?? null);
        self::assertSame(['ROLE_BACKEND_USER'], $this->send('GET', '/api/admin/users/'.$plain, Persona::ADMIN)->toArray()['roles']);
    }

    /**
     * @param Persona|string        $persona a persona, or a personal token secret
     * @param array<string, mixed>  $body
     * @param array<string, string> $headers
     */
    private function send(string $method, string $uri, Persona|string $persona, array $body = [], array $headers = [], bool $readOnly = false, ?Client $client = null): ResponseInterface
    {
        $this->em()->clear();
        $options = [
            'auth_bearer' => $persona instanceof Persona ? self::personaApiToken($persona, $readOnly)['secret'] : $persona,
            'headers' => ['Accept' => 'application/ld+json', ...$headers],
        ];
        if (!\in_array($method, ['GET', 'DELETE'], true)) {
            $options['body'] = json_encode((object) $body, \JSON_THROW_ON_ERROR);
            $options['headers']['Content-Type'] = 'application/ld+json';
        }

        return ($client ?? self::createClient())->request($method, $uri, $options);
    }

    private function issueToken(int $id): string
    {
        $this->em()->clear();
        $user = $this->em()->find(User::class, $id);
        self::assertInstanceOf(User::class, $user);

        return static::getContainer()->get(ApiTokenIssuer::class)->issue($user, 'user access test', ApiTokenOrigin::CONSOLE)['secret'];
    }

    private function etag(string $uri): string
    {
        $response = $this->send('GET', $uri, Persona::ADMIN);
        self::assertResponseIsSuccessful();

        return $response->getHeaders()['etag'][0] ?? '';
    }

    private function group(string $persona): int
    {
        $group = $this->em()->getRepository(Group::class)->findOneBy(['name' => 'Persona '.$persona]);
        self::assertInstanceOf(Group::class, $group);

        return (int) $group->getId();
    }

    /**
     * @param list<int> $ids
     */
    private function countEnabled(array $ids): int
    {
        return (int) $this->em()->getConnection()->executeQuery('SELECT COUNT(*) FROM users WHERE enabled = 1 AND id IN (?)', [$ids], [ArrayParameterType::INTEGER])->fetchOne();
    }

    /**
     * Locks every other active superadmin (unlocked by the caller).
     *
     * @param list<int> $kept
     *
     * @return list<int> the locked users
     */
    private function lockOtherSuperAdmins(array $kept): array
    {
        $this->em()->clear();
        $ids = [];
        foreach ($this->em()->getRepository(User::class)->findAll() as $user) {
            if (!$user->isLocked() && !\in_array($user->getId(), $kept, true) && \in_array('ROLE_SUPERADMIN', $user->getRoles(), true)) {
                $ids[] = (int) $user->getId();
            }
        }
        $this->em()->getConnection()->executeStatement('UPDATE users SET locked = 1 WHERE id IN (?)', [[0, ...$ids]], [ArrayParameterType::INTEGER]);

        return [0, ...$ids];
    }

    /**
     * @param list<string> $roles
     */
    private function createUser(string $name, array $roles = ['ROLE_BACKEND_USER'], ?Node $chroot = null): int
    {
        $em = $this->em();
        $user = new User();
        $user->setUsername($this->token.'-'.$name);
        $user->setEmail($user->getUsername().'@example.test');
        $user->setPassword('not-used');
        $user->setUserRoles($roles);
        $user->setChroot(null !== $chroot ? $em->getReference(Node::class, $chroot->getId()) : null);
        $em->persist($user);
        $em->flush();

        return (int) $user->getId();
    }

    private function em(): EntityManagerInterface
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }
}
