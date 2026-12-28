<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Admin\Metadata;

use ApiPlatform\OpenApi\Factory\OpenApiFactoryInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Administration operations stay out of the project's public OpenAPI document
 * (`/api/docs`, `api:openapi:export`), public operations stay in it.
 */
final class AdminOpenApiTest extends KernelTestCase
{
    public function testAdminOperationsAreNotInPublicOpenApi(): void
    {
        $factory = self::getContainer()->get('api_platform.openapi.factory');
        self::assertInstanceOf(OpenApiFactoryInterface::class, $factory);
        $openApi = $factory();

        $paths = array_keys($openApi->getPaths()->getPaths());
        self::assertContains('/api/web_response_by_path', $paths);
        self::assertSame([], array_values(array_filter($paths, static fn (string $path): bool => str_starts_with($path, '/api/admin'))));

        $schemas = array_keys($openApi->getComponents()->getSchemas()?->getArrayCopy() ?? []);
        self::assertNotSame([], $schemas);
        self::assertSame([], array_values(array_filter($schemas, static fn (string $name): bool => str_starts_with($name, 'Admin'))));
    }
}
