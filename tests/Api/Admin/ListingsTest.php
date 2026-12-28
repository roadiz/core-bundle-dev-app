<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use RZ\Roadiz\ApiBundle\Admin\Bulk\AdminBulkActionInterface;
use RZ\Roadiz\ApiBundle\Admin\Listing\AdminListingInterface;
use RZ\Roadiz\ApiBundle\Admin\Listing\AdminListingRegistry;
use RZ\Roadiz\ApiBundle\Admin\State\AdminListingProvider;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Security\Actor;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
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

        $response = self::createClient()->request('GET', '/api/admin/listings?itemsPerPage=100', [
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
        self::assertSame(['id', 'nodeName', 'position', 'createdAt', 'updatedAt', 'title', 'publishedAt'], $filters['order']['values']);
        // Paths and bulk actions come from the operations declaring the listing and the AdminBulkActionInterface services.
        self::assertSame('/api/admin/nodes', $nodes['collectionPath']);
        self::assertSame('/api/admin/nodes/bulk/{action}', $nodes['bulkPath']);
        self::assertEqualsCanonicalizing(
            ['publish', 'reject', 'review', 'archive', 'unarchive', 'delete', 'undelete', 'show', 'hide', 'tag', 'untag', 'translate'],
            $nodes['bulkActions'],
        );
        self::assertSame('/api/admin/documents', $listings[Document::class]['collectionPath']);
        self::assertEqualsCanonicalizing(
            ['link_folders', 'unlink_folders', 'delete', 'private', 'public'],
            $listings[Document::class]['bulkActions'],
        );
        self::assertSame('/api/admin/folders', $listings[Folder::class]['collectionPath']);
        self::assertNull($listings[Folder::class]['bulkPath']);
        self::assertSame([], $listings[Folder::class]['bulkActions']);
        // A report variant has no collection of its own.
        self::assertNull($listings[Node::class.'::missing_translations']['collectionPath']);

        self::assertSame([
            Document::class,
            Document::class.'::documents_without_metadata',
            Folder::class,
            Node::class,
            Node::class.'::missing_translations',
            Node::class.'::unpublished_parents',
            Tag::class,
        ], array_keys($listings));
        self::assertSame('missing_translations', $listings[Node::class.'::missing_translations']['operation']);
        self::assertContains(['name' => 'nodeType', 'type' => 'strings', 'description' => 'Node-type names.', 'required' => false, 'values' => []], $listings[Node::class.'::missing_translations']['filters']);

        // Without ROLE_ACCESS_NODES, DOCUMENTS nor TAGS, every listing is left out.
        $response = self::createClient()->request('GET', '/api/admin/listings?itemsPerPage=100', [
            'auth_bearer' => self::personaApiToken(Persona::BACKEND_MINIMAL)['secret'],
        ]);
        self::assertResponseIsSuccessful();
        self::assertSame([], $response->toArray()['hydra:member']);
    }

    /**
     * Every bulk action is reachable from the catalogue: its listing has a bulk path, which may differ from the
     * collection path (nested collection).
     */
    public function testCatalogueLinksBulkActions(): void
    {
        $response = self::createClient()->request('GET', '/api/admin/listings?itemsPerPage=100', [
            'auth_bearer' => self::personaApiToken(Persona::SUPERADMIN)['secret'],
        ]);
        self::assertResponseIsSuccessful();
        $listings = array_column($response->toArray()['hydra:member'], null, 'key');

        $answers = $listings[CustomFormAnswer::class];
        self::assertSame('/api/admin/custom_forms/{id}/answers', $answers['collectionPath']);
        self::assertSame('/api/admin/custom_form_answers/bulk/{action}', $answers['bulkPath']);
        self::assertSame(['delete'], $answers['bulkActions']);

        // Every AdminBulkActionInterface service, as the provider receives them.
        $actions = (new \ReflectionProperty(AdminListingProvider::class, 'actions'))->getValue(self::getContainer()->get(AdminListingProvider::class));
        self::assertIsIterable($actions);
        self::assertNotEmpty($actions);
        /** @var AdminBulkActionInterface $action */
        foreach ($actions as $action) {
            $key = AdminListingRegistry::key($action::getResourceClass(), $action::getOperation());
            self::assertArrayHasKey($key, $listings);
            self::assertNotNull($listings[$key]['bulkPath'], $key);
            self::assertEmpty(array_diff($action::getNames(), $listings[$key]['bulkActions']), $key);
        }
    }

    /**
     * @return iterable<string, array{string, class-string, Persona, string}>
     */
    public static function parityProvider(): iterable
    {
        $queries = [
            '/api/admin/nodes' => [Node::class, ['', 'status[]=published&order[nodeName]=desc', 'search=page-level', 'path=/does-not-exist', 'locale=fr&exists[source]=false&exists[tags]=false', 'missingLocale=fr&order[title]=desc', 'locale=fr&order[publishedAt]=asc']],
            '/api/admin/documents' => [Document::class, ['', 'mimeType=image&order[filename]=asc', 'private=true', 'orphan=true', 'exists[folder]=false', 'locale=en&exists[alt]=false', 'createdAt[after]=2020-01-01']],
            '/api/admin/tags' => [Tag::class, ['', 'order[tagName]=desc', 'search=a', 'missingLocale=fr']],
            '/api/admin/folders' => [Folder::class, ['', 'order[folderName]=desc', 'search=a', 'missingLocale=fr']],
        ];
        foreach ($queries as $uri => [$class, $filters]) {
            foreach ([Persona::EDITOR, Persona::EDITOR_CHROOTED, Persona::ADMIN] as $persona) {
                foreach ($filters as $query) {
                    yield $uri.' '.$persona->value.' '.$query => [$uri, $class, $persona, $query];
                }
            }
        }
    }

    /**
     * @dataProvider parityProvider
     *
     * @param class-string $class
     */
    public function testCollectionAndListingAgree(string $uri, string $class, Persona $persona, string $query): void
    {
        $response = self::createClient()->request('GET', $uri.'?itemsPerPage=3&page=2&'.$query, [
            'auth_bearer' => self::personaApiToken($persona)['secret'],
        ]);
        self::assertResponseIsSuccessful();
        $collection = $response->toArray();

        parse_str($query, $filters);
        /** @var array<string, mixed> $filters */
        $listing = $this->listing($class);
        $actor = self::actor($persona);
        [$items, $total] = $listing->page($actor, $filters, 3, 3);

        self::assertSame($collection['hydra:totalItems'], $listing->count($actor, $filters));
        self::assertSame($collection['hydra:totalItems'], $total);
        self::assertSame(
            array_column($collection['hydra:member'], 'id'),
            array_map(fn (object $item) => method_exists($item, 'getId') ? $item->getId() : null, $items),
        );
    }

    /**
     * @return iterable<string, array{class-string, string, Persona, string}>
     */
    public static function reportParityProvider(): iterable
    {
        foreach ([
            [Node::class, 'missing_translations', 'locale=fr'],
            [Node::class, 'unpublished_parents', ''],
            [Document::class, 'documents_without_metadata', ''],
        ] as [$class, $key, $query]) {
            foreach ([Persona::EDITOR, Persona::EDITOR_CHROOTED, Persona::ADMIN] as $persona) {
                yield $key.' '.$persona->value => [$class, $key, $persona, $query];
            }
        }
    }

    /**
     * A report variant counts and returns the same rows as the report.
     *
     * @dataProvider reportParityProvider
     *
     * @param class-string $class
     */
    public function testReportAndVariantAgree(string $class, string $key, Persona $persona, string $query): void
    {
        $response = self::createClient()->request('GET', '/api/admin/reports/'.$key.'?itemsPerPage=3&'.$query, [
            'auth_bearer' => self::personaApiToken($persona)['secret'],
        ]);
        self::assertResponseIsSuccessful();
        $collection = $response->toArray();

        parse_str($query, $filters);
        /** @var array<string, mixed> $filters */
        $listing = $this->listing($class, $key);
        $actor = self::actor($persona);
        [$rows, $total] = $listing->page($actor, $filters, 0, 3);

        self::assertSame($collection['hydra:totalItems'], $listing->count($actor, $filters));
        self::assertSame($collection['hydra:totalItems'], $total);
        self::assertCount(\count($collection['hydra:member']), $rows);
    }

    /**
     * A folder the actor cannot read is a 404, as on the collection.
     */
    public function testUnknownFolderIsNotFound(): void
    {
        $this->expectException(NotFoundHttpException::class);

        $this->listing(Document::class)->count(self::actor(Persona::EDITOR), ['folder' => (string) \PHP_INT_MAX]);
    }

    /**
     * Two actors evaluated one after the other in the same kernel, without request token: each
     * one gets its own scope, and nothing is stored in the token storage.
     */
    public function testActorsDoNotLeak(): void
    {
        $listing = $this->listing();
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

    /**
     * @param class-string $class
     */
    private function listing(string $class = Node::class, ?string $operation = null): AdminListingInterface
    {
        $registry = self::getContainer()->get(AdminListingRegistry::class);
        self::assertInstanceOf(AdminListingRegistry::class, $registry);
        $listing = $registry->get($class, $operation);
        self::assertInstanceOf(AdminListingInterface::class, $listing);

        return $listing;
    }

    private static function actor(Persona $persona): Actor
    {
        $user = self::persona($persona);

        return Actor::fromToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }
}
