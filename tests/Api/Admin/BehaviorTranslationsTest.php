<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use ApiPlatform\Symfony\Bundle\Test\Client;
use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use RZ\Roadiz\ApiBundle\Tests\Behavior\AdminBehaviorKernel;
use RZ\Roadiz\ApiBundle\Tests\Behavior\Fixtures\Entity\BehaviorGadget;
use RZ\Roadiz\ApiBundle\Tests\Behavior\Fixtures\Entity\BehaviorThing;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * `translations` behaviour of a third-party admin resource (AdminBehaviorKernel): `GET …/translations` default
 * locale first, `PATCH …/translations/{locale}` (201 created, 200 updated, the item), `DELETE` (204), locale checks
 * (unknown 404, disabled 422, default 422 on DELETE), validation (422), dryRun, votes, a single log per write with
 * a service-backed handler, and If-Match on the item ETag (inherited by the third-party resource).
 */
final class BehaviorTranslationsTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    private const string MERGE_PATCH = 'application/merge-patch+json';

    protected static ?bool $alwaysBootKernel = true;

    private ?int $disabledTranslation = null;

    #[\Override]
    protected static function getKernelClass(): string
    {
        return AdminBehaviorKernel::class;
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
        $em = $this->em();
        $schemaTool = new SchemaTool($em);
        $metadata = [$em->getClassMetadata(BehaviorThing::class), $em->getClassMetadata(BehaviorGadget::class)];
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
        // Ids restart with the table: forget the history of previous things.
        $em->getConnection()->executeStatement('DELETE FROM log WHERE entity_class IN (?, ?)', [BehaviorThing::class, BehaviorGadget::class]);
        $em->getConnection()->executeStatement('DELETE FROM user_log_entries WHERE object_class = ?', [BehaviorThing::class]);
    }

    #[\Override]
    protected function tearDown(): void
    {
        if (null !== $this->disabledTranslation) {
            $em = $this->em();
            $translation = $em->find(Translation::class, $this->disabledTranslation);
            if (null !== $translation) {
                $em->remove($translation);
                $em->flush();
            }
        }
        parent::tearDown();
    }

    public function testListAndWrites(): void
    {
        $id = $this->createThing(['fr' => ['title' => 'Chose'], 'en' => ['title' => 'Thing']]);
        $secret = self::personaApiToken(Persona::EDITOR)['secret'];
        $client = self::createClient();
        $uri = '/api/admin/test_behavior_things/'.$id.'/translations';

        $list = $client->request('GET', $uri, ['auth_bearer' => $secret])->toArray();
        self::assertSame($uri, $list['@id']);
        self::assertSame([['locale' => 'en', 'title' => 'Thing'], ['locale' => 'fr', 'title' => 'Chose']], $list['translations']);

        $client->request('DELETE', $uri.'/fr', ['auth_bearer' => $secret]);
        self::assertResponseStatusCodeSame(204);
        self::assertSame(['en' => ['title' => 'Thing']], $this->thing($id)->translations);
        $client->request('DELETE', $uri.'/fr', ['auth_bearer' => $secret]);
        self::assertProblemJson(404);

        $item = $this->patch($client, $uri.'/fr', ['title' => 'Truc'], $secret)->toArray();
        self::assertResponseStatusCodeSame(201);
        self::assertSame('/api/admin/test_behavior_things/'.$id, $item['@id']);
        self::assertSame(['en' => ['title' => 'Thing'], 'fr' => ['title' => 'Truc']], $item['translations']);

        $item = $this->patch($client, $uri.'/fr', ['title' => 'Machin'], $secret)->toArray();
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['title' => 'Machin'], $item['translations']['fr']);

        // An absent property is unchanged.
        $this->patch($client, $uri.'/fr', [], $secret);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['title' => 'Machin'], $this->thing($id)->translations['fr']);

        $this->patch($client, $uri.'/fr', ['title' => ' '], $secret);
        $problem = self::assertProblemJson(422);
        self::assertSame('title', $problem['violations'][0]['propertyPath'] ?? null);
        self::assertSame(['title' => 'Machin'], $this->thing($id)->translations['fr']);

        // Logged once per write, by the service-backed handler only, with the entity: listed in its logs. The invalid
        // patch logs nothing.
        $logs = $client->request('GET', '/api/admin/test_behavior_things/'.$id.'/logs', [
            'auth_bearer' => self::personaApiToken(Persona::SUPERADMIN)['secret'],
        ])->toArray();
        self::assertSame([
            'Thing translation saved: fr',
            'Thing translation saved: fr',
            'Thing translation saved: fr',
            'Thing translation deleted: fr',
        ], array_column($logs['hydra:member'] ?? $logs['member'], 'message'));
    }

    /**
     * A generic handler (BehaviorGadgetTranslationsHandler) never flushes nor logs: the processor does, once per write.
     */
    public function testGenericHandlerIsFlushedAndLoggedByTheProcessor(): void
    {
        $gadget = new BehaviorGadget();
        $gadget->translations = ['en' => ['title' => 'Gadget'], 'fr' => ['title' => 'Gadget']];
        $this->em()->persist($gadget);
        $this->em()->flush();
        $id = (int) $gadget->id;
        $secret = self::personaApiToken(Persona::EDITOR)['secret'];
        $client = self::createClient();
        $uri = '/api/admin/test_behavior_gadgets/'.$id.'/translations/fr';

        $client->request('DELETE', $uri, ['auth_bearer' => $secret]);
        self::assertResponseStatusCodeSame(204);
        self::assertSame(['en' => ['title' => 'Gadget']], $this->gadget($id)->translations);

        // A dry run creating the translation reports the patch keys.
        $result = $this->patch($client, $uri.'?dryRun=1', ['title' => 'Truc'], $secret)->toArray();
        self::assertSame(['translations/fr/title' => ['from' => null, 'to' => 'Truc']], $result['changes']);

        $item = $this->patch($client, $uri, ['title' => 'Truc'], $secret)->toArray();
        self::assertResponseStatusCodeSame(201);
        self::assertSame('/api/admin/test_behavior_gadgets/'.$id, $item['@id']);
        self::assertSame(['title' => 'Truc'], $this->gadget($id)->translations['fr']);

        $this->patch($client, $uri, ['title' => 'Machin'], $secret);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['title' => 'Machin'], $this->gadget($id)->translations['fr']);

        // A generic dry run reports the translated properties that change only.
        $result = $this->patch($client, $uri.'?dryRun=1', ['title' => 'Machin', 'foo' => 'bar'], $secret)->toArray();
        self::assertSame(['changes' => [], 'warnings' => []], $result);
        $result = $this->patch($client, $uri.'?dryRun=1', ['title' => 'Bidule'], $secret)->toArray();
        self::assertSame(['translations/fr/title' => ['from' => 'Machin', 'to' => 'Bidule']], $result['changes']);

        // Unchanged: nothing logged.
        $this->patch($client, $uri, ['title' => 'Machin'], $secret);
        self::assertResponseStatusCodeSame(200);

        $logs = $client->request('GET', '/api/admin/test_behavior_gadgets/'.$id.'/logs', [
            'auth_bearer' => self::personaApiToken(Persona::SUPERADMIN)['secret'],
        ])->toArray();
        self::assertSame([
            'Translation updated: translations/fr/title',
            'Translation created: translations/fr/title',
            'Translation deleted: translations/fr',
        ], array_column($logs['hydra:member'] ?? $logs['member'], 'message'));
    }

    public function testDryRun(): void
    {
        $id = $this->createThing(['en' => ['title' => 'Thing']]);
        $secret = self::personaApiToken(Persona::EDITOR)['secret'];
        $client = self::createClient();
        $uri = '/api/admin/test_behavior_things/'.$id.'/translations';

        // A service-backed handler answers with its check: its own changes and warnings, other keys ignored.
        $result = $this->patch($client, $uri.'/fr?dryRun=1', ['title' => 'Truc', 'foo' => 'bar'], $secret)->toArray();
        self::assertResponseStatusCodeSame(200);
        self::assertSame([
            'changes' => ['things/'.$id.'/translations/fr/title' => ['from' => null, 'to' => 'Truc']],
            'warnings' => ['The thing title is public.'],
        ], $result);
        $this->patch($client, $uri.'/fr?dryRun=1', ['title' => ''], $secret);
        self::assertProblemJson(422);

        $this->patch($client, $uri.'/fr', ['title' => 'Truc'], $secret);
        $result = $client->request('DELETE', $uri.'/fr?dryRun=1', ['auth_bearer' => $secret])->toArray();
        self::assertSame(['translations/fr' => ['from' => ['locale' => 'fr', 'title' => 'Truc'], 'to' => null]], $result['changes']);
        self::assertSame(['en' => ['title' => 'Thing'], 'fr' => ['title' => 'Truc']], $this->thing($id)->translations);
    }

    public function testLocalesAndVotes(): void
    {
        // A translation left in a locale disabled since.
        $id = $this->createThing(['en' => ['title' => 'Thing'], 'es' => ['title' => 'Cosa']]);
        $disabled = (new Translation())->setName('es')->setLocale('es')->setAvailable(false);
        $this->em()->persist($disabled);
        $this->em()->flush();
        $this->disabledTranslation = $disabled->getId();
        $editor = self::personaApiToken(Persona::EDITOR)['secret'];
        $reader = self::personaApiToken(Persona::BACKEND_MINIMAL)['secret'];
        $client = self::createClient();
        $uri = '/api/admin/test_behavior_things/'.$id.'/translations';

        $this->patch($client, $uri.'/it', ['title' => 'Cosa'], $editor);
        self::assertProblemJson(404);
        // A disabled locale is never written, but may be cleaned up.
        $this->patch($client, $uri.'/es', ['title' => 'Otra cosa'], $editor);
        self::assertProblemJson(422);
        $client->request('DELETE', $uri.'/es', ['auth_bearer' => $editor]);
        self::assertResponseStatusCodeSame(204);
        $client->request('DELETE', $uri.'/en', ['auth_bearer' => $editor]);
        self::assertProblemJson(422);
        $this->patch($client, '/api/admin/test_behavior_things/'.($id + 1000).'/translations/fr', ['title' => 'Truc'], $editor);
        self::assertResponseStatusCodeSame(404);

        // READ without EDIT: lists, never writes.
        $client->request('GET', $uri, ['auth_bearer' => $reader]);
        self::assertResponseIsSuccessful();
        $this->patch($client, $uri.'/fr', ['title' => 'Truc'], $reader);
        self::assertResponseStatusCodeSame(403);
        $client->request('DELETE', $uri.'/en', ['auth_bearer' => $reader]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(['en' => ['title' => 'Thing']], $this->thing($id)->translations);
    }

    public function testEtagOfTheItem(): void
    {
        $id = $this->createThing(['en' => ['title' => 'Thing']]);
        $secret = self::personaApiToken(Persona::EDITOR)['secret'];
        $client = self::createClient();
        $item = '/api/admin/test_behavior_things/'.$id;
        $etag = $client->request('GET', $item, ['auth_bearer' => $secret])->getHeaders()['etag'][0] ?? null;
        self::assertIsString($etag);

        // The generated translation writes check the ETag of the item they answer.
        $this->patch($client, $item.'/translations/fr?dryRun=1', ['title' => 'Truc'], $secret, '"stale"');
        self::assertProblemJson(412);
        $client->request('DELETE', $item.'/translations/en', ['auth_bearer' => $secret, 'headers' => ['If-Match' => '"stale"']]);
        self::assertProblemJson(412);
        self::assertSame(['en' => ['title' => 'Thing']], $this->thing($id)->translations);

        $response = $this->patch($client, $item.'/translations/fr', ['title' => 'Truc'], $secret, $etag);
        self::assertResponseStatusCodeSame(201);
        $updated = $response->getHeaders()['etag'][0] ?? null;
        self::assertNotSame($etag, $updated);
        self::assertSame($updated, $client->request('GET', $item, ['auth_bearer' => $secret])->getHeaders()['etag'][0] ?? null);
        $this->patch($client, $item.'/translations/fr', ['title' => 'Machin'], $secret, $etag);
        self::assertProblemJson(412);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function patch(Client $client, string $uri, array $body, string $secret, ?string $ifMatch = null): ResponseInterface
    {
        return $client->request('PATCH', $uri, [
            'auth_bearer' => $secret,
            'headers' => ['Content-Type' => self::MERGE_PATCH, ...null !== $ifMatch ? ['If-Match' => $ifMatch] : []],
            'body' => json_encode((object) $body, \JSON_THROW_ON_ERROR),
        ]);
    }

    /**
     * @param array<string, array{title: string}> $translations
     */
    private function createThing(array $translations): int
    {
        $thing = new BehaviorThing();
        $thing->title = 'Thing';
        $thing->translations = $translations;
        $this->em()->persist($thing);
        $this->em()->flush();

        return (int) $thing->id;
    }

    private function thing(int $id): BehaviorThing
    {
        $em = $this->em();
        $em->clear();

        return $em->find(BehaviorThing::class, $id) ?? throw new \LogicException('Missing thing.');
    }

    private function gadget(int $id): BehaviorGadget
    {
        $em = $this->em();
        $em->clear();

        return $em->find(BehaviorGadget::class, $id) ?? throw new \LogicException('Missing gadget.');
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
