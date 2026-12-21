<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\TestHandler;
use RZ\Roadiz\CoreBundle\Entity\Webhook;
use RZ\Roadiz\CoreBundle\Webhook\Message\GenericJsonPostMessageInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * Webhooks (WebhookManager): read, written and triggered as in the back-office. Persona::ADMIN holds
 * ROLE_ACCESS_WEBHOOKS, Persona::EDITOR does not. The secret is write-only.
 */
final class WebhooksTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    /** Unique prefix of the descriptions of the webhooks and the names of the tags of a test. */
    private string $token;

    #[\Override]
    protected function setUp(): void
    {
        $this->token = 'apiwh'.bin2hex(random_bytes(5));
    }

    #[\Override]
    protected function tearDown(): void
    {
        $connection = $this->connection();
        $connection->executeStatement('DELETE FROM webhooks WHERE description LIKE ?', [$this->token.'%']);
        $connection->executeStatement('DELETE FROM tags WHERE tag_name LIKE ?', [$this->token.'%']);

        parent::tearDown();
    }

    public function testWebhookCrud(): void
    {
        // Without the webhooks role; invalid values; an unknown root node.
        $this->send('GET', '/api/admin/webhooks', Persona::EDITOR);
        self::assertProblemJson(403);
        $this->send('POST', '/api/admin/webhooks', Persona::EDITOR, $this->body());
        self::assertProblemJson(403);
        $this->send('POST', '/api/admin/webhooks', Persona::ADMIN, [...$this->body(), 'messageType' => 'App\\NotAMessage', 'uri' => 'not an url', 'throttleSeconds' => 0]);
        self::assertEqualsCanonicalizing(['messageType', 'uri', 'throttleSeconds'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));
        $this->send('POST', '/api/admin/webhooks', Persona::ADMIN, [...$this->body(), 'rootNode' => 999999999]);
        self::assertProblemJson(404);

        // A read-only token only dry runs.
        $this->send('POST', '/api/admin/webhooks', Persona::ADMIN, $this->body(), readOnly: true);
        self::assertProblemJson(403);
        $response = $this->send('POST', '/api/admin/webhooks?dryRun=1', Persona::ADMIN, $this->body(), readOnly: true);
        self::assertResponseStatusCodeSame(200);
        self::assertSame($this->token, $response->toArray()['changes']['webhooks/new/description']['to'] ?? null);
        self::assertSame(0, $this->stored());

        $response = $this->send('POST', '/api/admin/webhooks', Persona::ADMIN, [...$this->body(), 'payload' => ['ref' => 'main'], 'throttleSeconds' => 120]);
        self::assertResponseStatusCodeSame(201);
        $webhook = $response->toArray();
        self::assertSame(
            [GenericJsonPostMessageInterface::class, $this->token, ['ref' => 'main'], false, 120, false, null, null],
            [$webhook['messageType'], $webhook['description'], $webhook['payload'], $webhook['hasSecret'], $webhook['throttleSeconds'], $webhook['automatic'], $webhook['rootNode'], $webhook['lastTriggeredAt'] ?? null],
        );
        $uri = '/api/admin/webhooks/'.$webhook['id'];
        $this->send('GET', $uri, Persona::EDITOR);
        self::assertProblemJson(404);

        // Listed, searched, in the listings catalogue with the webhooks role only.
        self::assertSame([$webhook['id']], array_column($this->get('/api/admin/webhooks?search='.$this->token)['hydra:member'], 'id'));
        self::assertContains(Webhook::class, array_column($this->get('/api/admin/listings?itemsPerPage=100')['hydra:member'], 'key'));
        $response = $this->send('GET', '/api/admin/listings?itemsPerPage=100', Persona::EDITOR);
        self::assertNotContains(Webhook::class, array_column($response->toArray()['hydra:member'], 'key'));

        // Concurrency, dry run, merge-patch.
        $etag = $this->etag($uri);
        $response = $this->send('PATCH', $uri.'?dryRun=1', Persona::ADMIN, ['automatic' => true]);
        self::assertSame(['webhooks/'.$webhook['id'].'/automatic' => ['from' => false, 'to' => true]], $response->toArray()['changes']);
        $response = $this->send('PATCH', $uri, Persona::ADMIN, ['description' => $this->token.' renamed', 'payload' => null, 'hasSecret' => true], ['If-Match' => $etag]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([$this->token.' renamed', null, false], [$response->toArray()['description'], $response->toArray()['payload'], $response->toArray()['hasSecret']]);
        self::assertSame($this->etag($uri), $response->getHeaders()['etag'][0] ?? null);
        $this->send('PATCH', $uri, Persona::ADMIN, ['description' => $this->token.' stale'], ['If-Match' => $etag]);
        self::assertProblemJson(412);
        $this->send('PATCH', $uri, Persona::ADMIN, ['description' => null]);
        self::assertSame(['description'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));
        $this->send('PATCH', $uri, Persona::ADMIN, ['rootNode' => 'x']);
        self::assertSame(['rootNode'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));
        $this->send('PATCH', $uri, Persona::ADMIN, ['rootNode' => 999999999]);
        self::assertProblemJson(404);

        // The history of the webhook, by its UUID (WebhookManager logs each write with it); deleted by a dry run first.
        self::assertArrayHasKey('hydra:totalItems', $this->get($uri.'/logs'));
        $this->send('DELETE', $uri.'?dryRun=1', Persona::ADMIN);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(1, $this->stored());
        $this->send('DELETE', $uri, Persona::ADMIN);
        self::assertResponseStatusCodeSame(204);
        $this->send('GET', $uri, Persona::ADMIN);
        self::assertProblemJson(404);
        $this->send('GET', '/api/admin/webhooks/not-a-uuid', Persona::ADMIN);
        self::assertProblemJson(404);
    }

    /**
     * The secret is never answered: neither by the item, the collection, a dry run, a violation, the logs nor the
     * ETag, and a dry run does not tell whether a given secret equals the stored one.
     */
    public function testSecretNeverLeaks(): void
    {
        $secret = 'Sec'.bin2hex(random_bytes(12));
        $other = 'Oth'.bin2hex(random_bytes(12));

        $response = $this->send('POST', '/api/admin/webhooks', Persona::ADMIN, [...$this->body(), 'secret' => $secret]);
        self::assertResponseStatusCodeSame(201);
        // The write is logged (with the webhook, as the history stores it), without the secret.
        self::assertSame(1, $this->assertNoLeak($response, $secret));
        $webhook = $response->toArray();
        self::assertTrue($webhook['hasSecret']);
        self::assertArrayNotHasKey('secret', $webhook);
        $uri = '/api/admin/webhooks/'.$webhook['id'];
        self::assertSame($secret, $this->storedSecret());

        $etag = $this->etag($uri);
        foreach ([$uri, '/api/admin/webhooks?search='.$this->token, $uri.'/logs'] as $read) {
            $this->assertNoLeak($this->send('GET', $read, Persona::ADMIN), $secret);
            self::assertResponseIsSuccessful();
        }

        // A dry run reports a given secret as a change without values, equal to the stored one or not.
        foreach ([$secret, $other] as $value) {
            $response = $this->send('PATCH', $uri.'?dryRun=1', Persona::ADMIN, ['secret' => $value], readOnly: true);
            $this->assertNoLeak($response, $secret);
            self::assertSame(['webhooks/'.$webhook['id'].'/secret' => ['from' => true, 'to' => true]], $response->toArray()['changes']);
        }
        $response = $this->send('POST', '/api/admin/webhooks?dryRun=1', Persona::ADMIN, [...$this->body(), 'secret' => $secret]);
        $this->assertNoLeak($response, $secret);
        self::assertSame(['from' => false, 'to' => true], $response->toArray()['changes']['webhooks/new/secret']);

        // A violation of a secret does not hold it.
        $long = $secret.str_repeat('x', 256);
        $response = $this->send('PATCH', $uri, Persona::ADMIN, ['secret' => $long]);
        self::assertSame(['secret'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));
        $this->assertNoLeak($response, $long);
        $response = $this->send('PATCH', $uri, Persona::ADMIN, ['secret' => ['value' => $secret]]);
        self::assertSame(['secret'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));
        $this->assertNoLeak($response, $secret);

        // A new secret: same answer, same ETag.
        $response = $this->send('PATCH', $uri, Persona::ADMIN, ['secret' => $other], ['If-Match' => $etag]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(1, $this->assertNoLeak($response, $other));
        self::assertSame($etag, $response->getHeaders()['etag'][0] ?? null);
        self::assertSame($other, $this->storedSecret());
        // Absent: kept; null: removed.
        $this->send('PATCH', $uri, Persona::ADMIN, ['description' => $this->token.' renamed']);
        self::assertSame($other, $this->storedSecret());
        $response = $this->send('PATCH', $uri, Persona::ADMIN, ['secret' => null]);
        self::assertFalse($response->toArray()['hasSecret']);
        self::assertNull($this->storedSecret());
    }

    public function testTrigger(): void
    {
        $webhook = $this->send('POST', '/api/admin/webhooks', Persona::ADMIN, $this->body())->toArray();
        $uri = '/api/admin/webhooks/'.$webhook['id'];

        $this->send('POST', $uri.'/trigger', Persona::EDITOR);
        self::assertProblemJson(404);
        $this->send('POST', $uri.'/trigger', Persona::ADMIN, readOnly: true);
        self::assertProblemJson(403);
        $response = $this->send('POST', $uri.'/trigger?dryRun=1', Persona::ADMIN, readOnly: true);
        self::assertResponseStatusCodeSame(200);
        self::assertArrayHasKey('webhooks/'.$webhook['id'].'/lastTriggeredAt', $response->toArray()['changes']);

        $response = $this->send('POST', $uri.'/trigger', Persona::ADMIN, [], ['If-Match' => $this->etag($uri)]);
        self::assertResponseStatusCodeSame(200);
        self::assertNotNull($response->toArray()['lastTriggeredAt'] ?? null);
        self::assertSame($this->etag($uri), $response->getHeaders()['etag'][0] ?? null);

        // Throttled: refused, dry run included.
        foreach ([$uri.'/trigger', $uri.'/trigger?dryRun=1'] as $trigger) {
            $this->send('POST', $trigger, Persona::ADMIN);
            self::assertProblemJson(422);
        }
    }

    /**
     * ROLE_ACCESS_WEBHOOKS is an administration role by default (`roadiz_api.admin.administration_roles`): a token
     * without administration reads and writes no webhook, even in a batch (rolled back), nor dry runs.
     */
    public function testTokenWithoutAdministrationIsRefused(): void
    {
        $webhook = $this->send('POST', '/api/admin/webhooks', Persona::SUPERADMIN, $this->body())->toArray();
        $uri = '/api/admin/webhooks/'.$webhook['id'];
        $secret = self::personaApiToken(Persona::SUPERADMIN, administration: false)['secret'];
        $request = function (string $method, string $uri, array $body = []) use ($secret): void {
            $options = ['auth_bearer' => $secret];
            if ('GET' !== $method && 'DELETE' !== $method) {
                $options['json'] = $body;
                $options['headers'] = ['Content-Type' => 'PATCH' === $method ? 'application/merge-patch+json' : 'application/ld+json'];
            }
            self::createClient()->request($method, $uri, $options);
        };

        $request('GET', '/api/admin/webhooks');
        self::assertProblemJson(403);
        foreach (['/api/admin/webhooks', '/api/admin/webhooks?dryRun=1'] as $create) {
            $request('POST', $create, $this->body());
            self::assertProblemJson(403);
        }
        foreach ([['GET', $uri], ['PATCH', $uri], ['DELETE', $uri], ['POST', $uri.'/trigger?dryRun=1']] as [$method, $item]) {
            $request($method, $item, ['description' => $this->token.' denied']);
            self::assertProblemJson(404);
        }

        // In a batch: the tag created first is rolled back.
        self::createClient()->request('POST', '/api/admin/batch', ['auth_bearer' => $secret, 'json' => ['operations' => [
            ['method' => 'POST', 'path' => '/api/admin/tags', 'body' => ['tagName' => $this->token.'tag']],
            ['method' => 'POST', 'path' => '/api/admin/webhooks', 'body' => $this->body()],
        ]]]);
        self::assertSame(1, self::assertProblemJson(403)['operationIndex'] ?? null);
        self::assertFalse($this->connection()->fetchOne('SELECT id FROM tags WHERE tag_name LIKE ?', [$this->token.'%']));
        self::assertSame(1, $this->stored());
    }

    /**
     * @return array<string, mixed>
     */
    private function body(): array
    {
        return ['messageType' => GenericJsonPostMessageInterface::class, 'description' => $this->token, 'uri' => 'https://webhook.invalid/hook'];
    }

    /**
     * Neither the response nor the log records of the last request hold the value.
     *
     * @return int the number of records logged with a webhook
     */
    private function assertNoLeak(ResponseInterface $response, string $value): int
    {
        self::assertStringNotContainsString($value, $response->getContent(false));
        self::assertStringNotContainsString($value, json_encode($response->getHeaders(false), \JSON_THROW_ON_ERROR));
        $handler = static::getContainer()->get('monolog.handler.test');
        self::assertInstanceOf(TestHandler::class, $handler);
        $count = 0;
        foreach ($handler->getRecords() as $record) {
            self::assertStringNotContainsString($value, $record->message.json_encode(array_map(fn (mixed $item) => \is_object($item) ? $item::class : $item, $record->context)));
            if (($record->context['entity'] ?? null) instanceof Webhook) {
                ++$count;
            }
        }

        return $count;
    }

    private function send(string $method, string $uri, Persona $persona, array $body = [], array $headers = [], bool $readOnly = false): ResponseInterface
    {
        $options = ['auth_bearer' => self::personaApiToken($persona, $readOnly)['secret'], 'headers' => $headers];
        if ('DELETE' !== $method && 'GET' !== $method) {
            $options['json'] = $body;
            $options['headers']['Content-Type'] = 'PATCH' === $method ? 'application/merge-patch+json' : 'application/ld+json';
        }
        $response = self::createClient()->request($method, $uri, $options);
        $response->getContent(false);

        return $response;
    }

    private function get(string $uri): array
    {
        $response = self::createClient()->request('GET', $uri, ['auth_bearer' => self::personaApiToken(Persona::ADMIN)['secret']]);
        self::assertResponseStatusCodeSame(200);

        return $response->toArray();
    }

    private function etag(string $uri): string
    {
        $response = self::createClient()->request('GET', $uri, ['auth_bearer' => self::personaApiToken(Persona::ADMIN)['secret']]);
        self::assertResponseStatusCodeSame(200);

        return $response->getHeaders()['etag'][0] ?? '';
    }

    private function stored(): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM webhooks WHERE description LIKE ?', [$this->token.'%']);
    }

    private function storedSecret(): ?string
    {
        $secret = $this->connection()->fetchOne('SELECT secret FROM webhooks WHERE description LIKE ?', [$this->token.'%']);

        return false !== $secret ? $secret : null;
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function connection(): Connection
    {
        return $this->em()->getConnection();
    }
}
