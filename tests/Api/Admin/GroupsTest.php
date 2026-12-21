<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * User groups (UserGroupManager): read, written, given roles and members, imported and exported as in the
 * back-office. Persona::ADMIN holds every ROLE_ACCESS_* role, Persona::USER_MANAGER only ROLE_ACCESS_USERS and
 * ROLE_ACCESS_GROUPS, Persona::EDITOR neither.
 */
final class GroupsTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    /** Unique prefix of the groups of a test. */
    private string $token;

    #[\Override]
    protected function setUp(): void
    {
        $this->token = 'apigr'.substr(md5(uniqid('', true)), 0, 10);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $connection = $this->connection();
        $ids = 'SELECT id FROM usergroups WHERE name LIKE ?';
        $connection->executeStatement('DELETE FROM users_groups WHERE group_id IN (SELECT id FROM ('.$ids.') AS g)', [$this->token.'%']);
        $connection->executeStatement('DELETE FROM usergroups WHERE name LIKE ?', [$this->token.'%']);

        parent::tearDown();
    }

    public function testGroupCrud(): void
    {
        // A used or blank name; dry run creates nothing.
        $response = $this->send('POST', '/api/admin/groups', Persona::ADMIN, ['name' => $this->token.' Editors']);
        self::assertResponseStatusCodeSame(201);
        $group = $response->toArray();
        self::assertSame($this->token.' Editors', $group['name']);
        self::assertSame([], $group['roles']);
        self::assertSame(0, $group['userCount']);
        $uri = '/api/admin/groups/'.$group['id'];
        $this->send('POST', '/api/admin/groups', Persona::ADMIN, ['name' => $this->token.' Editors']);
        self::assertSame(['name'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));
        $this->send('POST', '/api/admin/groups', Persona::ADMIN, ['name' => '']);
        self::assertProblemJson(422);
        $result = $this->send('POST', '/api/admin/groups?dryRun=1', Persona::ADMIN, ['name' => $this->token.' Dry'])->toArray();
        self::assertSame($this->token.' Dry', $result['changes']['groups/new/name']['to']);
        self::assertFalse($this->connection()->fetchOne('SELECT id FROM usergroups WHERE name = ?', [$this->token.' Dry']));

        // Listing and listing catalogue.
        $list = $this->get('/api/admin/groups?search='.$this->token);
        self::assertSame([$group['id']], array_column($list['hydra:member'], 'id'));
        $listings = array_column($this->get('/api/admin/listings?itemsPerPage=100')['hydra:member'], 'operation', 'label');
        self::assertArrayHasKey('Groups', $listings);
        self::assertSame('group_members', $listings['Group members'] ?? null);

        // Merge-patch with ETag; an unknown key ignored.
        $etag = $this->etag($uri);
        $response = $this->send('PATCH', $uri, Persona::ADMIN, ['name' => $this->token.' Writers', 'roles' => ['ROLE_SUPERADMIN']], ['If-Match' => $etag]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame($this->token.' Writers', $response->toArray()['name']);
        self::assertSame([], $response->toArray()['roles']);
        self::assertSame($this->etag($uri), $response->getHeaders()['etag'][0] ?? null);
        $this->send('PATCH', $uri, Persona::ADMIN, ['name' => $this->token.' Stale'], ['If-Match' => $etag]);
        self::assertProblemJson(412);
        $this->send('PATCH', $uri, Persona::ADMIN, ['name' => null]);
        self::assertSame(['name'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));

        // Without the groups role: 403 on collections, 404 on items.
        $this->send('POST', '/api/admin/groups', Persona::EDITOR, ['name' => $this->token.' Denied']);
        self::assertProblemJson(403);
        $this->send('PATCH', $uri, Persona::EDITOR, ['name' => $this->token.' Denied']);
        self::assertProblemJson(404);
        self::createClient()->request('GET', '/api/admin/groups', ['auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret']]);
        self::assertProblemJson(403);

        // Read-only token: dry run only.
        $this->send('PATCH', $uri, Persona::ADMIN, ['name' => $this->token.' Read'], readOnly: true);
        self::assertProblemJson(403);
        $result = $this->send('PATCH', $uri.'?dryRun=1', Persona::ADMIN, ['name' => $this->token.' Read'], readOnly: true)->toArray();
        self::assertSame(['groups/'.$group['id'].'/name' => ['from' => $this->token.' Writers', 'to' => $this->token.' Read']], $result['changes']);

        // The history of the group (UserGroupManager logs each write with it).
        self::assertArrayHasKey('hydra:totalItems', $this->get($uri.'/logs'));

        // Export: every group, as the back-office file.
        $response = self::createClient()->request('GET', '/api/admin/groups/export', ['auth_bearer' => self::personaApiToken(Persona::ADMIN)['secret']]);
        self::assertResponseStatusCodeSame(200);
        self::assertStringContainsString('attachment', $response->getHeaders()['content-disposition'][0] ?? '');
        self::assertContains(['name' => $this->token.' Writers', 'roles' => []], $response->toArray());
        // Export of one group, in the same format; 404 when the group is not readable.
        $response = self::createClient()->request('GET', $uri.'/export', ['auth_bearer' => self::personaApiToken(Persona::ADMIN)['secret']]);
        self::assertResponseStatusCodeSame(200);
        self::assertStringContainsString('attachment; filename=group_'.$group['id'].'_', $response->getHeaders()['content-disposition'][0] ?? '');
        self::assertSame([['name' => $this->token.' Writers', 'roles' => []]], $response->toArray());
        self::createClient()->request('GET', $uri.'/export', ['auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret']]);
        self::assertProblemJson(404);
        self::createClient()->request('GET', '/api/admin/groups/'.\PHP_INT_MAX.'/export', ['auth_bearer' => self::personaApiToken(Persona::ADMIN)['secret']]);
        self::assertProblemJson(404);

        // Delete: dry run, then the group is gone.
        $result = $this->send('DELETE', $uri.'?dryRun=1', Persona::ADMIN)->toArray();
        self::assertArrayHasKey('groups/'.$group['id'].'/name', $result['changes']);
        $this->send('DELETE', $uri, Persona::ADMIN);
        self::assertResponseStatusCodeSame(204);
        self::assertFalse($this->connection()->fetchOne('SELECT id FROM usergroups WHERE id = ?', [$group['id']]));
    }

    public function testRolesAreNeverEscalated(): void
    {
        $group = $this->send('POST', '/api/admin/groups', Persona::USER_MANAGER, ['name' => $this->token.' Managed'])->toArray();
        $uri = '/api/admin/groups/'.$group['id'].'/roles';

        // A role the user does not hold, or unknown to the role hierarchy: 422, nothing saved.
        $this->send('PUT', $uri, Persona::USER_MANAGER, ['roles' => ['ROLE_ACCESS_USERS', 'ROLE_ACCESS_SETTINGS']]);
        $violations = self::assertProblemJson(422)['violations'];
        self::assertSame(['roles'], array_column($violations, 'propertyPath'));
        self::assertStringContainsString('ROLE_ACCESS_SETTINGS', $violations[0]['message']);
        $this->send('PUT', $uri, Persona::SUPERADMIN, ['roles' => ['ROLE_UNKNOWN_TO_HIERARCHY']]);
        self::assertSame(['roles'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));
        self::assertSame('[]', $this->connection()->fetchOne('SELECT group_roles FROM usergroups WHERE id = ?', [$group['id']]));
        $this->send('PUT', $uri, Persona::SUPERADMIN, ['roles' => ['ROLE_ACCESS_USERS', null, ['ROLE_X']]]);
        self::assertSame(['roles[1]'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));

        // Held roles; dry run, stale ETag, then the roles are replaced.
        $result = $this->send('PUT', $uri.'?dryRun=1', Persona::USER_MANAGER, ['roles' => ['ROLE_ACCESS_USERS']])->toArray();
        self::assertSame(['from' => [], 'to' => ['ROLE_ACCESS_USERS']], $result['changes']['groups/'.$group['id'].'/roles']);
        $etag = $this->etag('/api/admin/groups/'.$group['id']);
        $response = $this->send('PUT', $uri, Persona::USER_MANAGER, ['roles' => ['ROLE_ACCESS_USERS', 'ROLE_ACCESS_USERS']], ['If-Match' => $etag]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['ROLE_ACCESS_USERS'], $response->toArray()['roles']);
        $this->send('PUT', $uri, Persona::USER_MANAGER, ['roles' => []], ['If-Match' => $etag]);
        self::assertProblemJson(412);

        // A group reaching roles the user lacks: renaming, changing its roles, its members or deleting it is refused.
        $this->send('PUT', $uri, Persona::ADMIN, ['roles' => ['ROLE_ACCESS_USERS', 'ROLE_ACCESS_SETTINGS']]);
        self::assertResponseStatusCodeSame(200);
        $this->send('PUT', $uri, Persona::USER_MANAGER, ['roles' => ['ROLE_ACCESS_USERS']]);
        self::assertProblemJson(403);
        $this->send('PATCH', '/api/admin/groups/'.$group['id'], Persona::USER_MANAGER, ['name' => $this->token.' Renamed']);
        self::assertProblemJson(403);
        self::createClient()->request('GET', '/api/admin/groups/'.$group['id'].'/users', ['auth_bearer' => self::personaApiToken(Persona::USER_MANAGER)['secret']]);
        self::assertProblemJson(403);
        $this->send('DELETE', '/api/admin/groups/'.$group['id'], Persona::USER_MANAGER);
        self::assertProblemJson(403);
        // Still readable, as in the back-office list.
        self::createClient()->request('GET', '/api/admin/groups/'.$group['id'], ['auth_bearer' => self::personaApiToken(Persona::USER_MANAGER)['secret']]);
        self::assertResponseStatusCodeSame(200);
    }

    public function testMembers(): void
    {
        $group = $this->send('POST', '/api/admin/groups', Persona::ADMIN, ['name' => $this->token.' Members'])->toArray();
        $this->send('PUT', '/api/admin/groups/'.$group['id'].'/roles', Persona::ADMIN, ['roles' => ['ROLE_ACCESS_NODES']]);
        self::assertResponseStatusCodeSame(200);
        $uri = '/api/admin/groups/'.$group['id'].'/users/';
        $editor = (int) self::persona(Persona::EDITOR)->getId();

        // Dry run, then the member is added, with the ETag of the group.
        $result = $this->send('POST', $uri.$editor.'?dryRun=1', Persona::ADMIN)->toArray();
        self::assertArrayHasKey('users/'.$editor.'/groups', $result['changes']);
        self::assertSame(0, $this->memberCount($group['id']));
        $etag = $this->etag('/api/admin/groups/'.$group['id']);
        $response = $this->send('POST', $uri.$editor, Persona::ADMIN, headers: ['If-Match' => $etag]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(1, $response->toArray()['userCount']);
        $this->send('DELETE', $uri.$editor, Persona::ADMIN, headers: ['If-Match' => $etag]);
        self::assertProblemJson(412);

        // Members, by username, with the IRI of their account.
        $members = $this->get('/api/admin/groups/'.$group['id'].'/users')['hydra:member'];
        self::assertSame([['id' => $editor, 'username' => Persona::EDITOR->username(), 'user' => '/api/admin/users/'.$editor]], array_map(
            fn (array $member) => array_intersect_key($member, ['id' => true, 'username' => true, 'user' => true]),
            $members,
        ));

        // An unknown user, a superadmin (out of reach of an admin), a group out of reach.
        $this->send('POST', $uri.'999999999', Persona::ADMIN);
        self::assertProblemJson(404);
        $this->send('POST', $uri.self::persona(Persona::SUPERADMIN)->getId(), Persona::ADMIN);
        self::assertProblemJson(403);
        $this->send('POST', '/api/admin/groups/999999999/users/'.$editor, Persona::ADMIN);
        self::assertProblemJson(404);
        $this->send('POST', $uri.self::persona(Persona::BACKEND_MINIMAL)->getId(), Persona::EDITOR);
        self::assertProblemJson(404);

        // Read-only token: dry run only.
        $this->send('DELETE', $uri.$editor, Persona::ADMIN, readOnly: true);
        self::assertProblemJson(403);
        $this->send('DELETE', $uri.$editor.'?dryRun=1', Persona::ADMIN, readOnly: true);
        self::assertResponseStatusCodeSame(200);

        $this->send('DELETE', $uri.$editor, Persona::ADMIN);
        self::assertResponseStatusCodeSame(204);
        self::assertSame(0, $this->memberCount($group['id']));
    }

    public function testImport(): void
    {
        $entries = [['name' => $this->token.' Imported', 'roles' => ['ROLE_ACCESS_NODES']]];

        $result = $this->send('POST', '/api/admin/groups/import?dryRun=1', Persona::ADMIN, ['groups' => $entries])->toArray();
        self::assertSame(['ROLE_ACCESS_NODES'], $result['changes']['groups/new-0/roles']['to']);
        self::assertFalse($this->connection()->fetchOne('SELECT id FROM usergroups WHERE name = ?', [$this->token.' Imported']));

        // A role the user does not hold: nothing saved.
        $this->send('POST', '/api/admin/groups/import', Persona::USER_MANAGER, ['groups' => $entries]);
        self::assertProblemJson(422);
        $this->send('POST', '/api/admin/groups/import', Persona::ADMIN, ['groups' => [['roles' => []]]]);
        self::assertSame(['[0][name]'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));

        $response = $this->send('POST', '/api/admin/groups/import', Persona::ADMIN, ['groups' => $entries]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([$this->token.' Imported'], array_column($response->toArray()['groups'], 'name'));
        self::assertSame(['ROLE_ACCESS_NODES'], $response->toArray()['groups'][0]['roles']);
    }

    /**
     * Tokens without administration are never granted ROLE_ACCESS_GROUPS (roadiz_api.admin.administration_roles).
     */
    public function testTokenWithoutAdministrationIsRefused(): void
    {
        $group = $this->send('POST', '/api/admin/groups', Persona::SUPERADMIN, ['name' => $this->token.' NoAdmin'])->toArray();
        $secret = self::personaApiToken(Persona::SUPERADMIN, administration: false)['secret'];
        $client = self::createClient();

        $client->request('GET', '/api/admin/groups', ['auth_bearer' => $secret]);
        self::assertProblemJson(403);
        $client->request('GET', '/api/admin/groups/export', ['auth_bearer' => $secret]);
        self::assertProblemJson(403);
        $client->request('GET', '/api/admin/groups/'.$group['id'].'/export', ['auth_bearer' => $secret]);
        self::assertProblemJson(404);
        $client->request('POST', '/api/admin/groups', ['auth_bearer' => $secret, 'json' => ['name' => $this->token.' Denied']]);
        self::assertProblemJson(403);
        $client->request('PUT', '/api/admin/groups/'.$group['id'].'/roles', ['auth_bearer' => $secret, 'json' => ['roles' => []]]);
        self::assertProblemJson(404);
    }

    /**
     * A group created and given roles in one batch, all or nothing.
     */
    public function testBatch(): void
    {
        $response = self::createClient()->request('POST', '/api/admin/batch', [
            'auth_bearer' => self::personaApiToken(Persona::ADMIN)['secret'],
            'headers' => ['Accept' => 'application/json'],
            'json' => ['operations' => [
                ['method' => 'POST', 'path' => '/api/admin/groups', 'body' => ['name' => $this->token.' Batch']],
                ['method' => 'PUT', 'path' => '/api/admin/groups/{{0.id}}/roles', 'body' => ['roles' => ['ROLE_ACCESS_NODES']]],
            ]],
        ]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([201, 200], array_column($response->toArray()['results'], 'status'));
        self::assertSame(['ROLE_ACCESS_NODES'], $response->toArray()['results'][1]['body']['roles']);
    }

    /**
     * @param array<string, mixed>  $body
     * @param array<string, string> $headers
     */
    private function send(string $method, string $uri, Persona $persona, array $body = [], array $headers = [], bool $readOnly = false): ResponseInterface
    {
        $options = ['auth_bearer' => self::personaApiToken($persona, $readOnly)['secret'], 'headers' => $headers];
        if ('DELETE' !== $method && !str_contains($uri, '/users/')) {
            $options['json'] = $body;
            $options['headers']['Content-Type'] = 'PATCH' === $method ? 'application/merge-patch+json' : 'application/ld+json';
        }

        return self::createClient()->request($method, $uri, $options);
    }

    /**
     * @return array<string, mixed>
     */
    private function get(string $uri): array
    {
        $response = self::createClient()->request('GET', $uri, ['auth_bearer' => self::personaApiToken(Persona::ADMIN)['secret']]);
        self::assertResponseStatusCodeSame(200);

        return $response->toArray();
    }

    private function etag(string $uri): string
    {
        $response = self::createClient()->request('GET', $uri, ['auth_bearer' => self::personaApiToken(Persona::ADMIN)['secret']]);
        self::assertResponseStatusCodeSame(200);

        return $response->getHeaders()['etag'][0] ?? '';
    }

    private function memberCount(int $group): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM users_groups WHERE group_id = ?', [$group]);
    }

    private function connection(): Connection
    {
        return static::getContainer()->get(EntityManagerInterface::class)->getConnection();
    }
}
