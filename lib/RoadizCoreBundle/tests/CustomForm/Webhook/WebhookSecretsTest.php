<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\CustomForm\Webhook;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Captcha\GoogleRecaptchaService;
use RZ\Roadiz\CoreBundle\CustomForm\Message\CustomFormWebhookMessage;
use RZ\Roadiz\CoreBundle\CustomForm\Message\Handler\CustomFormWebhookMessageHandler;
use RZ\Roadiz\CoreBundle\CustomForm\Webhook\AbstractCustomFormWebhookProvider;
use RZ\Roadiz\CoreBundle\CustomForm\Webhook\CustomFormWebhookProviderRegistry;
use RZ\Roadiz\CoreBundle\CustomForm\Webhook\Provider\BrevoWebhookProvider;
use RZ\Roadiz\CoreBundle\CustomForm\Webhook\Provider\GenericHttpWebhookProvider;
use RZ\Roadiz\CoreBundle\CustomForm\Webhook\Provider\HubspotWebhookProvider;
use RZ\Roadiz\CoreBundle\CustomForm\Webhook\Provider\MailchimpWebhookProvider;
use RZ\Roadiz\CoreBundle\CustomForm\Webhook\Provider\ZohoCrmWebhookProvider;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Message\CachePurgeHttpRequestMessage;
use RZ\Roadiz\CoreBundle\Message\Handler\CachePurgeHttpRequestMessageHandler;
use RZ\Roadiz\CoreBundle\Message\Handler\HttpRequestMessageHandler;
use RZ\Roadiz\CoreBundle\Message\HttpRequestMessage;
use RZ\Roadiz\CoreBundle\Repository\CustomFormAnswerRepository;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Outgoing requests holding a credential are bounded in time, and neither the logs nor the exceptions kept by the
 * failure transport hold their URL or their credential.
 */
final class WebhookSecretsTest extends TestCase
{
    private const string URL = 'https://hooks.test/services/s3cr3t-path?token=s3cr3t-query';

    /** @var list<array{url: string, options: array<string, mixed>}> */
    private array $requests = [];

    /**
     * @return iterable<string, array{\Closure(HttpClientInterface, LoggerInterface): AbstractCustomFormWebhookProvider, array<string, mixed>, string}>
     */
    public static function providerProvider(): iterable
    {
        yield 'generic' => [
            static fn (HttpClientInterface $client, LoggerInterface $logger) => new GenericHttpWebhookProvider($client, $logger),
            ['url' => self::URL, 'auth_header' => 'Bearer s3cr3t'],
            'hooks.test',
        ];
        yield 'brevo' => [
            static fn (HttpClientInterface $client, LoggerInterface $logger) => new BrevoWebhookProvider($client, $logger, 's3cr3t'),
            ['list_id' => '1'],
            'Brevo',
        ];
        yield 'hubspot' => [
            static fn (HttpClientInterface $client, LoggerInterface $logger) => new HubspotWebhookProvider($client, $logger, 's3cr3t'),
            [],
            'HubSpot',
        ];
        yield 'mailchimp' => [
            static fn (HttpClientInterface $client, LoggerInterface $logger) => new MailchimpWebhookProvider($client, $logger, 's3cr3t-us1'),
            ['audience_id' => 'a'],
            'Mailchimp',
        ];
        yield 'zoho' => [
            static fn (HttpClientInterface $client, LoggerInterface $logger) => new ZohoCrmWebhookProvider($client, $logger, new ArrayAdapter(), 'https://accounts.zoho.test', 'so', 'id', 's3cr3t'),
            [],
            'Zoho CRM',
        ];
    }

