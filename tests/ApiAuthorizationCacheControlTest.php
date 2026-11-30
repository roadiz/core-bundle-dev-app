<?php

declare(strict_types=1);

namespace App\Tests;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\User;

/**
 * API responses to a request carrying an Authorization header must not be stored by shared caches.
 */
final class ApiAuthorizationCacheControlTest extends ApiTestCase
{
    protected static ?bool $alwaysBootKernel = true;

    public function testAnonymousResponseStaysPublic(): void
    {
        $response = self::createClient()->request('GET', '/api/nodes_sources');

        self::assertResponseIsSuccessful();
        $cacheControl = $response->getHeaders(false)['cache-control'][0] ?? '';
        self::assertStringContainsString('public', $cacheControl);
    }

    public function testResponseWithAuthorizationHeaderIsPrivate(): void
    {
        $client = self::createClient();
        $token = self::getContainer()->get(JWTTokenManagerInterface::class)->create($this->createUser());

        $response = $client->request('GET', '/api/nodes_sources', [
            'headers' => ['Authorization' => 'Bearer '.$token],
        ]);

        self::assertResponseIsSuccessful();
        $cacheControl = $response->getHeaders(false)['cache-control'][0] ?? '';
        self::assertStringContainsString('private', $cacheControl);
        self::assertStringNotContainsString('public', $cacheControl);
        self::assertStringNotContainsString('s-maxage', $cacheControl);
    }

    private function createUser(): User
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $user = new User();
        $user->setUsername('cache-control-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_USER']);
        $user->setEnabled(true);
        $em->persist($user);
        $em->flush();

        return $user;
    }
}
