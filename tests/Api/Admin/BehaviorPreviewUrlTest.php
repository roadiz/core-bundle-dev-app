<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\DoctrineTrait;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\ORM\Tools\SchemaTool;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use RZ\Roadiz\ApiBundle\Tests\Behavior\AdminBehaviorKernel;
use RZ\Roadiz\ApiBundle\Tests\Behavior\Fixtures\Entity\BehaviorGadget;
use RZ\Roadiz\ApiBundle\Tests\Behavior\Fixtures\Entity\BehaviorThing;
use Zenstruck\Foundry\Test\Factories;

/**
 * `preview_url` behaviour of a third-party admin resource (AdminBehaviorKernel, whose preview role is one the `editor`
 * persona lacks): the URL of its own router with a preview JWT, and every refusal of this credential.
 */
final class BehaviorPreviewUrlTest extends ApiTestCase
{
    use DoctrineTrait;
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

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
        $schemaTool = new SchemaTool($this->em());
        $metadata = [$this->em()->getClassMetadata(BehaviorThing::class), $this->em()->getClassMetadata(BehaviorGadget::class)];
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
    }

    public function testPreviewUrlOfAnyEntity(): void
    {
        $uri = $this->thingUri('chair');
        foreach ([$uri, $uri.'?locale=en'] as $request) {
            $data = self::createClient()->request('GET', $request, ['auth_bearer' => self::personaApiToken(Persona::ADMIN)['secret']])->toArray();
            self::assertResponseHeaderSame('cache-control', 'no-store, private');
            self::assertSame($uri, $data['@id']);
            self::assertMatchesRegularExpression('#^https?://[^/]+/en/things/chair\?#', $data['url']);
            parse_str((string) parse_url($data['url'], \PHP_URL_QUERY), $query);
            self::assertSame('1', $query['_preview'] ?? null);
            self::assertIsString($query['token'] ?? null);
            $payload = self::getContainer()->get(JWTTokenManagerInterface::class)->parse($query['token']);
            self::assertSame([AdminBehaviorKernel::PREVIEW_ROLE], $payload['roles']);
        }
    }

    /**
     * Every behaviour of an entity with a UUID: its id is never cast to an integer.
     */
    public function testUuidEntity(): void
    {
        $gadget = new BehaviorGadget();
        $gadget->title = 'lamp';
        $gadget->translations = ['en' => ['title' => 'Lamp']];
        $this->em()->persist($gadget);
        $this->em()->flush();
        $id = (string) $gadget->getId();
        $secret = self::personaApiToken(Persona::ADMIN)['secret'];

        foreach (['preview-url', 'usage', 'translations'] as $behavior) {
            $uri = '/api/admin/test_behavior_gadgets/'.$id.'/'.$behavior;
            $data = self::createClient()->request('GET', $uri, ['auth_bearer' => $secret])->toArray();
            self::assertSame([$uri, $id], [$data['@id'], $data['id']]);
        }
        $data = self::createClient()->request('GET', '/api/admin/test_behavior_gadgets/usage_counts?id[]='.$id, ['auth_bearer' => $secret])->toArray();
        self::assertSame([$id], array_keys($data['items']));
    }

    /**
     * No route for the entity, in this locale, or no such entity: 404. A locale unknown to the site: 400.
     */
    public function testEntityWithoutUrl(): void
    {
        $chair = $this->thingUri('chair');
        foreach ([
            $this->thingUri('') => 404,
            $chair.'?locale=fr' => 404,
            '/api/admin/test_behavior_things/999999/preview-url' => 404,
            $chair.'?locale=xx' => 400,
        ] as $uri => $status) {
            self::createClient()->request('GET', $uri, ['auth_bearer' => self::personaApiToken(Persona::ADMIN)['secret']]);
            self::assertProblemJson($status);
        }
    }

    public function testRefusals(): void
    {
        $thing = $this->thingUri('chair');
        $gadget = new BehaviorGadget();
        $this->em()->persist($gadget);
        $this->em()->flush();

        foreach ([
            // The declared attribute (EDIT) refused.
            [$thing, Persona::BACKEND_MINIMAL, false, 'Access denied to the preview of this entity.'],
            // The declared attribute supported by no voter.
            ['/api/admin/test_unvoted_gadgets/'.$gadget->getId().'/preview-url', Persona::ADMIN, false, 'Access denied to the preview of this entity.'],
            // EDIT granted, without the preview role.
            [$thing, Persona::EDITOR, false, 'The preview role is required'],
            [$thing, Persona::ADMIN, true, 'This API token is read-only'],
            [$thing, Persona::EDITOR_CHROOTED, false, 'not available to users restricted to a node'],
        ] as [$uri, $persona, $readOnly, $detail]) {
            self::createClient()->request('GET', $uri, ['auth_bearer' => self::personaApiToken($persona, $readOnly)['secret']]);
            self::assertStringContainsString($detail, self::assertProblemJson(403)['detail'] ?? '');
        }
    }

    private function thingUri(string $title): string
    {
        $thing = new BehaviorThing();
        $thing->title = $title;
        $this->em()->persist($thing);
        $this->em()->flush();

        return '/api/admin/test_behavior_things/'.$thing->id.'/preview-url';
    }
}
