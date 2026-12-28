<?php

declare(strict_types=1);

namespace App\Tests\Helper;

use App\Story\Persona;

/**
 * Reads admin API resources as the `admin` persona. To use in an ApiTestCase along with PersonaClientTrait.
 */
trait AdminReadTrait
{
    /**
     * @return array<string, mixed> decoded resource
     */
    protected static function get(string $uri): array
    {
        $response = self::createClient()->request('GET', $uri, ['auth_bearer' => self::personaApiToken(Persona::ADMIN)['secret']]);
        self::assertResponseStatusCodeSame(200);

        return $response->toArray();
    }

    protected static function etag(string $uri): string
    {
        $response = self::createClient()->request('GET', $uri, ['auth_bearer' => self::personaApiToken(Persona::ADMIN)['secret']]);
        self::assertResponseStatusCodeSame(200);

        return $response->getHeaders()['etag'][0] ?? '';
    }
}
