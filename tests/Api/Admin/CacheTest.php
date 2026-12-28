<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use ApiPlatform\Symfony\Bundle\Test\Client;
use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Monolog\Handler\TestHandler;
use RZ\Roadiz\CoreBundle\Event\Cache\CachePurgeRequestEvent;
use RZ\Roadiz\Documents\Events\CachePurgeAssetsRequestEvent;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * `POST /api/admin/cache/clear` and `/api/admin/cache/assets/clear` (CacheManager): ROLE_ACCESS_DOCTRINE_CACHE_DELETE,
 * no subject. The purge subscribers report their messages and errors.
 */
final class CacheTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    private int $purges = 0;
    private int $assetPurges = 0;

    public function testRoleHolderClearsCachesAndGetsSubscriberReports(): void
    {
        $client = $this->spiedClient();

        $result = $this->post($client, '/api/admin/cache/clear', Persona::ADMIN);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(1, $this->purges);
        self::assertContains(['message' => 'Spy cache cleared.', 'description' => 'Spy cache'], $result['messages']);
        self::assertSame([['message' => 'Spy cache failed.', 'description' => 'Broken cache']], $result['errors']);
        self::assertSame(1, $this->logged('cache.deleted'));
    }

    public function testRoleHolderClearsAssets(): void
    {
        $client = $this->spiedClient();

        $this->post($client, '/api/admin/cache/assets/clear', Persona::ADMIN);
        self::assertResponseStatusCodeSame(204);
        self::assertSame(1, $this->assetPurges);
        self::assertSame(1, $this->logged('cache.assets.deleted'));
    }

    public function testEditorAndReadOnlyTokenMayNotClear(): void
    {
        $client = $this->spiedClient();

        foreach (['/api/admin/cache/clear', '/api/admin/cache/assets/clear'] as $path) {
            $this->post($client, $path, Persona::EDITOR);
            self::assertProblemJson(403);
            $this->post($client, $path, Persona::ADMIN, readOnly: true);
            self::assertProblemJson(403);
            $this->post($client, $path.'?dryRun=1', Persona::EDITOR);
            self::assertProblemJson(403);
        }
        self::assertSame(0, $this->purges + $this->assetPurges);
        self::assertSame(0, $this->logged('cache.deleted') + $this->logged('cache.assets.deleted'));
    }

    public function testDryRunOnlyChecksTheRight(): void
    {
        $client = $this->spiedClient();

        foreach (['/api/admin/cache/clear', '/api/admin/cache/assets/clear'] as $path) {
            $result = $this->post($client, $path.'?dryRun=1', Persona::ADMIN, readOnly: true);
            self::assertResponseStatusCodeSame(200);
            self::assertSame(['changes' => [], 'warnings' => []], $result);
        }
        self::assertSame(0, $this->purges + $this->assetPurges);
        self::assertSame(0, $this->logged('cache.deleted') + $this->logged('cache.assets.deleted'));
    }

    /**
     * A client whose kernel counts the purge requests: a spy subscriber reports a message and an error, and stops the
     * assets purge before the real one removes the thumbnails.
     */
    private function spiedClient(): Client
    {
        $client = self::createClient();
        $client->disableReboot();
        $dispatcher = static::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $dispatcher->addListener(CachePurgeRequestEvent::class, function (CachePurgeRequestEvent $event): void {
            ++$this->purges;
            $event->addMessage('Spy cache cleared.', self::class, 'Spy cache');
            $event->addError('Spy cache failed.', self::class, 'Broken cache');
        }, 100);
        $dispatcher->addListener(CachePurgeAssetsRequestEvent::class, function (CachePurgeAssetsRequestEvent $event): void {
            ++$this->assetPurges;
            $event->stopPropagation();
        }, 100);

        return $client;
    }

    /**
     * @return array<string, mixed>
     */
    private function post(Client $client, string $path, Persona $persona, bool $readOnly = false): array
    {
        $response = $client->request('POST', $path, [
            'auth_bearer' => self::personaApiToken($persona, $readOnly)['secret'],
            'headers' => ['Accept' => 'application/json'],
        ]);

        return 204 === $response->getStatusCode() ? [] : $response->toArray(false);
    }

    /**
     * Records of the current kernel whose message is the translation of the key.
     */
    private function logged(string $key): int
    {
        $handler = static::getContainer()->get('monolog.handler.test');
        self::assertInstanceOf(TestHandler::class, $handler);
        $message = static::getContainer()->get('translator')->trans($key);

        return \count(array_filter($handler->getRecords(), fn ($record) => $record->message === $message));
    }
}
