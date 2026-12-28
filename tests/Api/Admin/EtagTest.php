<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\GeneratedEntity\NSPage;
use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminApiToken;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminInboxEntry;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminSignal;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminView;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * ETag and If-Match on the node item: `GET /api/admin/nodes/{id}` and its writes answering the node send its ETag
 * (whatever the format); a write with a stale `If-Match` is a 412, dry run included, after the read check (404 for
 * a node outside the chroot); without `If-Match` the last write wins. A write answers the ETag of the next GET with
 * the same query (`locale`), not of its own body; a created child carries none.
 */
final class EtagTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    /** @var list<int> */
    private array $created = [];
    private ?string $secret = null;

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        foreach (array_reverse($this->created) as $id) {
            $node = $em->find(Node::class, $id);
            if (null !== $node) {
                $em->remove($node);
                $em->flush();
            }
        }
        parent::tearDown();
    }

    public function testNodeSettingsWithIfMatch(): void
    {
        $id = $this->createNode();
        $uri = '/api/admin/nodes/'.$id;
        $etag = $this->etag($uri);
        self::assertMatchesRegularExpression('#^"[A-Za-z0-9_-]{22}"$#', $etag);
        // Independent of the format and of properties[].
        self::assertSame($etag, $this->etag($uri.'?properties[]=id', 'application/ld+json'));

        $this->patch($uri.'?dryRun=1', ['ttl' => 5], '"stale"');
        self::assertProblemJson(412);
        $this->patch($uri, ['ttl' => 5], '"stale"');
        self::assertProblemJson(412);
        self::assertSame($etag, $this->etag($uri));

        $response = $this->patch($uri, ['ttl' => 5], 'W/"other", '.$etag);
        self::assertResponseStatusCodeSame(200);
        $updated = $response->getHeaders()['etag'][0] ?? null;
        self::assertNotSame($etag, $updated);
        self::assertSame($updated, $this->etag($uri));

        // The former ETag is stale now; `*` and no header always write.
        $this->patch($uri, ['ttl' => 6], $etag);
        self::assertProblemJson(412);
        $this->patch($uri, ['ttl' => 6], '*');
        self::assertResponseStatusCodeSame(200);
        $this->patch($uri, ['ttl' => 7]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(7, $this->em()->find(Node::class, $id)?->getTtl());

        // Other writes on the node: a dry run answers no ETag, the trash none either (204).
        $client = self::createClient();
        $client->request('DELETE', $uri.'?dryRun=1', ['auth_bearer' => $this->secret(), 'headers' => ['If-Match' => $etag]]);
        self::assertProblemJson(412);
        $client->request('DELETE', $uri.'?dryRun=1', ['auth_bearer' => $this->secret(), 'headers' => ['If-Match' => $this->etag($uri)]]);
        self::assertResponseStatusCodeSame(200);
        self::assertArrayNotHasKey('etag', $client->getResponse()?->getHeaders(false) ?? []);
    }

    public function testWritesAnswerTheEtagOfTheNextRead(): void
    {
        // An ancestor labelled differently in French: the representation depends on `locale`.
        $parent = $this->createNode();
        $em = $this->em();
        $parentNode = $em->find(Node::class, $parent);
        $french = $em->getRepository(Translation::class)->findOneBy(['locale' => 'fr']);
        self::assertInstanceOf(Node::class, $parentNode);
        self::assertInstanceOf(Translation::class, $french);
        $source = new NSPage($parentNode, $french);
        $source->setTitle('Parent en français');
        $em->persist($source);
        $em->flush();
        $uri = '/api/admin/nodes/'.$this->createNode($parent);
        $etag = $this->etag($uri.'?locale=fr');
        self::assertNotSame($this->etag($uri), $etag);

        // Each write answers the ETag the next GET with the same query returns (its body labels in the default
        // locale): chaining them never fails.
        $etag = $this->patch($uri.'?locale=fr', ['ttl' => 5], $etag)->getHeaders()['etag'][0] ?? null;
        self::assertResponseStatusCodeSame(200);
        self::assertIsString($etag);
        $this->em()->clear();
        $response = self::createClient()->request('PUT', $uri.'/tags?locale=fr', [
            'auth_bearer' => $this->secret(),
            'headers' => ['Accept' => 'application/json', 'If-Match' => $etag],
            'json' => ['tags' => []],
        ]);
        self::assertResponseStatusCodeSame(200);
        $etag = $response->getHeaders()['etag'][0] ?? null;
        self::assertIsString($etag);
        $etag = $this->patch($uri.'?locale=fr', ['ttl' => 6], $etag)->getHeaders()['etag'][0] ?? null;
        self::assertResponseStatusCodeSame(200);
        self::assertSame($this->etag($uri.'?locale=fr'), $etag);
    }

    public function testCreatedChildCarriesNoEtagOfItsParent(): void
    {
        $parent = $this->createNode();
        $etag = $this->etag('/api/admin/nodes/'.$parent);
        $response = self::createClient()->request('POST', '/api/admin/nodes/'.$parent.'/children', [
            'auth_bearer' => $this->secret(),
            'headers' => ['Accept' => 'application/json', 'If-Match' => $etag],
            'json' => ['nodeType' => 'Page'],
        ]);
        self::assertResponseStatusCodeSame(201);
        $this->created[] = (int) $response->toArray()['id'];
        self::assertArrayNotHasKey('etag', $response->getHeaders());
    }

    public function testResourcesChangingWithoutWritesHaveNoEtag(): void
    {
        // Tokens (`lastUsedAt`, `current`), inbox entries (updated by their producers), views and signals (counts).
        $factory = self::getContainer()->get('api_platform.metadata.resource.metadata_collection_factory');
        self::assertInstanceOf(ResourceMetadataCollectionFactoryInterface::class, $factory);
        foreach ([AdminApiToken::class, AdminInboxEntry::class, AdminView::class, AdminSignal::class] as $class) {
            foreach ($factory->create($class) as $resource) {
                foreach ($resource->getOperations() ?? [] as $name => $operation) {
                    self::assertEmpty($operation->getExtraProperties()['roadiz_api.etag'] ?? null, $name);
                }
            }
        }
    }

    public function testUnreadableNodeIsNotFoundBeforePrecondition(): void
    {
        $outside = $this->createNode();

        $this->patch('/api/admin/nodes/'.$outside, ['ttl' => 5], '"stale"', Persona::EDITOR_CHROOTED);
        self::assertProblemJson(404);
    }

    private function etag(string $uri, string $accept = 'application/json'): string
    {
        $response = self::createClient()->request('GET', $uri, ['auth_bearer' => $this->secret(), 'headers' => ['Accept' => $accept]]);
        self::assertResponseStatusCodeSame(200);

        return $response->getHeaders()['etag'][0] ?? throw new \LogicException('Missing ETag.');
    }

    /**
     * @param array<string, mixed> $body
     */
    private function patch(string $uri, array $body, ?string $ifMatch = null, Persona $persona = Persona::ADMIN): ResponseInterface
    {
        $this->em()->clear();
        $response = self::createClient()->request('PATCH', $uri, [
            'auth_bearer' => Persona::ADMIN === $persona ? $this->secret() : self::personaApiToken($persona)['secret'],
            'headers' => [
                'Accept' => 'application/json',
                'Content-Type' => 'application/merge-patch+json',
                ...null !== $ifMatch ? ['If-Match' => $ifMatch] : [],
            ],
            'body' => json_encode((object) $body, \JSON_THROW_ON_ERROR),
        ]);
        $response->getStatusCode();

        return $response;
    }

    private function secret(): string
    {
        return $this->secret ??= self::personaApiToken(Persona::ADMIN)['secret'];
    }

    private function createNode(?int $parent = null): int
    {
        $container = static::getContainer();
        $type = $container->get(NodeTypes::class)->get('Page');
        self::assertNotNull($type);
        $translation = $this->em()->getRepository(Translation::class)->findOneBy(['defaultTranslation' => true]);
        self::assertInstanceOf(Translation::class, $translation);
        $source = $container->get(UniqueNodeGenerator::class)->generate(
            nodeType: $type,
            translation: $translation,
            parent: null !== $parent ? $this->em()->find(Node::class, $parent) : null,
            flush: true,
        );
        $id = (int) $source->getNode()->getId();
        $this->created[] = $id;

        return $id;
    }

    private function em(): EntityManagerInterface
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }
}
