<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\TestHandler;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Realms (RealmManager): read and written as in the back-office. Persona::ADMIN holds ROLE_ACCESS_REALMS (not
 * ROLE_SUPERADMIN), Persona::EDITOR does not. The password is write-only.
 */
final class RealmsTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;

    protected static ?bool $alwaysBootKernel = true;

    /** Unique prefix of the realms of a test. */
    private string $token;

    #[\Override]
    protected function setUp(): void
    {
        $this->token = 'apirealm'.bin2hex(random_bytes(5));
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->connection()->executeStatement('DELETE FROM realms WHERE name LIKE ?', [$this->token.'%']);
        $this->connection()->executeStatement('DELETE FROM tags WHERE tag_name LIKE ?', [$this->token.'%']);

        parent::tearDown();
    }

    public function testRealmCrud(): void
    {
        // Values refused as by the back-office form.
        foreach ([
            [['type' => 'magic'], 'type'],
            [['type' => 'bearer_role', 'role' => 'ROLE_SUPERADMIN'], 'role'],
            [['type' => 'bearer_role', 'role' => 'ROLE_ACCESS_NODES', 'serializationGroup' => 'members'], 'serializationGroup'],
            [['type' => 'plain_password'], 'plainPassword'],
            [['type' => 'bearer_user'], 'users'],
        ] as [$body, $path]) {
            $this->send('POST', '/api/admin/realms', Persona::ADMIN, ['name' => $this->token.' bad', ...$body]);
            self::assertContains($path, array_column(self::assertProblemJson(422)['violations'], 'propertyPath'), $path);
        }
        $this->send('POST', '/api/admin/realms', Persona::ADMIN, ['name' => $this->token.' bad', 'type' => 'bearer_user', 'users' => [999999999]]);
        self::assertProblemJson(404);

        // A dry run creates nothing.
        $result = $this->send('POST', '/api/admin/realms?dryRun=1', Persona::ADMIN, ['name' => $this->token.' dry', 'type' => 'bearer_role', 'role' => 'ROLE_ACCESS_NODES'])->toArray();
        self::assertSame(['from' => null, 'to' => 'ROLE_ACCESS_NODES'], $result['changes']['realms/new/role']);
        self::assertSame(0, $this->storedRealms());

        $response = $this->send('POST', '/api/admin/realms', Persona::ADMIN, ['name' => ' '.$this->token.' Editors ', 'type' => 'bearer_role', 'role' => 'ROLE_ACCESS_NODES']);
        self::assertResponseStatusCodeSame(201);
        $realm = $response->toArray();
        self::assertSame($this->token.' Editors', $realm['name']);
        self::assertSame('bearer_role', $realm['type']);
        self::assertSame('none', $realm['behaviour']);
        self::assertSame('ROLE_ACCESS_NODES', $realm['role']);
        self::assertNull($realm['serializationGroup']);
        self::assertSame([], $realm['users']);
        self::assertFalse($realm['hasPassword']);
        $uri = '/api/admin/realms/'.$realm['id'];

        // A used name; listing filters.
        $this->send('POST', '/api/admin/realms', Persona::ADMIN, ['name' => $this->token.' Editors', 'type' => 'bearer_role', 'role' => 'ROLE_ACCESS_NODES']);
        self::assertSame(['name'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));
        self::assertSame([$realm['id']], array_column($this->get('/api/admin/realms?search='.$this->token.'&type=bearer_role')['hydra:member'], 'id'));
        self::assertSame(0, $this->get('/api/admin/realms?search='.$this->token.'&behaviour=deny')['hydra:totalItems']);
        self::assertContains(Realm::class, array_column($this->get('/api/admin/listings?itemsPerPage=100')['hydra:member'], 'key'));

        // Merge-patch with ETag.
        $etag = $this->etag($uri);
        $response = $this->send('PATCH', $uri, Persona::ADMIN, ['behaviour' => 'deny', 'unknown' => 1], ['If-Match' => $etag]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame('deny', $response->toArray()['behaviour']);
        self::assertSame($this->etag($uri), $response->getHeaders()['etag'][0] ?? null);
        $this->send('PATCH', $uri, Persona::ADMIN, ['behaviour' => 'none'], ['If-Match' => $etag]);
        self::assertProblemJson(412);
        $this->send('PATCH', $uri, Persona::ADMIN, ['name' => null]);
        self::assertSame(['name'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));
        $this->send('PATCH', $uri, Persona::ADMIN, ['users' => 'x']);
        self::assertSame(['users'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));

        // Without the realms role: 403 on collections, 404 on items.
        $this->send('POST', '/api/admin/realms', Persona::EDITOR, ['name' => $this->token.' denied', 'type' => 'bearer_role', 'role' => 'ROLE_ACCESS_NODES']);
        self::assertProblemJson(403);
        $this->send('PATCH', $uri, Persona::EDITOR, ['behaviour' => 'none']);
        self::assertProblemJson(404);
        $this->send('GET', '/api/admin/realms', Persona::EDITOR);
        self::assertProblemJson(403);

        // Read-only token: dry run only.
        $this->send('PATCH', $uri, Persona::ADMIN, ['behaviour' => 'none'], readOnly: true);
        self::assertProblemJson(403);
        $result = $this->send('PATCH', $uri.'?dryRun=1', Persona::ADMIN, ['behaviour' => 'none'], readOnly: true)->toArray();
        self::assertSame(['realms/'.$realm['id'].'/behaviour' => ['from' => 'deny', 'to' => 'none']], $result['changes']);

        // A superadmin sets the serialization group, which the realm manager then keeps.
        $response = $this->send('PATCH', $uri, Persona::SUPERADMIN, ['serializationGroup' => 'Members '.$realm['id']]);
        self::assertSame('members_'.$realm['id'], $response->toArray()['serializationGroup']);
        $response = $this->send('PATCH', $uri, Persona::ADMIN, ['behaviour' => 'hide_blocks']);
        self::assertResponseStatusCodeSame(200);
        self::assertSame('members_'.$realm['id'], $response->toArray()['serializationGroup']);

        // The history of the realm (RealmManager logs each write with it).
        self::assertArrayHasKey('hydra:totalItems', $this->get($uri.'/logs'));

        // Delete: the dry run warns about its nodes, then they leave it.
        $node = (int) $this->connection()->fetchOne('SELECT id FROM nodes ORDER BY id LIMIT 1');
        $this->connection()->insert('realms_nodes', ['node_id' => $node, 'realm_id' => $realm['id'], 'inheritance_type' => 'none']);
        $result = $this->send('DELETE', $uri.'?dryRun=1', Persona::ADMIN)->toArray();
        self::assertArrayHasKey('realms/'.$realm['id'].'/name', $result['changes']);
        self::assertCount(1, $result['warnings']);
        $this->send('DELETE', $uri, Persona::ADMIN);
        self::assertResponseStatusCodeSame(204);
        self::assertSame(0, $this->storedRealms());
        self::assertFalse($this->connection()->fetchOne('SELECT id FROM realms_nodes WHERE realm_id = ?', [$realm['id']]));
    }

    /**
     * A password is never answered: neither by the item, the collection, a dry run, a violation, the history nor the
     * logs; the ETag does not depend on it.
     */
    public function testPasswordNeverLeaks(): void
    {
        $password = 'Pwd'.bin2hex(random_bytes(12));
        $other = 'Oth'.bin2hex(random_bytes(12));

        $response = $this->send('POST', '/api/admin/realms', Persona::ADMIN, ['name' => $this->token.' private', 'plainPassword' => $password]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(1, $this->assertNoLeak($response, $password));
        $realm = $response->toArray();
        self::assertTrue($realm['hasPassword']);
        self::assertArrayNotHasKey('plainPassword', $realm);
        $uri = '/api/admin/realms/'.$realm['id'];
        self::assertTrue(password_verify($password, (string) $this->connection()->fetchOne('SELECT plain_password FROM realms WHERE id = ?', [$realm['id']])));

        $etag = $this->etag($uri);
        foreach ([$uri, '/api/admin/realms?search='.$this->token, $uri.'/logs'] as $read) {
            $this->assertNoLeak($this->send('GET', $read, Persona::ADMIN), $password);
            self::assertResponseIsSuccessful();
        }

        // A dry run reports a given password as a change without values, equal to the stored one or not.
        foreach ([$password, $other] as $value) {
            $response = $this->send('PATCH', $uri.'?dryRun=1', Persona::ADMIN, ['plainPassword' => $value]);
            $this->assertNoLeak($response, $value);
            self::assertSame(['realms/'.$realm['id'].'/plainPassword' => ['from' => null, 'to' => null]], $response->toArray()['changes']);
        }

        // A violation does not hold it.
        $this->assertNoLeak($this->send('PATCH', $uri, Persona::ADMIN, ['name' => $password.' !', 'plainPassword' => $password]), $password.' !');
        self::assertSame(['name'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));
        $this->send('PATCH', $uri, Persona::ADMIN, ['plainPassword' => ['a']]);
        self::assertSame(['plainPassword'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));

        // A new password: same answer, same ETag; null keeps it.
        $response = $this->send('PATCH', $uri, Persona::ADMIN, ['plainPassword' => $other], ['If-Match' => $etag]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(1, $this->assertNoLeak($response, $other));
        self::assertSame($etag, $response->getHeaders()['etag'][0] ?? null);
        $this->send('PATCH', $uri, Persona::ADMIN, ['plainPassword' => null]);
        self::assertResponseStatusCodeSame(200);
        self::assertTrue(password_verify($other, (string) $this->connection()->fetchOne('SELECT plain_password FROM realms WHERE id = ?', [$realm['id']])));
        $this->assertNoLeak($this->send('GET', $uri.'/logs', Persona::ADMIN), $other);
    }

    /**
     * ROLE_ACCESS_REALMS is an administration role by default (`roadiz_api.admin.administration_roles`): a token
     * without administration reads and writes no realm, even in a batch (rolled back), nor dry runs.
     */
    public function testTokenWithoutAdministrationIsRefused(): void
    {
        $realm = $this->send('POST', '/api/admin/realms', Persona::SUPERADMIN, ['name' => $this->token.' admin', 'plainPassword' => 'x'])->toArray();
        $secret = self::personaApiToken(Persona::SUPERADMIN, administration: false)['secret'];
        $request = function (string $method, string $uri, array $body = []) use ($secret): void {
            $options = ['auth_bearer' => $secret];
            if ('GET' !== $method && 'DELETE' !== $method) {
                $options['json'] = $body;
                $options['headers'] = ['Content-Type' => 'PATCH' === $method ? 'application/merge-patch+json' : 'application/ld+json'];
            }
            self::createClient()->request($method, $uri, $options);
        };

        $request('GET', '/api/admin/realms');
        self::assertProblemJson(403);
        foreach (['/api/admin/realms', '/api/admin/realms?dryRun=1'] as $uri) {
            $request('POST', $uri, ['name' => $this->token.' denied', 'plainPassword' => 'x']);
            self::assertProblemJson(403);
        }
        $request('GET', '/api/admin/realms/'.$realm['id']);
        self::assertProblemJson(404);
        $request('PATCH', '/api/admin/realms/'.$realm['id'], ['behaviour' => 'deny']);
        self::assertProblemJson(404);
        $request('DELETE', '/api/admin/realms/'.$realm['id']);
        self::assertProblemJson(404);

        // In a batch: the tag created first is rolled back.
        self::createClient()->request('POST', '/api/admin/batch', ['auth_bearer' => $secret, 'json' => ['operations' => [
            ['method' => 'POST', 'path' => '/api/admin/tags', 'body' => ['tagName' => $this->token.'tag']],
            ['method' => 'POST', 'path' => '/api/admin/realms', 'body' => ['name' => $this->token.' batch', 'plainPassword' => 'x']],
        ]]]);
        self::assertSame(1, self::assertProblemJson(403)['operationIndex'] ?? null);
        self::assertFalse($this->connection()->fetchOne('SELECT id FROM tags WHERE tag_name LIKE ?', [$this->token.'%']));
        self::assertSame(1, $this->storedRealms());
    }

    /**
     * Neither the response nor the log records of the last request hold the value.
     *
     * @return int the number of records logged with a realm
     */
    private function assertNoLeak(ResponseInterface $response, string $value): int
    {
        self::assertStringNotContainsString($value, $response->getContent(false));
        self::assertStringNotContainsString($value, json_encode($response->getHeaders(false), \JSON_THROW_ON_ERROR));
        $handler = static::getContainer()->get('monolog.handler.test');
        self::assertInstanceOf(TestHandler::class, $handler);
        $count = 0;
        foreach ($handler->getRecords() as $record) {
            self::assertStringNotContainsString($value, $record->message.json_encode(array_map(fn (mixed $item) => \is_object($item) ? $item::class : $item, $record->context)));
            if (($record->context['entity'] ?? null) instanceof Realm) {
                ++$count;
            }
        }

        return $count;
    }

    /**
     * @param array<string, mixed>  $body
     * @param array<string, string> $headers
     */
    private function send(string $method, string $uri, Persona $persona, array $body = [], array $headers = [], bool $readOnly = false): ResponseInterface
    {
        $options = ['auth_bearer' => self::personaApiToken($persona, $readOnly)['secret'], 'headers' => $headers];
        if ('DELETE' !== $method && 'GET' !== $method) {
            $options['json'] = $body;
            $options['headers']['Content-Type'] = 'PATCH' === $method ? 'application/merge-patch+json' : 'application/ld+json';
        }
        $response = self::createClient()->request($method, $uri, $options);
        $response->getContent(false);

        return $response;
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

    private function storedRealms(): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM realms WHERE name LIKE ?', [$this->token.'%']);
    }

    private function connection(): Connection
    {
        return static::getContainer()->get(EntityManagerInterface::class)->getConnection();
    }
}
