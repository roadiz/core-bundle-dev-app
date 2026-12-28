<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use RZ\Roadiz\ApiBundle\RoadizApiBundle;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\RouterInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * `/rz-admin/api/docs`: Swagger UI and OpenAPI document of the administration operations, for logged-in back-office
 * users only. The public documentation does not describe them.
 */
final class AdminDocumentationTest extends WebTestCase
{
    use PersonaClientTrait;
    use Factories;

    private const string PAGE = '/rz-admin/api/docs';
    private const string DOCUMENT = '/rz-admin/api/docs.jsonopenapi';
    private const string TOKEN_DOCUMENT = '/api/admin/docs.jsonopenapi';

    /**
     * @return iterable<string, array{string}>
     */
    public static function uriProvider(): iterable
    {
        yield 'page' => [self::PAGE];
        yield 'document' => [self::DOCUMENT];
    }

    /**
     * @dataProvider uriProvider
     */
    public function testAnonymousIsSentToLogin(string $uri): void
    {
        $client = self::createClient();
        $client->request('GET', $uri);
        self::assertResponseRedirects();
        self::assertStringContainsString('/rz-admin/login', (string) $client->getResponse()->headers->get('Location'));
    }

    /**
     * @dataProvider uriProvider
     */
    public function testUserWithoutBackOfficeAccessIsRefused(string $uri): void
    {
        $client = self::createClient();
        self::loginPersona($client, Persona::PUBLIC_USER);
        $client->request('GET', $uri);
        self::assertResponseStatusCodeSame(403);
    }

    public function testPageEmbedsTheSpecification(): void
    {
        $client = self::createClient();
        self::loginPersona($client, Persona::EDITOR);
        $crawler = $client->request('GET', self::PAGE);

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('cache-control', 'no-store, private');
        self::assertResponseHeaderSame('x-frame-options', 'DENY');
        $data = json_decode($crawler->filter('#swagger-data')->text(null, false), true, flags: \JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('/api/admin/nodes/{id}', $data['spec']['paths']);
        self::assertFalse($data['persistAuthorization']);
    }

    public function testDocumentDescribesEveryAdminOperationAndNothingElse(): void
    {
        $client = self::createClient();
        self::loginPersona($client, Persona::EDITOR);
        $specification = self::specification($client, self::DOCUMENT);

        $documented = [];
        foreach ($specification['paths'] as $path => $item) {
            foreach (array_intersect(array_keys($item), ['get', 'post', 'put', 'patch', 'delete']) as $method) {
                $documented[] = strtoupper($method).' '.$path;
            }
        }
        sort($documented);
        self::assertSame(self::surfaceOperations(), $documented);

        self::assertSame(RoadizApiBundle::API_VERSION, $specification['info']['version']);
        self::assertSame(['ApiToken'], array_keys($specification['components']['securitySchemes']));
        self::assertSame([['ApiToken' => []]], $specification['security']);
        // The endpoints issuing tokens are called without one, except the renewal.
        self::assertSame([], $specification['paths']['/api/cli/token']['post']['security']);
        self::assertSame([], $specification['paths']['/api/cli/token/exchange']['post']['security']);
        self::assertArrayNotHasKey('security', $specification['paths']['/api/cli/token/rotate']['post']);
        self::assertSame([], $specification['paths']['/api/cli/token/refresh']['post']['security']);
        self::assertSame('Authentication', $specification['tags'][0]['name']);
        self::assertGreaterThan(1, \count($specification['tags']));
        self::assertArrayHasKey('IssuedApiToken', $specification['components']['schemas']);
        // `openapi` and `description` declared by the operation.
        $batch = $specification['paths']['/api/admin/batch']['post'];
        self::assertSame('Runs admin write operations, all or nothing.', $batch['summary']);
        self::assertStringStartsWith('Runs `operations` in order', $batch['description']);
    }

    public function testApiClientsReadTheSameDocumentWithATokenOnly(): void
    {
        $client = self::createClient();
        $client->request('GET', self::TOKEN_DOCUMENT);
        self::assertResponseStatusCodeSame(401);

        $client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer '.self::personaApiToken(Persona::EDITOR, readOnly: true)['secret']);
        $specification = self::specification($client, self::TOKEN_DOCUMENT);
        self::assertResponseHeaderSame('cache-control', 'no-store, private');

        $client->setServerParameter('HTTP_AUTHORIZATION', '');
        self::loginPersona($client, Persona::EDITOR);
        self::assertSame(self::specification($client, self::DOCUMENT), $specification);
        // The session alone never opens `/api/admin/`.
        $client->request('GET', self::TOKEN_DOCUMENT);
        self::assertResponseStatusCodeSame(401);
    }

    public function testPublicDocumentationStaysPublic(): void
    {
        $client = self::createClient();
        $specification = self::specification($client, '/api/docs.jsonopenapi');
        self::assertNotEmpty($specification['paths']);
        self::assertSame([], array_values(preg_grep('#^/api/(admin|cli)/#', array_keys($specification['paths'])) ?: []));
        self::assertArrayNotHasKey('ApiToken', $specification['components']['securitySchemes']);
    }

    /**
     * @return array<string, mixed>
     */
    private static function specification(KernelBrowser $client, string $uri): array
    {
        $client->request('GET', $uri);
        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('application/vnd.openapi+json', (string) $client->getResponse()->headers->get('Content-Type'));

        return json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    /**
     * @return non-empty-list<string>
     */
    private static function surfaceOperations(): array
    {
        $operations = [];
        foreach (self::getContainer()->get(RouterInterface::class)->getRouteCollection() as $route) {
            if (
                1 !== preg_match('#^/api/(admin|cli)/#', $route->getPath())
                // Signed URL given in the resource of a document, never built by a client.
                || '/api/admin/documents/{id}/preview' === $route->getPath()
                // The document itself.
                || self::TOKEN_DOCUMENT === $route->getPath()
                || 'api_platform.action.not_exposed' === $route->getDefault('_controller')
            ) {
                continue;
            }
            foreach ($route->getMethods() as $method) {
                $operations[] = $method.' '.str_replace('.{_format}', '', $route->getPath());
            }
        }
        sort($operations);
        self::assertNotEmpty($operations);

        return $operations;
    }
}
