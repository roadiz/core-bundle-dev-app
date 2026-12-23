<?php

declare(strict_types=1);

namespace App\Tests\Api;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use RZ\Roadiz\SolrBundle\ClientRegistryInterface;
use Solarium\Core\Client\Client;
use Solarium\Exception\HttpException;
use Solarium\QueryType\Select\Query\Query;

final class PublicSearchTest extends ApiTestCase
{
    public function testSearchIsUnavailableWhenSolrDoesNotAnswer(): void
    {
        $client = self::createClient();
        $solr = $this->createStub(Client::class);
        $solr->method('createSelect')->willReturn(new Query());
        $solr->method('execute')->willThrowException(new HttpException('HTTP request failed, Could not resolve host: solr', 6));
        $registry = $this->createStub(ClientRegistryInterface::class);
        $registry->method('getClient')->willReturn($solr);
        self::getContainer()->set(ClientRegistryInterface::class, $registry);

        $client->request('GET', '/api/search?search=test');

        self::assertResponseStatusCodeSame(503);
    }
}
