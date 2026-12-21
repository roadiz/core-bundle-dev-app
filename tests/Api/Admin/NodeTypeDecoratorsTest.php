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
 * Node-type decorators (NodeTypeDecoratorManager): read and written as in the back-office. Persona::ADMIN holds
 * ROLE_ACCESS_NODETYPES, Persona::EDITOR does not.
 */
final class NodeTypeDecoratorsTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    private int $maxId = 0;

    #[\Override]
    protected function setUp(): void
    {
        $this->maxId = (int) $this->connection()->fetchOne('SELECT COALESCE(MAX(id), 0) FROM node_type_decorators');
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->connection()->executeStatement('DELETE FROM node_type_decorators WHERE id > ?', [$this->maxId]);

        parent::tearDown();
    }

    public function testDecoratorCrud(): void
    {
        // An invalid path, a property not fitting the path, a value not matching the property, an unknown property.
        $this->send('POST', '/api/admin/node_type_decorators', Persona::ADMIN, ['path' => 'NotANodeType.', 'property' => 'color']);
        self::assertSame(['path'], $this->violations());
        $this->send('POST', '/api/admin/node_type_decorators', Persona::ADMIN, ['path' => 'Page.content', 'property' => 'color']);
        self::assertSame(['property'], $this->violations());
        $this->send('POST', '/api/admin/node_type_decorators', Persona::ADMIN, ['path' => 'Page.content', 'property' => 'field_max_length', 'value' => '12']);
        self::assertSame(['value'], $this->violations());
        $this->send('POST', '/api/admin/node_type_decorators', Persona::ADMIN, ['path' => 'Page.', 'property' => 'unknown']);
        self::assertSame(['property'], $this->violations());

        $result = $this->send('POST', '/api/admin/node_type_decorators?dryRun=1', Persona::ADMIN, ['path' => 'Page.content', 'property' => 'field_label', 'value' => ' Body '])->toArray();
        self::assertSame(['from' => null, 'to' => 'Body'], $result['changes']['node_type_decorators/new/value']);
        self::assertSame(0, $this->stored());

        $response = $this->send('POST', '/api/admin/node_type_decorators', Persona::ADMIN, ['path' => 'Page.content', 'property' => 'field_label', 'value' => ' Body ']);
        self::assertResponseStatusCodeSame(201);
        $decorator = $response->toArray();
        self::assertSame(['Page.content', 'field_label', 'Body'], [$decorator['path'], $decorator['property'], $decorator['value']]);
        $uri = '/api/admin/node_type_decorators/'.$decorator['id'];
        // Applied by the node-type schemas.
        $content = array_values(array_filter($this->get('/api/admin/node_types/Page')['fields'], fn (array $field) => 'content' === $field['name']));
        self::assertSame('Body', $content[0]['label'] ?? null);
        $this->send('POST', '/api/admin/node_type_decorators', Persona::ADMIN, ['path' => 'Page.content', 'property' => 'field_label', 'value' => 'Other']);
        self::assertSame(['path'], $this->violations());

        // Listing filters.
        self::assertContains($decorator['id'], array_column($this->get('/api/admin/node_type_decorators?nodeType=Page&property=field_label')['hydra:member'], 'id'));
        self::assertNotContains($decorator['id'], array_column($this->get('/api/admin/node_type_decorators?nodeType=Pag')['hydra:member'], 'id'));
        $this->send('GET', '/api/admin/node_type_decorators?property=unknown', Persona::ADMIN);
        self::assertProblemJson(400);

        // Merge-patch with ETag: the property and its typed value together.
        $etag = $this->etag($uri);
        $response = $this->send('PATCH', $uri, Persona::ADMIN, ['property' => 'field_visible', 'value' => false, 'unknown' => 1], ['If-Match' => $etag]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['field_visible', false], [$response->toArray()['property'], $response->toArray()['value']]);
        self::assertSame($this->etag($uri), $response->getHeaders()['etag'][0] ?? null);
        $this->send('PATCH', $uri, Persona::ADMIN, ['value' => true], ['If-Match' => $etag]);
        self::assertProblemJson(412);
        $this->send('PATCH', $uri, Persona::ADMIN, ['property' => 'field_max_length']);
        self::assertSame(['value'], $this->violations());
        $this->send('PATCH', $uri, Persona::ADMIN, ['path' => 'Page.notAField']);
        self::assertSame(['path'], $this->violations());
        $this->send('PATCH', $uri, Persona::ADMIN, ['property' => 'x']);
        self::assertSame(['property'], $this->violations());
        $this->send('PATCH', $uri, Persona::ADMIN, ['value' => ['a']]);
        self::assertSame(['value'], $this->violations());

        // Without the node-types role: 403 on collections, 404 on items.
        $this->send('POST', '/api/admin/node_type_decorators', Persona::EDITOR, ['path' => 'Page.', 'property' => 'color']);
        self::assertProblemJson(403);
        $this->send('PATCH', $uri, Persona::EDITOR, ['value' => true]);
        self::assertProblemJson(404);
        $this->send('GET', '/api/admin/node_type_decorators', Persona::EDITOR);
        self::assertProblemJson(403);

        // Read-only token: dry run only.
        $this->send('PATCH', $uri, Persona::ADMIN, ['value' => true], readOnly: true);
        self::assertProblemJson(403);
        $result = $this->send('PATCH', $uri.'?dryRun=1', Persona::ADMIN, ['value' => true], readOnly: true)->toArray();
        self::assertSame(['node_type_decorators/'.$decorator['id'].'/value' => ['from' => false, 'to' => true]], $result['changes']);

        // The history of the decorator (NodeTypeDecoratorManager logs each write with it).
        self::assertArrayHasKey('hydra:totalItems', $this->get($uri.'/logs'));

        $result = $this->send('DELETE', $uri.'?dryRun=1', Persona::ADMIN)->toArray();
        self::assertArrayHasKey('node_type_decorators/'.$decorator['id'].'/path', $result['changes']);
        $this->send('DELETE', $uri, Persona::ADMIN);
        self::assertResponseStatusCodeSame(204);
        self::assertSame(0, $this->stored());
    }

    /**
     * A decorator written by a batch applies to its next operations: the maximum length it sets refuses the content
     * of a node-source (422), and the whole batch is rolled back.
     */
    public function testDecoratorAppliesToTheRestOfTheBatch(): void
    {
        $node = (int) $this->connection()->fetchOne("SELECT id FROM nodes WHERE nodetype_name = 'Page' ORDER BY id LIMIT 1");
        $response = self::createClient()->request('POST', '/api/admin/batch', [
            'auth_bearer' => self::personaApiToken(Persona::ADMIN)['secret'],
            'json' => ['operations' => [
                ['method' => 'POST', 'path' => '/api/admin/node_type_decorators', 'body' => ['path' => 'Page.content', 'property' => 'field_max_length', 'value' => 3]],
                ['method' => 'PATCH', 'path' => '/api/admin/nodes/'.$node.'/sources/en', 'body' => ['fields' => ['content' => 'Longer than three']]],
            ]],
        ]);
        $response->getContent(false);

        $problem = self::assertProblemJson(422);
        self::assertSame(1, $problem['operationIndex'] ?? null);
        self::assertStringContainsString('content', json_encode($problem['problem'] ?? null, \JSON_THROW_ON_ERROR));
        self::assertSame(0, $this->stored());
    }

    /**
     * ROLE_ACCESS_NODETYPES is an administration role by default: a superadmin token without administration reads and
     * writes no decorator, even in a batch (rolled back), nor dry runs.
     */
    public function testTokenWithoutAdministrationIsRefused(): void
    {
        $decorator = $this->send('POST', '/api/admin/node_type_decorators', Persona::SUPERADMIN, ['path' => 'Page.', 'property' => 'color', 'value' => '#ff0000'])->toArray();
        $secret = self::personaApiToken(Persona::SUPERADMIN, administration: false)['secret'];
        $request = function (string $method, string $uri, array $body = []) use ($secret): void {
            $options = ['auth_bearer' => $secret];
            if ('GET' !== $method && 'DELETE' !== $method) {
                $options['json'] = $body;
                $options['headers'] = ['Content-Type' => 'PATCH' === $method ? 'application/merge-patch+json' : 'application/ld+json'];
            }
            self::createClient()->request($method, $uri, $options)->getContent(false);
        };

        $request('GET', '/api/admin/node_type_decorators');
        self::assertProblemJson(403);
        foreach (['/api/admin/node_type_decorators', '/api/admin/node_type_decorators?dryRun=1'] as $uri) {
            $request('POST', $uri, ['path' => 'Page.', 'property' => 'description']);
            self::assertProblemJson(403);
        }
        $request('PATCH', '/api/admin/node_type_decorators/'.$decorator['id'], ['value' => '#00ff00']);
        self::assertProblemJson(404);
        $request('DELETE', '/api/admin/node_type_decorators/'.$decorator['id']);
        self::assertProblemJson(404);

        self::createClient()->request('POST', '/api/admin/batch', ['auth_bearer' => $secret, 'json' => ['operations' => [
            ['method' => 'DELETE', 'path' => '/api/admin/node_type_decorators/'.$decorator['id']],
        ]]])->getContent(false);
        self::assertSame(0, self::assertProblemJson(404)['operationIndex'] ?? null);
        self::assertSame(1, $this->stored());
    }

    /**
     * @return list<string> the property paths of the violations of the last 422 response
     */
    private function violations(): array
    {
        return array_column(self::assertProblemJson(422)['violations'], 'propertyPath');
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

    private function stored(): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM node_type_decorators WHERE id > ?', [$this->maxId]);
    }

    private function connection(): Connection
    {
        return static::getContainer()->get(EntityManagerInterface::class)->getConnection();
    }
}
