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
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * `/api/admin/nodes/{id}/sources/{locale}/url_aliases` (NodeSeoManager): the node-source is read as its item (404
 * outside the chroot), then EDIT_CONTENT is voted, then EDIT_BASE_CONTENT by the service. An alias is looked up in the
 * node-source (else 404), and its writes check `If-Match` against the ETag of the node-source.
 */
final class UrlAliasWritesTest extends ApiTestCase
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
        $this->token = 'api-alias-'.substr(md5(uniqid('', true)), 0, 10);
        $this->maxLogId = (int) $this->em()->getConnection()->fetchOne('SELECT COALESCE(MAX(id), 0) FROM log');
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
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
        $em->getConnection()->executeStatement('DELETE FROM log WHERE id > ?', [$this->maxLogId]);

        parent::tearDown();
    }

    public function testAddsChangesAndRemovesAnAliasWithEtag(): void
    {
        $uri = '/api/admin/nodes/'.$this->createNode().'/sources/en';
        $etag = $this->etag($uri);

        $response = $this->send('POST', $uri.'/url_aliases', Persona::EDITOR, ['alias' => $this->token.' First'], ['If-Match' => $etag]);
        self::assertResponseStatusCodeSame(201);
        $source = $response->toArray();
        self::assertSame($uri, $source['@id']);
        self::assertSame([$this->token.'-first'], array_column($source['urlAliases'], 'alias'));
        $alias = $source['urlAliases'][0]['id'];
        self::assertSame($this->etag($uri), $response->getHeaders()['etag'][0] ?? null);

        // The aliases are part of the node-source ETag.
        $this->send('PATCH', $uri.'/url_aliases/'.$alias, Persona::EDITOR, ['alias' => $this->token.'-stale'], ['If-Match' => $etag]);
        self::assertProblemJson(412);

        $source = $this->send('PATCH', $uri.'/url_aliases/'.$alias, Persona::EDITOR, ['alias' => $this->token.'-second', 'id' => 0], ['If-Match' => $this->etag($uri)])->toArray();
        self::assertResponseStatusCodeSame(200);
        self::assertSame($uri, $source['@id']);
        self::assertSame([['id' => $alias, 'alias' => $this->token.'-second']], $source['urlAliases']);

        $this->send('PATCH', $uri.'/url_aliases/'.$alias, Persona::EDITOR, ['alias' => null]);
        self::assertSame(['alias'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));

        $this->send('DELETE', $uri.'/url_aliases/'.$alias, Persona::EDITOR);
        self::assertResponseStatusCodeSame(204);
        self::assertSame([], $this->get($uri)['urlAliases']);
    }

    public function testInvalidUsedAndForeignAliasesAreRefused(): void
    {
        $node = $this->createNode();
        $other = $this->createNode();
        $uri = '/api/admin/nodes/'.$node.'/sources/en';
        $foreign = $this->send('POST', '/api/admin/nodes/'.$other.'/sources/en/url_aliases', Persona::EDITOR, ['alias' => $this->token.'-other'])->toArray()['urlAliases'][0]['id'];

        // Used by another alias, by a node name, blank once slugified, too long.
        foreach ([$this->token.'-other', $this->get('/api/admin/nodes/'.$other)['nodeName'], '!!!', str_repeat('a', 251)] as $alias) {
            $this->send('POST', $uri.'/url_aliases', Persona::EDITOR, ['alias' => $alias]);
            self::assertSame(['alias'], array_values(array_unique(array_column(self::assertProblemJson(422)['violations'], 'propertyPath'))), $alias);
        }

        // An alias of another node-source.
        $this->send('PATCH', $uri.'/url_aliases/'.$foreign, Persona::EDITOR, ['alias' => $this->token.'-stolen']);
        self::assertProblemJson(404);
        $this->send('DELETE', $uri.'/url_aliases/'.$foreign, Persona::EDITOR);
        self::assertProblemJson(404);
        $this->send('DELETE', '/api/admin/nodes/'.$node.'/sources/fr/url_aliases/'.$foreign, Persona::EDITOR);
        self::assertProblemJson(404);
        self::assertSame([$this->token.'-other'], array_column($this->get('/api/admin/nodes/'.$other.'/sources/en')['urlAliases'], 'alias'));

        // Without the nodes role: the node-source is not readable.
        $this->send('POST', $uri.'/url_aliases', Persona::BACKEND_MINIMAL, ['alias' => $this->token.'-denied']);
        self::assertProblemJson(404);
    }

    public function testReadOnlyTokenMayOnlyDryRun(): void
    {
        $uri = '/api/admin/nodes/'.$this->createNode().'/sources/en/url_aliases';

        $this->send('POST', $uri, Persona::EDITOR, ['alias' => $this->token.'-ro'], readOnly: true);
        self::assertProblemJson(403);

        $result = $this->send('POST', $uri.'?dryRun=1', Persona::EDITOR, ['alias' => $this->token.' RO'], readOnly: true)->toArray();
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['url_aliases/new/alias' => ['from' => null, 'to' => $this->token.'-ro']], $result['changes']);
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM url_aliases WHERE alias = ?', [$this->token.'-ro']));
    }

    public function testChrootedUserMayNotChangeTheAliasesOfItsChroot(): void
    {
        $chroot = $this->createNode();
        $inside = $this->createNode($chroot);
        $outside = $this->createNode();
        $secret = $this->createUser($chroot);

        // EDIT_CONTENT on the chroot, not EDIT_BASE_CONTENT.
        $this->send('POST', '/api/admin/nodes/'.$chroot.'/sources/en/url_aliases', $secret, ['alias' => $this->token.'-chroot']);
        self::assertProblemJson(403);
        $this->send('POST', '/api/admin/nodes/'.$outside.'/sources/en/url_aliases', $secret, ['alias' => $this->token.'-outside']);
        self::assertProblemJson(404);
        $this->send('POST', '/api/admin/nodes/'.$inside.'/sources/en/url_aliases', $secret, ['alias' => $this->token.'-inside']);
        self::assertResponseStatusCodeSame(201);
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

    /**
     * @return array<string, mixed>
     */
    private function get(string $uri): array
    {
        $response = $this->send('GET', $uri, Persona::EDITOR);
        self::assertResponseIsSuccessful();

        return $response->toArray();
    }

    private function etag(string $uri): string
    {
        $response = $this->send('GET', $uri, Persona::EDITOR);
        self::assertResponseIsSuccessful();

        return $response->getHeaders()['etag'][0] ?? '';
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
     * @return string personal token secret of a chrooted editor
     */
    private function createUser(int $chroot): string
    {
        $em = $this->em();
        $user = new User();
        $user->setUsername($this->token.'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES']);
        $user->setEnabled(true);
        $user->setChroot($em->find(Node::class, $chroot));
        $em->persist($user);
        $em->flush();
        $this->users[] = (int) $user->getId();

        return static::getContainer()->get(ApiTokenIssuer::class)->issue($user, 'url alias writes test', ApiTokenOrigin::CONSOLE, false)['secret'];
    }

    private function em(): EntityManagerInterface
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }
}
