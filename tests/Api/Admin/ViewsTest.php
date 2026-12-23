<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Entity\PositionedPageUser;
use App\GeneratedEntity\NSPage;
use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\ApiBundle\Repository\ViewRepository;
use RZ\Roadiz\ApiBundle\View\ViewManager;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Repository\NodeRepository;
use Zenstruck\Foundry\Test\Factories;

/**
 * `/api/admin/views[/{id}]`: saved views, personal or shared, always evaluated with the rights of their reader.
 */
final class ViewsTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        self::connection()->executeStatement('DELETE FROM api_views');
    }

    /**
     * The same shared view counts what each reader may read: the chrooted editor gets the items of its chroot,
     * and no field reveals the count of another user.
     */
    public function testSharedViewIsEvaluatedForEachReader(): void
    {
        $view = $this->create(Persona::ADMIN, ['name' => 'All nodes', 'resourceClass' => Node::class, 'shared' => true]);

        $chrooted = $this->get(Persona::EDITOR_CHROOTED, $view['@id']);
        $admin = $this->get(Persona::ADMIN, $view['@id']);

        self::assertSame('available', $chrooted['status']);
        self::assertSame(4, $chrooted['count']);
        self::assertGreaterThan(4, $admin['count']);
        self::assertFalse($chrooted['mine']);
        self::assertTrue($admin['mine']);
        self::assertStringNotContainsString((string) $admin['count'], json_encode(array_diff_key($chrooted, ['id' => 0, '@id' => 0, 'createdAt' => 0, 'updatedAt' => 0]), \JSON_THROW_ON_ERROR));
    }

    public function testViewsAndSignalsHaveNoEtag(): void
    {
        // Their count, status and signal change without any write: If-Match would fail spuriously.
        $view = $this->create(Persona::ADMIN, ['name' => 'Etag', 'resourceClass' => Node::class]);
        $response = self::createClient()->request('PUT', $view['@id'], [
            'auth_bearer' => self::personaApiToken(Persona::ADMIN)['secret'],
            'headers' => ['If-Match' => '"stale"'],
            'json' => ['name' => 'Etag again', 'resourceClass' => Node::class],
        ]);
        self::assertResponseStatusCodeSame(200);
        self::assertArrayNotHasKey('etag', $response->getHeaders());
    }

    public function testViewIsSavedNormalized(): void
    {
        $view = $this->create(Persona::EDITOR, [
            'name' => ' Drafts ',
            'resourceClass' => Node::class,
            'filters' => ['status' => 'draft', 'visible' => true, 'order' => ['nodeName' => 'desc'], 'page' => 2, 'itemsPerPage' => 5],
            'display' => ['mode' => 'grid'],
        ]);

        self::assertSame('Drafts', $view['name']);
        self::assertNull($view['operation']);
        self::assertFalse($view['shared']);
        self::assertSame(['order' => ['nodeName' => 'desc'], 'status' => ['draft'], 'visible' => 'true'], $view['filters']);
        self::assertSame(['mode' => 'grid'], $view['display']);
        // Count and status are only evaluated on the item.
        self::assertNull($view['count']);

        $item = $this->get(Persona::EDITOR, $view['@id']);
        self::assertSame('available', $item['status']);
        self::assertIsInt($item['count']);
    }

    public function testVariantIsStoredByItsShortName(): void
    {
        $view = $this->create(Persona::EDITOR, ['name' => 'Missing English', 'resourceClass' => Node::class, 'operation' => 'missing_translations', 'filters' => ['locale' => 'en']]);

        self::assertSame('missing_translations', $view['operation']);
        self::assertSame('missing_translations', self::connection()->fetchOne('SELECT operation FROM api_views WHERE id = ?', [$view['id']]));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidProvider(): iterable
    {
        yield 'unknown filter' => [['filters' => ['unknown' => 'x']], 'filters[unknown]'];
        yield 'filter of another listing' => [['filters' => ['mimeType' => 'image']], 'filters[mimeType]'];
        yield 'nested value' => [['filters' => ['search' => ['a' => ['b']]]], 'filters[search]'];
        yield 'unknown order field' => [['filters' => ['order' => ['secret' => 'asc']]], 'filters[order]'];
        yield 'value refused by the listing' => [['filters' => ['status' => 'unknown']], 'filters'];
        yield 'unknown under' => [['filters' => ['under' => (string) \PHP_INT_MAX]], 'filters'];
        yield 'unknown missing locale' => [['filters' => ['missingLocale' => 'xx']], 'filters'];
        yield 'unknown parent' => [['filters' => ['parent' => (string) \PHP_INT_MAX]], 'filters'];
        yield 'unknown resource class' => [['resourceClass' => 'App\Unknown'], ''];
        yield 'blank name' => [['name' => ' '], 'name'];
        yield 'display list' => [['display' => ['a', 'b']], 'display'];
        yield 'display too large' => [['display' => ['blob' => str_repeat('a', 16384)]], 'display'];
    }

    /**
     * @dataProvider invalidProvider
     *
     * @param array<string, mixed> $body
     */
    public function testInvalidViewIsRefused(array $body, string $path): void
    {
        $response = self::createClient()->request('POST', '/api/admin/views', [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
            'json' => [...['name' => 'Invalid', 'resourceClass' => Node::class], ...$body],
        ]);

        // An unknown listing is not granted: refused by the CREATE vote.
        if ('' === $path) {
            self::assertResponseStatusCodeSame(403);
        } else {
            self::assertResponseStatusCodeSame(422);
            self::assertContains($path, array_column($response->toArray(false)['violations'], 'propertyPath'));
        }
        self::assertSame(0, (int) self::connection()->fetchOne('SELECT COUNT(*) FROM api_views'));
    }

    /**
     * A filter on a node out of the chroot is refused when saved, as an unknown node, and makes a shared view
     * unavailable to the chrooted reader.
     *
     * @testWith ["parent"]
     *           ["under"]
     */
    public function testReferenceOutOfTheChroot(string $filter): void
    {
        $nodeRepository = self::getContainer()->get(NodeRepository::class);
        self::assertInstanceOf(NodeRepository::class, $nodeRepository);
        $outside = $nodeRepository->findOneBy(['nodeName' => 'page-level-1']);
        self::assertInstanceOf(Node::class, $outside);
        $body = ['name' => 'Children', 'resourceClass' => Node::class, 'filters' => [$filter => (string) $outside->getId()], 'shared' => true];

        $response = self::createClient()->request('POST', '/api/admin/views', [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR_CHROOTED)['secret'],
            'json' => [...$body, 'shared' => false],
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('A filter references an item that does not exist or that you cannot read.', $response->toArray(false)['violations'][0]['message']);

        $view = $this->create(Persona::ADMIN, $body);
        $chrooted = $this->get(Persona::EDITOR_CHROOTED, $view['@id']);
        self::assertSame('unavailable', $chrooted['status']);
        self::assertNull($chrooted['count']);
        self::assertSame('available', $this->get(Persona::ADMIN, $view['@id'])['status']);
    }

    public function testVisibility(): void
    {
        $personal = $this->create(Persona::EDITOR, ['name' => 'Mine', 'resourceClass' => Node::class]);
        $shared = $this->create(Persona::ADMIN, ['name' => 'Team nodes', 'resourceClass' => Node::class, 'shared' => true]);
        $documents = $this->create(Persona::ADMIN, ['name' => 'Team documents', 'resourceClass' => Document::class, 'shared' => true]);

        // Another user's personal view is not revealed.
        self::createClient()->request('GET', $personal['@id'], ['auth_bearer' => self::personaApiToken(Persona::ADMIN)['secret']]);
        self::assertResponseStatusCodeSame(404);
        // A shared view of a listing the reader may not read is not revealed either.
        self::createClient()->request('GET', $shared['@id'], ['auth_bearer' => self::personaApiToken(Persona::BACKEND_MINIMAL)['secret']]);
        self::assertResponseStatusCodeSame(404);

        self::assertSame(['Mine', 'Team documents', 'Team nodes'], $this->names(Persona::EDITOR));
        self::assertSame(['Team documents', 'Team nodes'], $this->names(Persona::ADMIN));
        self::assertSame([], $this->names(Persona::BACKEND_MINIMAL));
        self::assertSame(['Mine'], $this->names(Persona::EDITOR, '?shared=false'));
        self::assertSame([$documents['name']], $this->names(Persona::EDITOR, '?resourceClass='.urlencode(Document::class)));
    }

    public function testSharingNeedsTheRole(): void
    {
        $editor = self::personaApiToken(Persona::EDITOR)['secret'];

        self::createClient()->request('POST', '/api/admin/views', ['auth_bearer' => $editor, 'json' => ['name' => 'Team', 'resourceClass' => Node::class, 'shared' => true]]);
        self::assertResponseStatusCodeSame(403);

        $personal = $this->create(Persona::EDITOR, ['name' => 'Mine', 'resourceClass' => Node::class]);
        self::createClient()->request('PUT', $personal['@id'], ['auth_bearer' => $editor, 'json' => ['name' => 'Mine', 'resourceClass' => Node::class, 'shared' => true]]);
        self::assertResponseStatusCodeSame(403);

        // Shared views are managed by their owner or ROLE_ACCESS_SHARED_VIEWS, not by their other readers.
        $shared = $this->create(Persona::ADMIN, ['name' => 'Team', 'resourceClass' => Node::class, 'shared' => true]);
        self::createClient()->request('PUT', $shared['@id'], ['auth_bearer' => $editor, 'json' => ['name' => 'Renamed', 'resourceClass' => Node::class, 'shared' => true]]);
        self::assertResponseStatusCodeSame(403);
        self::createClient()->request('DELETE', $shared['@id'], ['auth_bearer' => $editor]);
        self::assertResponseStatusCodeSame(403);

        $response = self::createClient()->request('PUT', $shared['@id'], [
            'auth_bearer' => self::personaApiToken(Persona::SUPERADMIN)['secret'],
            'json' => ['name' => 'Renamed', 'resourceClass' => Node::class, 'shared' => true, 'filters' => ['visible' => 'true']],
        ]);
        self::assertResponseIsSuccessful();
        self::assertSame('Renamed', $response->toArray()['name']);
        // The owner is kept.
        self::assertFalse($response->toArray()['mine']);
        self::assertTrue($this->get(Persona::ADMIN, $shared['@id'])['mine']);
    }

    public function testDelete(): void
    {
        $view = $this->create(Persona::EDITOR, ['name' => 'Mine', 'resourceClass' => Node::class]);

        self::createClient()->request('DELETE', $view['@id'], ['auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret']]);

        self::assertResponseStatusCodeSame(204);
        self::assertSame(0, (int) self::connection()->fetchOne('SELECT COUNT(*) FROM api_views'));
    }

    public function testReadOnlyTokenOnlyChecks(): void
    {
        $readOnly = self::personaApiToken(Persona::EDITOR, true)['secret'];
        $view = $this->create(Persona::EDITOR, ['name' => 'Mine', 'resourceClass' => Node::class]);
        $body = ['name' => 'Drafts', 'resourceClass' => Node::class, 'filters' => ['status' => ['draft']]];

        self::createClient()->request('POST', '/api/admin/views', ['auth_bearer' => $readOnly, 'json' => $body]);
        self::assertResponseStatusCodeSame(403);
        self::createClient()->request('PUT', $view['@id'], ['auth_bearer' => $readOnly, 'json' => $body]);
        self::assertResponseStatusCodeSame(403);
        self::createClient()->request('DELETE', $view['@id'], ['auth_bearer' => $readOnly]);
        self::assertResponseStatusCodeSame(403);

        $response = self::createClient()->request('POST', '/api/admin/views?dryRun=1', ['auth_bearer' => $readOnly, 'json' => $body]);
        self::assertResponseIsSuccessful();
        self::assertSame(['from' => null, 'to' => ['status' => ['draft']]], $response->toArray()['changes']['views/new/filters']);
        $response = self::createClient()->request('PUT', $view['@id'].'?dryRun=1', ['auth_bearer' => $readOnly, 'json' => $body]);
        self::assertResponseIsSuccessful();
        self::assertSame(['from' => 'Mine', 'to' => 'Drafts'], $response->toArray()['changes']['views/'.$view['id'].'/name']);
        self::createClient()->request('DELETE', $view['@id'].'?dryRun=1', ['auth_bearer' => $readOnly]);
        self::assertResponseIsSuccessful();
        self::createClient()->request('POST', '/api/admin/views?dryRun=1', ['auth_bearer' => $readOnly, 'json' => [...$body, 'filters' => ['unknown' => 'x']]]);
        self::assertResponseStatusCodeSame(422);

        self::assertSame([['name' => 'Mine']], self::connection()->fetchAllAssociative('SELECT name FROM api_views'));
    }

    /**
     * A view whose listing is no longer registered stays, unavailable, and can still be deleted by its owner.
     */
    public function testViewOfAnUnregisteredListingIsUnavailable(): void
    {
        $view = $this->create(Persona::ADMIN, ['name' => 'Team', 'resourceClass' => Node::class, 'shared' => true]);
        self::connection()->update('api_views', ['resource_class' => 'App\Entity\Removed'], ['id' => $view['id']]);

        $item = $this->get(Persona::ADMIN, $view['@id']);
        self::assertSame('unavailable', $item['status']);
        self::assertNull($item['count']);

        // Neither listed nor readable by the other users, but its owner can still delete it.
        self::assertSame([], $this->names(Persona::SUPERADMIN));
        self::createClient()->request('DELETE', $view['@id'], ['auth_bearer' => self::personaApiToken(Persona::ADMIN)['secret']]);
        self::assertResponseStatusCodeSame(204);
    }

    /**
     * Deleting a user keeps their shared views without owner; their personal views are no longer granted to
     * anyone, then purged.
     */
    public function testOwnerDeletion(): void
    {
        $user = new User();
        $user->setUsername('views_'.bin2hex(random_bytes(4)));
        $user->setEmail($user->getUsername().'@example.test');
        $user->setUserRoles(['ROLE_BACKEND_USER']);
        $user->setPlainPassword('Some-Very-Strong-Password-42!');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $em->persist($user);
        $em->flush();
        $shared = $this->create(Persona::ADMIN, ['name' => 'Team', 'resourceClass' => Node::class, 'shared' => true]);
        $personal = $this->create(Persona::ADMIN, ['name' => 'Mine', 'resourceClass' => Node::class]);
        self::connection()->executeStatement('UPDATE api_views SET owner_id = ?', [$user->getId()]);

        self::connection()->delete('users', ['id' => $user->getId()]);

        self::assertSame(2, (int) self::connection()->fetchOne('SELECT COUNT(*) FROM api_views WHERE owner_id IS NULL'));
        self::assertFalse($this->get(Persona::ADMIN, $shared['@id'])['mine']);
        self::createClient()->request('GET', $personal['@id'], ['auth_bearer' => self::personaApiToken(Persona::SUPERADMIN)['secret']]);
        self::assertResponseStatusCodeSame(404);

        $repository = self::getContainer()->get(ViewRepository::class);
        self::assertInstanceOf(ViewRepository::class, $repository);
        self::assertSame(1, $repository->deleteOwnerlessPersonal());
        self::assertSame([['name' => 'Team']], self::connection()->fetchAllAssociative('SELECT name FROM api_views'));
    }

    /**
     * @return iterable<string, array{Persona, class-string, string|null, array<string, mixed>, string, string}>
     */
    public static function itemsParityProvider(): iterable
    {
        foreach ([Persona::EDITOR, Persona::EDITOR_CHROOTED, Persona::ADMIN] as $persona) {
            yield 'nodes '.$persona->value => [$persona, Node::class, null, ['status' => ['draft', 'published'], 'order' => ['nodeName' => 'desc']], '/api/admin/nodes', 'id'];
            yield 'untranslated nodes by title '.$persona->value => [$persona, Node::class, null, ['locale' => 'en', 'website' => ['yes', 'no', 'none'], 'missingLocale' => 'fr', 'order' => ['title' => 'desc']], '/api/admin/nodes', 'id'];
            yield 'documents '.$persona->value => [$persona, Document::class, null, ['mimeType' => 'image'], '/api/admin/documents', 'id'];
            yield 'missing translations '.$persona->value => [$persona, Node::class, 'missing_translations', ['locale' => 'fr'], '/api/admin/reports/missing_translations', 'node'];
        }
    }

    /**
     * The items of a view are the collection of its listing, filtered as the view, for the reader.
     *
     * @dataProvider itemsParityProvider
     *
     * @param class-string         $resourceClass
     * @param array<string, mixed> $filters
     */
    public function testItemsMatchTheCollection(Persona $persona, string $resourceClass, ?string $operation, array $filters, string $collection, string $idKey): void
    {
        $view = $this->create($persona, ['name' => 'Parity', 'resourceClass' => $resourceClass, 'operation' => $operation, 'filters' => $filters]);

        $items = $this->get($persona, $view['@id'].'/items?itemsPerPage=3&page=2');
        $expected = $this->get($persona, $collection.'?itemsPerPage=3&page=2&'.http_build_query($filters));

        self::assertSame($expected['hydra:totalItems'], $items['hydra:totalItems']);
        self::assertSame(array_column($expected['hydra:member'], $idKey), array_column($items['hydra:member'], 'id'));
        foreach ($items['hydra:member'] as $item) {
            self::assertIsString($item['label']);
        }
    }

    public function testItemsRights(): void
    {
        $personal = $this->create(Persona::EDITOR, ['name' => 'Mine', 'resourceClass' => Node::class]);

        self::createClient()->request('GET', $personal['@id'].'/items');
        self::assertProblemJson(401);
        // Another user's personal view is not revealed.
        self::createClient()->request('GET', $personal['@id'].'/items', ['auth_bearer' => self::personaApiToken(Persona::ADMIN)['secret']]);
        self::assertResponseStatusCodeSame(404);
        self::createClient()->request('GET', '/api/admin/views/'.\PHP_INT_MAX.'/items', ['auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret']]);
        self::assertResponseStatusCodeSame(404);

        // The owner of a view whose listing is no longer registered may read the view, not its items.
        self::connection()->update('api_views', ['resource_class' => 'App\Entity\Removed'], ['id' => $personal['id']]);
        self::createClient()->request('GET', $personal['@id'].'/items', ['auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret']]);
        self::assertResponseStatusCodeSame(403);
    }

    /**
     * Project listing of the dev app (App\Admin\PositionedPageUserListing): ROLE_ACCESS_USERS.
     */
    public function testProjectListing(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $page = $em->getRepository(NSPage::class)->findOneBy([]);
        self::assertInstanceOf(NSPage::class, $page);
        $pageUser = (new PositionedPageUser())->setNodeSource($page)->setUser(self::persona(Persona::USER_MANAGER));
        $em->persist($pageUser);
        $em->flush();
        $userManager = self::personaApiToken(Persona::USER_MANAGER)['secret'];
        $editor = self::personaApiToken(Persona::EDITOR)['secret'];

        try {
            $response = self::createClient()->request('GET', '/api/admin/listings?itemsPerPage=100', ['auth_bearer' => $userManager]);
            self::assertContains(PositionedPageUser::class, array_column($response->toArray()['hydra:member'], 'key'));
            $view = $this->create(Persona::USER_MANAGER, ['name' => 'Page users', 'resourceClass' => PositionedPageUser::class]);
            $total = (int) self::connection()->fetchOne('SELECT COUNT(*) FROM positioned_page_user');
            self::assertSame($total, $this->get(Persona::USER_MANAGER, $view['@id'])['count']);
            $items = $this->get(Persona::USER_MANAGER, $view['@id'].'/items?itemsPerPage=100');
            self::assertSame($total, $items['hydra:totalItems']);
            self::assertContains($pageUser->getId(), array_column($items['hydra:member'], 'id'));

            // Without ROLE_ACCESS_USERS: left out of the catalogue, refused.
            $response = self::createClient()->request('GET', '/api/admin/listings?itemsPerPage=100', ['auth_bearer' => $editor]);
            self::assertNotContains(PositionedPageUser::class, array_column($response->toArray()['hydra:member'], 'key'));
            self::createClient()->request('POST', '/api/admin/views', ['auth_bearer' => $editor, 'json' => ['name' => 'Page users', 'resourceClass' => PositionedPageUser::class]]);
            self::assertResponseStatusCodeSame(403);
            self::connection()->update('api_views', ['owner_id' => self::persona(Persona::EDITOR)->getId()], ['id' => $view['id']]);
            self::createClient()->request('GET', $view['@id'].'/items', ['auth_bearer' => $editor]);
            self::assertResponseStatusCodeSame(403);
        } finally {
            self::connection()->delete('positioned_page_user', ['id' => $pageUser->getId()]);
        }
    }

    /**
     * A user owns at most MAX_VIEWS_PER_USER views: one more is a 422 (dry run included), deleting one frees a slot.
     */
    public function testViewsPerUserAreCapped(): void
    {
        $connection = self::connection();
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $ownerId = self::persona(Persona::EDITOR)->getId();
        for ($i = 0; $i < ViewManager::MAX_VIEWS_PER_USER; ++$i) {
            $connection->insert('api_views', [
                'name' => 'View '.$i, 'resource_class' => Node::class, 'filters' => '{}', 'shared' => 0,
                'owner_id' => $ownerId, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        $body = ['name' => 'One more', 'resourceClass' => Node::class];

        foreach (['/api/admin/views', '/api/admin/views?dryRun=1'] as $uri) {
            $response = self::createClient()->request('POST', $uri, ['auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'], 'json' => $body]);
            self::assertProblemJson(422);
            self::assertStringContainsString('maximum', $response->toArray(false)['violations'][0]['message'] ?? '');
        }
        self::assertSame(ViewManager::MAX_VIEWS_PER_USER, (int) $connection->fetchOne('SELECT COUNT(*) FROM api_views'));
        // Another user is not affected.
        $this->create(Persona::ADMIN, $body);

        $connection->executeStatement('DELETE FROM api_views WHERE owner_id = ? AND name = ?', [$ownerId, 'View 0']);
        $this->create(Persona::EDITOR, $body);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function create(Persona $persona, array $body): array
    {
        $response = self::createClient()->request('POST', '/api/admin/views', [
            'auth_bearer' => self::personaApiToken($persona)['secret'],
            'json' => $body,
        ]);
        self::assertResponseStatusCodeSame(201, $response->getContent(false));

        return $response->toArray();
    }

    /**
     * @return array<string, mixed>
     */
    private function get(Persona $persona, string $iri): array
    {
        $response = self::createClient()->request('GET', $iri, ['auth_bearer' => self::personaApiToken($persona)['secret']]);
        self::assertResponseIsSuccessful();

        return $response->toArray();
    }

    /**
     * @return list<string>
     */
    private function names(Persona $persona, string $query = ''): array
    {
        $response = self::createClient()->request('GET', '/api/admin/views'.$query, ['auth_bearer' => self::personaApiToken($persona)['secret']]);
        self::assertResponseIsSuccessful();

        return array_column($response->toArray()['hydra:member'], 'name');
    }

    private static function connection(): Connection
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
