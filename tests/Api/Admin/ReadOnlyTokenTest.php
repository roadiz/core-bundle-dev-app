<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use RZ\Roadiz\ApiBundle\Tests\Security\AdminSurfaceKernel;
use Zenstruck\Foundry\Test\Factories;

/**
 * Single enforcement point of read-only tokens (ReadOnlyTokenListener), probed on the security
 * meta-test fixture operations (served by no provider: a request that passes the firewall ends
 * in 404). Every request runs in the same kernel, like a worker.
 */
final class ReadOnlyTokenTest extends ApiTestCase
{
    use PersonaClientTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    #[\Override]
    protected static function getKernelClass(): string
    {
        return AdminSurfaceKernel::class;
    }

    /**
     * @return iterable<string, array{bool, string, string, int}> read-only, method, URI, status
     */
    public static function requestProvider(): iterable
    {
        // admin_test_fixture_write_patch declares neither roadiz_api.safe nor roadiz_api.dry_run.
        yield 'write token, unsafe' => [false, 'PATCH', '/api/admin/test_fixtures/write/1', 404];
        yield 'read-only token, unsafe' => [true, 'PATCH', '/api/admin/test_fixtures/write/1', 403];
        yield 'read-only token, unsafe, undeclared dryRun' => [true, 'PATCH', '/api/admin/test_fixtures/write/1?dryRun=1', 403];
        yield 'read-only token, read' => [true, 'GET', '/api/admin/test_fixtures/write/1', 404];
        // admin_test_fixture_valid_patch declares roadiz_api.dry_run.
        yield 'read-only token, dry run' => [true, 'PATCH', '/api/admin/test_fixtures/valid/1?dryRun=1', 404];
        yield 'read-only token, dry-run operation without dryRun' => [true, 'PATCH', '/api/admin/test_fixtures/valid/1', 403];
        yield 'read-only token, dryRun=true is not dryRun=1' => [true, 'PATCH', '/api/admin/test_fixtures/valid/1?dryRun=true', 403];
        // admin_test_fixture_valid_delete declares roadiz_api.safe.
        yield 'read-only token, safe operation' => [true, 'DELETE', '/api/admin/test_fixtures/valid/1', 404];
        // Not an API Platform operation: never exempted.
        yield 'read-only token, plain route' => [true, 'POST', '/api/admin/test_fixtures/plain_route', 403];
    }

    /**
     * @dataProvider requestProvider
     */
    public function testReadOnlyPolicy(bool $readOnly, string $method, string $uri, int $status): void
    {
        $client = self::createClient();
        $client->request($method, $uri, [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR, $readOnly)['secret'],
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
            'body' => '{}',
        ]);

        self::assertResponseStatusCodeSame($status);
    }

    public function testWorkerDoesNotLeakTokenState(): void
    {
        $writable = self::personaApiToken(Persona::EDITOR)['secret'];
        $readOnly = self::personaApiToken(Persona::EDITOR, true)['secret'];
        $client = self::createClient();
        $client->disableReboot();
        $options = fn (string $secret) => [
            'auth_bearer' => $secret,
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
            'body' => '{}',
        ];

        $client->request('PATCH', '/api/admin/test_fixtures/write/1', $options($writable));
        self::assertResponseStatusCodeSame(404);
        $client->request('PATCH', '/api/admin/test_fixtures/write/1', $options($readOnly));
        self::assertResponseStatusCodeSame(403);
        $client->request('PATCH', '/api/admin/test_fixtures/write/1', $options($writable));
        self::assertResponseStatusCodeSame(404);
    }
}
