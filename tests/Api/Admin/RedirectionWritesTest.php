<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\ApiBundle\Token\ApiTokenIssuer;
use RZ\Roadiz\ApiBundle\Token\ApiTokenOrigin;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\Redirection;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * Redirection writes (RedirectionManager) and `POST /api/admin/redirections/bulk/delete`: the redirection is read as
 * its item (404 unless readable), a target node-source must be readable (404), then the service votes and validates.
 */
final class RedirectionWritesTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    private string $token;
    /** @var list<int> */
    private array $nodes = [];
    /** @var list<int> */
    private array $users = [];
    private int $maxLogId = 0;

    #[\Override]
    protected function setUp(): void
    {
        $this->token = 'api-redirw-'.substr(md5(uniqid('', true)), 0, 10);
        $this->maxLogId = (int) $this->em()->getConnection()->fetchOne('SELECT COALESCE(MAX(id), 0) FROM log');
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        $connection = $em->getConnection();
        $connection->executeStatement('DELETE FROM redirections WHERE query LIKE ?', ['/'.$this->token.'%']);
        foreach ($this->users as $id) {
            if (null !== $user = $em->find(User::class, $id)) {
                $em->remove($user);
                $em->flush();
            }
        }
        foreach (array_reverse($this->nodes) as $id) {
            if (null !== $node = $em->find(Node::class, $id)) {
                $em->remove($node);
                $em->flush();
            }
        }
        $connection->executeStatement('DELETE FROM log WHERE id > ?', [$this->maxLogId]);

        parent::tearDown();
    }

    public function testCreatesUpdatesAndDeletesWithEtag(): void
    {
        $node = $this->createNode();
        $response = $this->send('POST', '/api/admin/redirections', Persona::ADMIN, ['query' => ' /'.$this->token.'-a ', 'redirectUri' => 'https://example.com', 'type' => 302]);
        self::assertResponseStatusCodeSame(201);
        $created = $response->toArray();
        self::assertSame(['/'.$this->token.'-a', 'https://example.com', 302, null], [$created['query'], $created['redirectUri'], $created['type'], $created['redirectNodeSource']]);
        $uri = '/api/admin/redirections/'.$created['id'];
        $etag = $this->etag($uri);

        // Following the redirection does not change its ETag.
        $this->em()->getConnection()->executeStatement('UPDATE redirections SET use_count = 5, updated_at = ? WHERE id = ?', ['2030-01-01 00:00:00', $created['id']]);
        self::assertSame($etag, $this->etag($uri));

        $response = $this->send('PATCH', $uri, Persona::ADMIN, ['redirectUri' => '', 'redirectNodeSource' => $this->sourceId($node), 'id' => 0], ['If-Match' => $etag]);
        self::assertResponseStatusCodeSame(200);
        $item = $response->toArray();
        self::assertSame([null, 302, 5], [$item['redirectUri'], $item['type'], $item['useCount']]);
        self::assertSame(['id' => $this->sourceId($node), 'node' => $node, 'locale' => 'en', 'accessible' => true], array_diff_key($item['redirectNodeSource'], ['label' => true]));
        self::assertSame($this->etag($uri), $response->getHeaders()['etag'][0] ?? null);

        $this->send('PATCH', $uri, Persona::ADMIN, ['type' => 301], ['If-Match' => $etag]);
        self::assertProblemJson(412);

        $this->send('PATCH', $uri, Persona::ADMIN, ['type' => null, 'query' => 3, 'redirectNodeSource' => 'x']);
        self::assertProblemJson(422);
        $this->send('PATCH', $uri, Persona::ADMIN, ['redirectNodeSource' => 'x']);
        self::assertSame(['redirectNodeSource'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));
        $this->send('PATCH', $uri, Persona::ADMIN, ['redirectNodeSource' => 999999999]);
        self::assertProblemJson(404);
        self::assertSame(['type' => 301, 'redirectNodeSource' => null], array_intersect_key($this->send('PATCH', $uri, Persona::ADMIN, ['type' => 301, 'redirectNodeSource' => null])->toArray(), ['type' => 1, 'redirectNodeSource' => 1]));

        $this->send('DELETE', $uri, Persona::ADMIN);
        self::assertResponseStatusCodeSame(204);
        self::assertNull($this->em()->find(Redirection::class, $created['id']));
    }

    public function testServiceRulesAreViolations(): void
    {
        $this->createRedirection('used');

        foreach ([
            [['query' => '/'.$this->token.'-used'], 'query'],
            [['query' => '  '], 'query'],
            [['query' => '/'.$this->token.str_repeat('a', 256)], 'query'],
            [['query' => '/'.$this->token.'-type', 'type' => 303], 'type'],
            [['query' => '/'.$this->token.'-uri', 'redirectUri' => str_repeat('a', 2049)], 'redirectUri'],
        ] as [$body, $path]) {
            $this->send('POST', '/api/admin/redirections', Persona::ADMIN, $body);
            self::assertContains($path, array_column(self::assertProblemJson(422)['violations'], 'propertyPath'), json_encode($body, \JSON_THROW_ON_ERROR));
        }
        $this->send('POST', '/api/admin/redirections', Persona::ADMIN, ['query' => '/'.$this->token.'-node', 'redirectNodeSource' => 999999999]);
        self::assertProblemJson(404);

        // Without ROLE_ACCESS_REDIRECTIONS.
        $this->send('POST', '/api/admin/redirections', Persona::EDITOR, ['query' => '/'.$this->token.'-denied']);
        self::assertProblemJson(403);
        $this->send('DELETE', '/api/admin/redirections/'.$this->createRedirection('kept'), Persona::EDITOR);
        self::assertProblemJson(404);
    }

    public function testReadOnlyTokenMayOnlyDryRun(): void
    {
        $this->send('POST', '/api/admin/redirections', Persona::ADMIN, ['query' => '/'.$this->token.'-ro'], readOnly: true);
        self::assertProblemJson(403);

        $result = $this->send('POST', '/api/admin/redirections?dryRun=1', Persona::ADMIN, ['query' => '/'.$this->token.'-ro'], readOnly: true)->toArray();
        self::assertResponseStatusCodeSame(200);
        self::assertSame([
            'redirections/new/query' => ['from' => null, 'to' => '/'.$this->token.'-ro'],
            'redirections/new/type' => ['from' => null, 'to' => 301],
        ], $result['changes']);
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM redirections WHERE query = ?', ['/'.$this->token.'-ro']));

        $id = $this->createRedirection('kept');
        $this->send('DELETE', '/api/admin/redirections/'.$id.'?dryRun=1', Persona::ADMIN, readOnly: true);
        self::assertResponseStatusCodeSame(200);
        self::assertNotNull($this->em()->find(Redirection::class, $id));
    }

    public function testTargetOutsideTheChrootIsNotFound(): void
    {
        $chroot = $this->createNode();
        $inside = $this->createNode($chroot);
        $outside = $this->createNode();
        $toOutside = $this->createRedirection('outside', $outside);
        $secret = $this->createUser($chroot);

        $this->send('POST', '/api/admin/redirections', $secret, ['query' => '/'.$this->token.'-new', 'redirectNodeSource' => $this->sourceId($outside)]);
        self::assertProblemJson(404);
        $this->send('POST', '/api/admin/redirections', $secret, ['query' => '/'.$this->token.'-new', 'redirectNodeSource' => $this->sourceId($inside)]);
        self::assertResponseStatusCodeSame(201);

        // Readable, but its target is not.
        $this->send('PATCH', '/api/admin/redirections/'.$toOutside, $secret, ['type' => 302]);
        self::assertProblemJson(403);
        $this->send('DELETE', '/api/admin/redirections/'.$toOutside, $secret);
        self::assertProblemJson(403);
    }

    public function testBulkDelete(): void
    {
        $first = $this->createRedirection('bulk-1');
        $second = $this->createRedirection('bulk-2');

        $result = $this->send('POST', '/api/admin/redirections/bulk/delete?dryRun=1', Persona::ADMIN, ['ids' => [$first, $second, 999999999]])->toArray();
        self::assertResponseStatusCodeSame(200);
        self::assertSame([3, 2, 1, []], [$result['matched'], $result['accepted'], $result['refused'], $result['refusedIds']]);
        self::assertSame(['redirections/'.$first.'/query', 'redirections/'.$second.'/query'], array_keys($result['changes']));
        self::assertNotNull($this->em()->find(Redirection::class, $first));

        $this->send('POST', '/api/admin/redirections/bulk/delete', Persona::EDITOR, ['ids' => [$first]]);
        self::assertProblemJson(403);

        $result = $this->send('POST', '/api/admin/redirections/bulk/delete', Persona::ADMIN, ['filters' => ['search' => $this->token.'-bulk']])->toArray();
        self::assertSame(2, $result['accepted']);
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM redirections WHERE id IN (?, ?)', [$first, $second]));
    }

    /**
     * @param Persona|string        $persona a persona, or a personal token secret
     * @param array<string, mixed>  $body
     * @param array<string, string> $headers
     */
    private function send(string $method, string $uri, Persona|string $persona, array $body = [], array $headers = [], bool $readOnly = false): ResponseInterface
    {
        $this->em()->clear();
        $options = [
            'auth_bearer' => $persona instanceof Persona ? self::personaApiToken($persona, $readOnly)['secret'] : $persona,
            'headers' => ['Accept' => 'application/ld+json', ...$headers],
        ];
        if ('DELETE' !== $method) {
            $options['body'] = json_encode((object) $body, \JSON_THROW_ON_ERROR);
            $options['headers']['Content-Type'] = 'PATCH' === $method ? 'application/merge-patch+json' : 'application/ld+json';
        }

        return self::createClient()->request($method, $uri, $options);
    }

    private function etag(string $uri): string
    {
        $response = $this->send('GET', $uri, Persona::ADMIN);
        self::assertResponseIsSuccessful();

        return $response->getHeaders()['etag'][0] ?? '';
    }

    private function createRedirection(string $name, ?int $target = null): int
    {
        $em = $this->em();
        $redirection = (new Redirection())
            ->setQuery('/'.$this->token.'-'.$name)
            ->setRedirectNodeSource(null !== $target ? $em->find(NodesSources::class, $this->sourceId($target)) : null);
        $em->persist($redirection);
        $em->flush();

        return (int) $redirection->getId();
    }

    private function sourceId(int $node): int
    {
        return (int) $this->em()->getConnection()->fetchOne('SELECT id FROM nodes_sources WHERE node_id = ?', [$node]);
    }

    private function createNode(?int $parent = null): int
    {
        $container = static::getContainer();
        $em = $this->em();
        $type = $container->get(NodeTypes::class)->get('Article');
        self::assertNotNull($type);
        $translation = $em->getRepository(Translation::class)->findOneBy(['locale' => 'en']);
        self::assertInstanceOf(Translation::class, $translation);
        $source = $container->get(UniqueNodeGenerator::class)->generate(
            nodeType: $type,
            translation: $translation,
            parent: null !== $parent ? $em->find(Node::class, $parent) : null,
            flush: true,
        );
        $id = (int) $source->getNode()->getId();
        $this->nodes[] = $id;

        return $id;
    }

    /**
     * @return string personal token secret of a chrooted user with the nodes and redirections roles
     */
    private function createUser(int $chroot): string
    {
        $em = $this->em();
        $user = new User();
        $user->setUsername($this->token.'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES', 'ROLE_ACCESS_REDIRECTIONS']);
        $user->setEnabled(true);
        $user->setChroot($em->find(Node::class, $chroot));
        $em->persist($user);
        $em->flush();
        $this->users[] = (int) $user->getId();

        return static::getContainer()->get(ApiTokenIssuer::class)->issue($user, 'redirection writes test', ApiTokenOrigin::CONSOLE, false)['secret'];
    }

    private function em(): EntityManagerInterface
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }
}
