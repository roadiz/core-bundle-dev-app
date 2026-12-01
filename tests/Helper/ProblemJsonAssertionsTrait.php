<?php

declare(strict_types=1);

namespace App\Tests\Helper;

/**
 * Asserts the last response is an RFC 7807 problem+json document.
 * Works with ApiTestCase and WebTestCase clients.
 */
trait ProblemJsonAssertionsTrait
{
    /**
     * @return array<string, mixed> decoded problem document
     */
    protected static function assertProblemJson(int $status): array
    {
        static::assertResponseStatusCodeSame($status);
        $response = static::getClient()->getResponse();
        static::assertStringStartsWith('application/problem+json', (string) $response->headers->get('content-type'));

        $problem = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        static::assertIsArray($problem);
        static::assertSame($status, $problem['status'] ?? null);
        static::assertIsString($problem['type'] ?? null);

        return $problem;
    }
}
