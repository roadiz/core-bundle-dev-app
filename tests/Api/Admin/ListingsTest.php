<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use RZ\Roadiz\ApiBundle\Admin\Listing\AdminListingInterface;
use RZ\Roadiz\ApiBundle\Admin\Listing\AdminListingRegistry;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Security\Actor;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Zenstruck\Foundry\Test\Factories;

/**
 * `GET /api/admin/listings` and the admin listings behind the collections: a collection and
 * its listing evaluated for another actor (no request token) count and return the same items.
 */
final class ListingsTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    public function testCatalogueListsGrantedListings(): void
    {
        self::createClient()->request('GET', '/api/admin/listings');
        self::assertProblemJson(401);

        $response = self::createClient()->request('GET', '/api/admin/listings', [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
        ]);
        self::assertResponseIsSuccessful();
        $listings = array_column($response->toArray()['hydra:member'], null, 'key');
        self::assertArrayHasKey(Node::class, $listings);
        $nodes = $listings[Node::class];
        self::assertSame('/api/admin/listing_definitions/RZ%5CRoadiz%5CCoreBundle%5CEntity%5CNode', $nodes['@id']);
        self::assertSame(Node::class, $nodes['resourceClass']);
        self::assertNull($nodes['operation']);
        self::assertSame('Nodes', $nodes['label']);
        $filters = array_column($nodes['filters'], null, 'name');
        self::assertSame(['name' => 'status', 'type' => 'enums', 'description' => 'Statuses (all but deleted by default).', 'required' => false, 'values' => ['draft', 'pending', 'published', 'archived', 'deleted']], $filters['status']);
        self::assertSame(['id', 'nodeName', 'position', 'createdAt', 'updatedAt'], $filters['order']['values']);

        // Without ROLE_ACCESS_NODES, the node listing is left out.
        $response = self::createClient()->request('GET', '/api/admin/listings', [
            'auth_bearer' => self::personaApiToken(Persona::BACKEND_MINIMAL)['secret'],
        ]);
        self::assertResponseIsSuccessful();
        self::assertNotContains(Node::class, array_column($response->toArray()['hydra:member'], 'key'));
    }

    /**
     * @return iterable<string, array{Persona, string}>
     */
    public static function parityProvider(): iterable
    {
        foreach ([Persona::EDITOR, Persona::EDITOR_CHROOTED, Persona::ADMIN] as $persona) {
            foreach (['', 'status[]=published&order[nodeName]=desc', 'search=page-level', 'path=/does-not-exist'] as $query) {
                yield $persona->value.' '.$query => [$persona, $query];
            }
        }
    }

    /**
     * @dataProvider parityProvider
     */
    public function testCollectionAndListingAgree(Persona $persona, string $query): void
    {
        $response = self::createClient()->request('GET', '/api/admin/nodes?itemsPerPage=7&page=2&'.$query, [
            'auth_bearer' => self::personaApiToken($persona)['secret'],
        ]);
        self::assertResponseIsSuccessful();
        $collection = $response->toArray();

        parse_str($query, $filters);
        /** @var array<string, mixed> $filters */
        $listing = $this->nodeListing();
        $actor = self::actor($persona);
        [$nodes, $total] = $listing->page($actor, $filters, 7, 7);

        self::assertSame($collection['hydra:totalItems'], $listing->count($actor, $filters));
        self::assertSame($collection['hydra:totalItems'], $total);
        self::assertSame(
            array_column($collection['hydra:member'], 'id'),
            array_map(fn (object $node) => $node instanceof Node ? $node->getId() : null, $nodes),
        );
    }

    /**
     * Two actors evaluated one after the other in the same kernel, without request token: each
     * one gets its own scope, and nothing is stored in the token storage.
     */
    public function testActorsDoNotLeak(): void
    {
        $listing = $this->nodeListing();
        $tokenStorage = self::getContainer()->get(TokenStorageInterface::class);
        self::assertInstanceOf(TokenStorageInterface::class, $tokenStorage);

        $chrooted = $listing->count(self::actor(Persona::EDITOR_CHROOTED), []);
        $admin = $listing->count(self::actor(Persona::ADMIN), []);
        $chrootedAgain = $listing->count(self::actor(Persona::EDITOR_CHROOTED), []);

        self::assertSame(4, $chrooted);
        self::assertGreaterThan($chrooted, $admin);
        self::assertSame($chrooted, $chrootedAgain);
        self::assertTrue($listing->isGranted(self::actor(Persona::EDITOR)));
        self::assertFalse($listing->isGranted(self::actor(Persona::BACKEND_MINIMAL)));
        self::assertNull($tokenStorage->getToken());
    }

    private function nodeListing(): AdminListingInterface
    {
        $registry = self::getContainer()->get(AdminListingRegistry::class);
        self::assertInstanceOf(AdminListingRegistry::class, $registry);
        $listing = $registry->get(Node::class);
        self::assertInstanceOf(AdminListingInterface::class, $listing);

        return $listing;
    }

    private static function actor(Persona $persona): Actor
    {
        $user = self::persona($persona);

        return Actor::fromToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }
}
