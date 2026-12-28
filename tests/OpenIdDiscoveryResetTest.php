<?php

declare(strict_types=1);

namespace App\Tests;

use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RZ\Roadiz\OpenId\Discovery;
use RZ\Roadiz\RozierBundle\DependencyInjection\RoadizRozierExtension;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

/**
 * A long-running worker must not trust the keys of the identity provider longer than the cache does.
 */
final class OpenIdDiscoveryResetTest extends TestCase
{
    public function testKeysAreReadAgainAfterAReset(): void
    {
        $kid = 'first';
        $client = new MockHttpClient(function (string $method, string $url) use (&$kid): JsonMockResponse {
            return new JsonMockResponse(str_ends_with($url, '/jwks')
                ? ['keys' => [self::jwk($kid)]]
                : ['jwks_uri' => 'https://idp.test/jwks']);
        });
        $cache = new ArrayAdapter();
        $discovery = new Discovery('https://idp.test/.well-known/openid-configuration', $cache, $client, new NullLogger());
        self::assertSame(['first'], array_keys($discovery->getPems() ?? []));

        // The identity provider replaces its key, and the cached one expires.
        $kid = 'second';
        $cache->clear();
        $discovery->reset();
        self::assertSame(['second'], array_keys($discovery->getPems() ?? []));
    }

    public function testServiceIsResetBetweenRequests(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', \dirname(__DIR__));
        (new RoadizRozierExtension())->load([['open_id' => ['discovery_url' => 'https://idp.test/.well-known/openid-configuration']]], $container);

        self::assertSame([['method' => 'reset']], $container->getDefinition('roadiz_rozier.open_id.discovery')->getTag('kernel.reset'));
    }

    /**
     * @return array<string, string>
     */
    private static function jwk(string $kid): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        $rsa = openssl_pkey_get_details($key)['rsa'] ?? self::fail('No RSA key.');
        $encode = fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');

        return ['kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig', 'kid' => $kid, 'n' => $encode($rsa['n']), 'e' => $encode($rsa['e'])];
    }
}
