<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\GeneratedEntity\NSPage;
use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\ApiBundle\Token\ApiTokenIssuer;
use RZ\Roadiz\ApiBundle\Token\ApiTokenOrigin;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use Zenstruck\Foundry\Test\Factories;

/**
 * `POST /api/admin/nodes/{id}/realms`, `DELETE /api/admin/nodes/{id}/realms/{realmNode}` (NodeRealmManager,
 * EDIT_REALMS) and `stackTypes` in `PATCH /api/admin/nodes/{id}` (NodeUpdater, EDIT_SETTING): the node is read as the
 * node item (404 outside the chroot), which lists its `realms` and `stackTypes`.
 */
final class NodeRealmsStackTypesTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    /** @var list<int> */
    private array $users = [];
    /** @var list<int> */
    private array $nodes = [];
    /** @var list<int> */
    private array $realms = [];
    private int $maxLogId = 0;

    #[\Override]
    protected function setUp(): void
    {
        $this->maxLogId = (int) $this->em()->getConnection()->fetchOne('SELECT COALESCE(MAX(id), 0) FROM log');
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        // Users first (their chroot is one of the nodes), then children before their parents.
        foreach ([
            ...array_map(fn (int $id) => [User::class, $id], $this->users),
            ...array_map(fn (int $id) => [Node::class, $id], array_reverse($this->nodes)),
            ...array_map(fn (int $id) => [Realm::class, $id], $this->realms),
        ] as [$class, $id]) {
            $entity = $em->find($class, $id);
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }
        $em->getConnection()->executeStatement('DELETE FROM log WHERE id > ?', [$this->maxLogId]);

        parent::tearDown();
    }

    public function testJoinInheritAndLeaveRealms(): void
    {
        $parent = $this->createNode('Article');
        $child = $this->createNode('Article', $parent);
        $realm = $this->createRealm();
        $uri = '/api/admin/nodes/'.$parent.'/realms';

        self::assertSame([], $this->get('/api/admin/nodes/'.$parent, Persona::ADMIN)['realms']);
        $item = $this->post($uri, Persona::ADMIN, ['realm' => $realm]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(['id', 'realm', 'name', 'inheritanceType'], array_keys($item['realms'][0]));
        self::assertSame([[$realm, 'root']], array_map(fn (array $realm) => [$realm['realm'], $realm['inheritanceType']], $item['realms']));
        $realmNode = $item['realms'][0]['id'];

        // Its descendants inherit it at once.
        $inherited = $this->get('/api/admin/nodes/'.$child, Persona::ADMIN)['realms'];
        self::assertSame([[$realm, 'auto']], array_map(fn (array $realm) => [$realm['realm'], $realm['inheritanceType']], $inherited));

        $this->post($uri, Persona::ADMIN, ['realm' => $realm]);
        self::assertProblemJson(422);
        $this->post('/api/admin/nodes/'.$child.'/realms', Persona::ADMIN, ['realm' => $this->createRealm(), 'inheritanceType' => 'auto']);
        self::assertProblemJson(422);
        $this->post($uri, Persona::ADMIN, ['realm' => 999999999]);
        self::assertProblemJson(404);

        // A realm node is looked up among those of the node.
        $this->delete('/api/admin/nodes/'.$this->createNode('Article').'/realms/'.$realmNode, Persona::ADMIN);
        self::assertProblemJson(404);
        $this->delete($uri.'/'.$realmNode, Persona::ADMIN);
        self::assertResponseStatusCodeSame(204);
        self::assertSame([], $this->get('/api/admin/nodes/'.$parent, Persona::ADMIN)['realms']);
    }

    public function testRealmRightsReadOnlyTokensAndChroot(): void
    {
        $node = $this->createNode('Article');
        $realm = $this->createRealm();
        $uri = '/api/admin/nodes/'.$node.'/realms';

        // EDIT_REALMS needs ROLE_ACCESS_REALM_NODES.
        $this->post($uri, Persona::EDITOR, ['realm' => $realm]);
        self::assertProblemJson(403);
        $this->post($uri, Persona::ADMIN, ['realm' => $realm], readOnly: true);
        self::assertProblemJson(403);
        $result = $this->post($uri.'?dryRun=1', Persona::ADMIN, ['realm' => $realm], readOnly: true);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['nodes/'.$node.'/realms/'.$realm => ['from' => null, 'to' => 'root']], $result['changes']);
        self::assertSame([], $this->get('/api/admin/nodes/'.$node, Persona::ADMIN)['realms']);

        $chroot = $this->createNode('Article');
        $inside = $this->createNode('Article', $chroot);
        $secret = $this->createUser(['ROLE_ACCESS_NODES', 'ROLE_ACCESS_REALM_NODES'], $chroot);
        $this->post($uri, $secret, ['realm' => $realm]);
        self::assertProblemJson(404);
        $this->post('/api/admin/nodes/'.$inside.'/realms', $secret, ['realm' => $realm]);
        self::assertResponseStatusCodeSame(201);

        // If-Match is the ETag of the node item, which lists its realms.
        $etag = $this->etag('/api/admin/nodes/'.$node);
        $this->post($uri, Persona::ADMIN, ['realm' => $realm], headers: ['If-Match' => '"stale"']);
        self::assertProblemJson(412);
        $this->post($uri, Persona::ADMIN, ['realm' => $realm], headers: ['If-Match' => $etag]);
        self::assertResponseStatusCodeSame(201);
        self::assertNotSame($etag, $this->etag('/api/admin/nodes/'.$node));
    }

    public function testStackTypesArePatchedWithTheSettings(): void
    {
        $node = $this->createNode('Article');
        $uri = '/api/admin/nodes/'.$node;

        self::assertSame([], $this->get($uri, Persona::ADMIN)['stackTypes']);
        $item = $this->patch($uri, Persona::ADMIN, ['stackTypes' => ['Page', 'Article', 'Page']]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['Article', 'Page'], $item['stackTypes']);

        // An unknown node-type is a 422, and nothing of the patch is saved.
        $this->patch($uri, Persona::ADMIN, ['ttl' => 42, 'stackTypes' => ['Page', 'Unknown']]);
        self::assertSame(['stackTypes[1]'], array_column(self::assertProblemJson(422)['violations'] ?? [], 'propertyPath'));
        $this->patch($uri, Persona::ADMIN, ['stackTypes' => ['Page', 12]]);
        self::assertProblemJson(422);
        $unchanged = $this->get($uri, Persona::ADMIN);
        self::assertSame(['Article', 'Page'], $unchanged['stackTypes']);
        self::assertNotSame(42, $unchanged['ttl']);

        // The settings right, as the back-office stack types form, only when they change: the item sent back with
        // another change keeps them.
        $this->patch($uri, Persona::EDITOR, ['stackTypes' => []]);
        self::assertProblemJson(403);
        $item = $this->patch($uri, Persona::PUBLISHER, [...$unchanged, 'visible' => false, 'stackTypes' => ['Page', 'Article']]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([false, ['Article', 'Page']], [$item['visible'], $item['stackTypes']]);
        $this->patch($uri, Persona::ADMIN, ['stackTypes' => [NSPage::class]]);
        self::assertSame(['stackTypes[0]'], array_column(self::assertProblemJson(422)['violations'] ?? [], 'propertyPath'));
        $result = $this->patch($uri.'?dryRun=1', Persona::ADMIN, ['stackTypes' => ['Page']], readOnly: true);
        self::assertSame(['nodes/'.$node.'/stackTypes' => ['from' => ['Article', 'Page'], 'to' => ['Page']]], $result['changes']);

        $item = $this->patch($uri, Persona::ADMIN, ['ttl' => 42, 'stackTypes' => []]);
        self::assertSame([[], 42], [$item['stackTypes'], $item['ttl']]);
    }

    /**
     * @return array<string, mixed>
     */
    private function get(string $uri, Persona $persona): array
    {
        $this->em()->clear();

        return self::createClient()->request('GET', $uri, [
            'auth_bearer' => self::personaApiToken($persona)['secret'],
            'headers' => ['Accept' => 'application/json'],
        ])->toArray(false);
    }

    private function etag(string $uri): string
    {
        $this->em()->clear();
        $response = self::createClient()->request('GET', $uri, ['auth_bearer' => self::personaApiToken(Persona::ADMIN)['secret']]);
        self::assertResponseIsSuccessful();

        return $response->getHeaders()['etag'][0] ?? '';
    }

    /**
     * @param Persona|string        $persona a persona, or a personal token secret
     * @param array<string, mixed>  $body
     * @param array<string, string> $headers
     *
     * @return array<string, mixed>
     */
    private function post(string $uri, Persona|string $persona, array $body, bool $readOnly = false, array $headers = []): array
    {
        $this->em()->clear();

        return self::createClient()->request('POST', $uri, [
            'auth_bearer' => $persona instanceof Persona ? self::personaApiToken($persona, $readOnly)['secret'] : $persona,
            'headers' => ['Accept' => 'application/json', ...$headers],
            'json' => $body,
        ])->toArray(false);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function patch(string $uri, Persona $persona, array $body, bool $readOnly = false): array
    {
        $this->em()->clear();

        return self::createClient()->request('PATCH', $uri, [
            'auth_bearer' => self::personaApiToken($persona, $readOnly)['secret'],
            'headers' => ['Accept' => 'application/json', 'Content-Type' => 'application/merge-patch+json'],
            'body' => json_encode((object) $body, \JSON_THROW_ON_ERROR),
        ])->toArray(false);
    }

    private function delete(string $uri, Persona $persona): void
    {
        $this->em()->clear();
        self::createClient()->request('DELETE', $uri, [
            'auth_bearer' => self::personaApiToken($persona)['secret'],
            'headers' => ['Accept' => 'application/json'],
        ])->getStatusCode();
    }

    private function createRealm(): int
    {
        $realm = (new Realm())->setName('API realm '.uniqid())->setType(RealmInterface::TYPE_ROLE)->setRole('ROLE_API_REALM_TEST');
        $this->em()->persist($realm);
        $this->em()->flush();
        $this->realms[] = (int) $realm->getId();

        return (int) $realm->getId();
    }

    /**
     * @param list<string> $roles
     *
     * @return string personal token secret
     */
    private function createUser(array $roles, ?int $chroot = null): string
    {
        $user = new User();
        $user->setUsername('node-realms-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_BACKEND_USER', ...$roles]);
        $user->setEnabled(true);
        $user->setChroot(null !== $chroot ? $this->em()->find(Node::class, $chroot) : null);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->users[] = (int) $user->getId();

        return static::getContainer()->get(ApiTokenIssuer::class)->issue($user, 'node realms test', ApiTokenOrigin::CONSOLE, false)['secret'];
    }

    private function createNode(string $nodeType, ?int $parent = null): int
    {
        $container = static::getContainer();
        $type = $container->get(NodeTypes::class)->get($nodeType);
        self::assertNotNull($type);
        $source = $container->get(UniqueNodeGenerator::class)->generate(
            nodeType: $type,
            translation: $this->translation('en'),
            parent: null !== $parent ? $this->em()->find(Node::class, $parent) : null,
            flush: true,
        );
        $id = (int) $source->getNode()->getId();
        $this->nodes[] = $id;

        return $id;
    }

    private function translation(string $locale): Translation
    {
        $translation = $this->em()->getRepository(Translation::class)->findOneBy(['locale' => $locale]);
        self::assertInstanceOf(Translation::class, $translation);

        return $translation;
    }

    private function em(): EntityManagerInterface
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }
}
