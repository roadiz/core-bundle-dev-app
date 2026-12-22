<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Message;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use RZ\Roadiz\CoreBundle\Captcha\GoogleRecaptchaService;
use RZ\Roadiz\CoreBundle\Message\CachePurgeHttpRequestMessage;
use RZ\Roadiz\CoreBundle\Message\Handler\CachePurgeHttpRequestMessageHandler;
use RZ\Roadiz\CoreBundle\Message\Handler\HttpRequestMessageHandler;
use RZ\Roadiz\CoreBundle\Message\HttpRequestMessage;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The URL of a request may be a credential by itself: it is neither logged nor kept by the failure transport.
 */
final class HttpRequestSecretsTest extends TestCase
{
    private const URL = 'https://hooks.test/services/s3cr3t?token=s3cr3t';

    /** @var list<array{url: string, options: array<string, mixed>}> */
    private array $requests = [];

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function failureProvider(): iterable
    {
        yield 'transport' => [['error' => \sprintf('Could not connect for "%s".', self::URL)]];
        yield 'server' => [['http_code' => 500]];
        yield 'client' => [['http_code' => 404]];
    }

    /**
     * Site webhooks and cache purges.
     *
     * @dataProvider failureProvider
     *
     * @param array<string, mixed> $info
     */
    public function testAFailedRequestTellsNoSecret(array $info): void
    {
        $records = new TestHandler();
        $logger = new Logger('test', [$records]);
        $client = $this->client(new MockResponse('', $info));

        foreach ([
            static fn () => (new HttpRequestMessageHandler($client, $logger))(new HttpRequestMessage('POST', self::URL)),
            static fn () => (new CachePurgeHttpRequestMessageHandler($client, $logger))(new CachePurgeHttpRequestMessage('POST', self::URL)),
        ] as $i => $handle) {
            try {
                $handle();
                self::assertArrayHasKey('http_code', $info);
            } catch (\Exception $exception) {
                self::assertStringContainsString('TransportException', $exception->getMessage());
                self::assertStringContainsString('hooks.test', $exception->getMessage());
                self::assertStringNotContainsString('s3cr3t', (string) $exception);
            }
            self::assertGreaterThan(0, $this->requests[$i]['options']['max_duration']);
        }
        self::assertTrue($records->hasDebugThatContains('hooks.test'));
        self::assertFalse($records->hasDebugThatContains('s3cr3t'));
    }

    public function testRecaptchaCredentialsAreSentInTheBody(): void
    {
        self::assertTrue((new GoogleRecaptchaService($this->client(new MockResponse('{"success": true}')), 'public', 's3cr3t'))->check('answer'));
        self::assertSame('https://www.google.com/recaptcha/api/siteverify', $this->requests[0]['url']);
        self::assertSame('secret=s3cr3t&response=answer', $this->requests[0]['options']['body']);
    }

    private function client(MockResponse $response): MockHttpClient
    {
        return new MockHttpClient(function (string $method, string $url, array $options) use ($response): MockResponse {
            $this->requests[] = ['url' => $url, 'options' => $options];

            return clone $response;
        });
    }
}
