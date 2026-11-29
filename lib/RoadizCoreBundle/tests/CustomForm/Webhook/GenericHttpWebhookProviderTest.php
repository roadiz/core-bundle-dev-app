<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\CustomForm\Webhook;

use Psr\Log\NullLogger;
use RZ\Roadiz\CoreBundle\CustomForm\Webhook\CustomFormWebhookProviderRegistry;
use RZ\Roadiz\CoreBundle\CustomForm\Webhook\Provider\GenericHttpWebhookProvider;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * The generic HTTP custom-form webhook posts to a URL typed in the back-office:
 * it must only reach public hosts. No test here opens a socket: private targets are
 * refused before any I/O, and the redirect case runs on a MockHttpClient.
 */
final class GenericHttpWebhookProviderTest extends KernelTestCase
{
    public function testContainerProviderUsesPrivateNetworkGuardedClient(): void
    {
        self::assertInstanceOf(NoPrivateNetworkHttpClient::class, $this->guardedClientOf($this->containerProvider()));
    }

    /**
     * @dataProvider privateUrlProvider
     */
    public function testPrivateNetworkUrlIsRefused(string $url): void
    {
        $provider = $this->containerProvider();
        // Fails here, before any request, when the provider is not guarded.
        $this->guardedClientOf($provider);

        $this->expectException(TransportExceptionInterface::class);
        $this->expectExceptionMessageMatches('/is blocked/');

        $provider->sendWebhook(new CustomFormAnswer(), [], ['url' => $url]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function privateUrlProvider(): iterable
    {
        yield 'loopback' => ['http://127.0.0.1/hook'];
        yield 'cloud metadata' => ['http://169.254.169.254/latest/meta-data/'];
        yield 'RFC 1918' => ['http://10.0.0.1/hook'];
        yield 'IPv6 loopback' => ['http://[::1]/hook'];
        // Resolved locally (/etc/hosts): a host name pointing to a private IP is refused too.
        yield 'name resolving to loopback' => ['http://localhost/hook'];
    }

    public function testRedirectToPrivateNetworkIsRefused(): void
    {
        $inner = new MockHttpClient([
            new MockResponse('', ['http_code' => 302, 'redirect_url' => 'http://169.254.169.254/latest/meta-data/']),
            new MockResponse('{"secret":true}'),
        ]);
        $provider = new GenericHttpWebhookProvider(new NoPrivateNetworkHttpClient($inner), new NullLogger());

        try {
            $provider->sendWebhook(new CustomFormAnswer(), [], ['url' => 'http://8.8.8.8/hook']);
            self::fail('Redirect to a private address must be refused.');
        } catch (TransportExceptionInterface $e) {
            self::assertStringContainsString('is blocked', $e->getMessage());
        }

        self::assertSame(1, $inner->getRequestsCount());
    }

    public function testPublicUrlIsStillCalled(): void
    {
        $inner = new MockHttpClient(new MockResponse('', ['http_code' => 204]));
        $provider = new GenericHttpWebhookProvider(new NoPrivateNetworkHttpClient($inner), new NullLogger());

        self::assertTrue($provider->sendWebhook(new CustomFormAnswer(), [], ['url' => 'http://8.8.8.8/hook']));
        self::assertSame(1, $inner->getRequestsCount());
    }

    private function containerProvider(): GenericHttpWebhookProvider
    {
        $provider = self::getContainer()->get(CustomFormWebhookProviderRegistry::class)->getProvider('generic_http');
        self::assertInstanceOf(GenericHttpWebhookProvider::class, $provider);

        return $provider;
    }

    private function guardedClientOf(GenericHttpWebhookProvider $provider): NoPrivateNetworkHttpClient
    {
        $client = (new \ReflectionProperty($provider, 'httpClient'))->getValue($provider);
        self::assertInstanceOf(NoPrivateNetworkHttpClient::class, $client, 'generic_http webhook must use roadiz_core.no_private_network_http_client.');

        return $client;
    }
}
