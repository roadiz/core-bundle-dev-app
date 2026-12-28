<?php

declare(strict_types=1);

namespace App\Tests;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use RZ\Roadiz\CoreBundle\Preview\PreviewResolverInterface;

/**
 * Anonymous preview attempts get a generic error that does not name the preview role.
 */
final class PreviewAnonymousErrorTest extends ApiTestCase
{
    protected static ?bool $alwaysBootKernel = true;

    public function testAnonymousPreviewErrorDoesNotNameTheRole(): void
    {
        $client = self::createClient();
        $role = self::getContainer()->get(PreviewResolverInterface::class)->getRequiredRole();

        $response = $client->request('GET', '/api/web_response_by_path', [
            'query' => ['path' => '/', '_preview' => 1],
        ]);

        self::assertResponseStatusCodeSame(403);
        self::assertStringNotContainsString($role, $response->getContent(false));
    }
}
