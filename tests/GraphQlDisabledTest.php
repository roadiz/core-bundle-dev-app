<?php

declare(strict_types=1);

namespace App\Tests;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;

/**
 * Roadiz does not serve GraphQL, even when a project routes to API Platform GraphQL
 * controllers (config/routes/graphql_test.yaml simulates such a project).
 */
final class GraphQlDisabledTest extends ApiTestCase
{
    protected static ?bool $alwaysBootKernel = true;

    public function testGraphQlEntryPointIsNotFound(): void
    {
        $client = self::createClient();

        $client->request('GET', '/api/graphql?query='.rawurlencode('{ __typename }'));
        self::assertResponseStatusCodeSame(404);

        // Anonymous POST: answered before the firewall.
        $client->request('POST', '/api/graphql', [
            'headers' => ['Content-Type' => 'application/json'],
            'json' => ['query' => '{ __typename }'],
        ]);
        self::assertResponseStatusCodeSame(404);
    }

    public function testGraphiQlIsNotFound(): void
    {
        self::createClient()->request('GET', '/api/graphql/graphiql');
        self::assertResponseStatusCodeSame(404);
    }
}