    /**
     * @dataProvider providerProvider
     *
     * @param \Closure(HttpClientInterface, LoggerInterface): AbstractCustomFormWebhookProvider $factory
     * @param array<string, mixed>                                                              $extraConfig
     */
    public function testAFailedWebhookTellsNoSecret(\Closure $factory, array $extraConfig, string $target): void
    {
        $records = new TestHandler();
        $logger = new Logger('test', [$records]);
        // As the HTTP client does, the message holds the effective URL.
        $client = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->requests[] = ['url' => $url, 'options' => $options];

            return new MockResponse('', ['error' => \sprintf('Could not connect for "%s".', $url)]);
        });
        $provider = $factory($client, $logger);
        $handler = $this->handler($provider, $extraConfig, $logger);

        try {
            $handler(new CustomFormWebhookMessage(1));
            self::fail('The message must be retried.');
        } catch (RecoverableMessageHandlingException $exception) {
            self::assertNull($exception->getPrevious());
            self::assertStringContainsString('TransportException', $exception->getMessage());
            self::assertStringNotContainsString('s3cr3t', (string) $exception);
        }

        $logs = '';
        foreach ($records->getRecords() as $record) {
            $logs .= $record->message.' '.var_export(array_map(
                static fn (mixed $value) => $value instanceof \Throwable ? (string) $value : $value,
                $record->context,
            ), true);
        }
        self::assertStringContainsString($target, $logs);
        self::assertStringContainsString('TransportException', $logs);
        self::assertStringNotContainsString('s3cr3t', $logs);
        self::assertCount(1, $this->requests);
        if ('generic' !== $this->dataName()) {
            self::assertStringNotContainsString('s3cr3t', $this->requests[0]['url']);
        }
        self::assertGreaterThan(0, $this->requests[0]['options']['timeout']);
        self::assertGreaterThan(0, $this->requests[0]['options']['max_duration']);
    }

    public function testTheHostOfASentWebhookIsLogged(): void
    {
        $records = new TestHandler();
        $provider = new GenericHttpWebhookProvider(new MockHttpClient(new MockResponse('')), new Logger('test', [$records]));

        self::assertTrue($provider->sendWebhook(new CustomFormAnswer(), [], ['url' => self::URL]));
        self::assertTrue($records->hasInfoThatContains('hooks.test'));
        self::assertFalse($records->hasInfoThatContains('s3cr3t'));
    }

    public function testZohoCredentialsAreSentInTheBody(): void
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->requests[] = ['url' => $url, 'options' => $options];

            return new MockResponse('{"access_token": "token", "api_domain": "https://api.zoho.test"}');
        });
        $provider = new ZohoCrmWebhookProvider($client, new Logger('test'), new ArrayAdapter(), 'https://accounts.zoho.test', 'so', 'id', 's3cr3t');

        self::assertTrue($provider->sendWebhook(new CustomFormAnswer()));
        self::assertSame('https://accounts.zoho.test/oauth/v2/token', $this->requests[0]['url']);
        parse_str((string) $this->requests[0]['options']['body'], $body);
        self::assertSame([
            'soid' => 'so',
            'client_id' => 'id',
            'client_secret' => 's3cr3t',
            'grant_type' => 'client_credentials',
            'scope' => 'ZohoCRM.modules.Leads.CREATE',
        ], $body);
    }

    public function testRecaptchaCredentialsAreSentInTheBody(): void
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->requests[] = ['url' => $url, 'options' => $options];

            return new MockResponse('{"success": true}');
        });

        self::assertTrue((new GoogleRecaptchaService($client, 'public', 's3cr3t'))->check('answer'));
        self::assertSame('https://www.google.com/recaptcha/api/siteverify', $this->requests[0]['url']);
        self::assertSame('secret=s3cr3t&response=answer', $this->requests[0]['options']['body']);
    }

    /**
     * Site webhooks and cache purges.
     */
    public function testAFailedRequestTellsNoSecret(): void
    {
        $records = new TestHandler();
        $logger = new Logger('test', [$records]);
        $client = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->requests[] = ['url' => $url, 'options' => $options];

            return new MockResponse('', ['error' => \sprintf('Could not connect for "%s".', $url)]);
        });

        foreach ([
            static fn () => (new HttpRequestMessageHandler($client, $logger))(new HttpRequestMessage('POST', self::URL)),
            static fn () => (new CachePurgeHttpRequestMessageHandler($client, $logger))(new CachePurgeHttpRequestMessage('POST', self::URL)),
        ] as $i => $handle) {
            try {
                $handle();
                self::fail('The message must be retried.');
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

    /**
     * @param array<string, mixed> $extraConfig
     */
    private function handler(AbstractCustomFormWebhookProvider $provider, array $extraConfig, LoggerInterface $logger): CustomFormWebhookMessageHandler
    {
        $customForm = (new CustomForm())->setWebhookEnabled(true)->setWebhookProvider($provider->getName())->setWebhookExtraConfig($extraConfig);
        $answer = $this->createMock(CustomFormAnswer::class);
        $answer->method('getCustomForm')->willReturn($customForm);
        $answer->method('getEmail')->willReturn('contact@test.test');
        $answer->method('toArray')->willReturn([]);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getClassMetadata')->willReturn(new ClassMetadata(CustomFormAnswer::class));
        $entityManager->method('find')->willReturn($answer);
        $managerRegistry = $this->createMock(ManagerRegistry::class);
        $managerRegistry->method('getManagerForClass')->willReturn($entityManager);

        return new CustomFormWebhookMessageHandler(
            new CustomFormAnswerRepository($managerRegistry, $this->createMock(EventDispatcherInterface::class)),
            new CustomFormWebhookProviderRegistry([$provider]),
            $logger,
        );
    }
}
