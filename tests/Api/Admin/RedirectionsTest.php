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
use Zenstruck\Foundry\Test\Factories;

/**
 * `GET /api/admin/redirections[/{id}]` (RedirectionListing): ROLE_ACCESS_REDIRECTIONS reads every redirection, their
 * target node-source is only described when its node is readable.
 */
final class RedirectionsTest extends ApiTestCase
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

    #[\Override]
    protected function setUp(): void
    {
        $this->token = 'api-redir-'.substr(md5(uniqid('', true)), 0, 10);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        $em->getConnection()->executeStatement('DELETE FROM redirections WHERE query LIKE ?', ['/'.$this->token.'%']);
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

        parent::tearDown();
    }

    public function testListsAndFiltersRedirections(): void
    {
        $node = $this->createNode();
        $toUri = $this->createRedirection('a-uri', redirectUri: 'https://example.com/'.$this->token, type: 302);
        $toNode = $this->createRedirection('b-node', target: $node);

        $list = $this->get('/api/admin/redirections?search='.$this->token, Persona::ADMIN);
        self::assertResponseIsSuccessful();
        self::assertSame(2, $list['hydra:totalItems']);
        self::assertSame([$toUri, $toNode], array_column($list['hydra:member'], 'id'));
        $item = $list['hydra:member'][1];
        self::assertSame(['@id', '@type', 'id', 'query', 'redirectUri', 'type', 'redirectNodeSource', 'useCount', 'createdAt', 'updatedAt'], array_keys($item));
        self::assertSame(['/'.$this->token.'-b-node', null, 301, 0], [$item['query'], $item['redirectUri'], $item['type'], $item['useCount']]);
        self::assertSame(['id' => $this->sourceId($node), 'node' => $node, 'locale' => 'en', 'accessible' => true], array_diff_key($item['redirectNodeSource'], ['label' => true]));

        self::assertSame([$toUri], array_column($this->get('/api/admin/redirections?type=302&search='.$this->token, Persona::ADMIN)['hydra:member'], 'id'));
        self::assertSame([$toNode], array_column($this->get('/api/admin/redirections?node='.$node, Persona::ADMIN)['hydra:member'], 'id'));
        self::assertSame([$toNode, $toUri], array_column($this->get('/api/admin/redirections?order[query]=desc&search='.$this->token, Persona::ADMIN)['hydra:member'], 'id'));
        // By redirect URI too.
        self::assertSame([$toUri], array_column($this->get('/api/admin/redirections?search=example.com/'.$this->token, Persona::ADMIN)['hydra:member'], 'id'));

        // Language of the target node-source.
        self::assertSame([$toNode], array_column($this->get('/api/admin/redirections?locale=en&search='.$this->token, Persona::ADMIN)['hydra:member'], 'id'));
        self::assertSame([], $this->get('/api/admin/redirections?locale=fr&search='.$this->token, Persona::ADMIN)['hydra:member']);
        $this->get('/api/admin/redirections?locale=xx', Persona::ADMIN);
        self::assertProblemJson(400);

        $this->get('/api/admin/redirections?type=303', Persona::ADMIN);
        self::assertProblemJson(400);
        $this->get('/api/admin/redirections?node=999999999', Persona::ADMIN);
        self::assertProblemJson(404);
        $this->get('/api/admin/redirections?order[redirectUri]=asc', Persona::ADMIN);
        self::assertProblemJson(400);

        // Without ROLE_ACCESS_REDIRECTIONS.
        $this->get('/api/admin/redirections', Persona::EDITOR);
        self::assertProblemJson(403);
        $this->get('/api/admin/redirections/'.$toUri, Persona::EDITOR);
        self::assertProblemJson(404);
    }

    public function testItemAndLogs(): void
    {
        $redirection = $this->createRedirection('item', redirectUri: '/'.$this->token.'-target');

        $item = $this->get('/api/admin/redirections/'.$redirection, Persona::ADMIN);
        self::assertResponseIsSuccessful();
        self::assertSame(['/api/admin/redirections/'.$redirection, '/'.$this->token.'-target', null], [$item['@id'], $item['redirectUri'], $item['redirectNodeSource']]);

        $this->get('/api/admin/redirections/'.$redirection.'/logs', Persona::ADMIN);
        self::assertResponseIsSuccessful();
        $this->get('/api/admin/redirections/999999999', Persona::ADMIN);
        self::assertProblemJson(404);
    }

    public function testTargetOutsideTheChrootIsNotDescribed(): void
    {
        $chroot = $this->createNode();
        $inside = $this->createNode($chroot);
        $outside = $this->createNode();
        $toInside = $this->createRedirection('inside', target: $inside);
        $toOutside = $this->createRedirection('outside', target: $outside);
        $secret = $this->createUser($chroot);

        $list = array_column($this->get('/api/admin/redirections?search='.$this->token, $secret)['hydra:member'], 'redirectNodeSource', 'id');
        self::assertTrue($list[$toInside]['accessible']);
        self::assertSame(['id' => $this->sourceId($outside), 'node' => null, 'locale' => null, 'label' => null, 'accessible' => false], $list[$toOutside]);
        self::assertFalse($this->get('/api/admin/redirections/'.$toOutside, $secret)['redirectNodeSource']['accessible']);

        // The language of an unreadable target is not revealed by the filter, nor counted.
        $english = $this->get('/api/admin/redirections?locale=en&search='.$this->token, $secret);
        self::assertSame([1, [$toInside]], [$english['hydra:totalItems'], array_column($english['hydra:member'], 'id')]);
        $facets = $this->get('/api/admin/listings/'.rawurlencode(Redirection::class).'/facets?facets[]=type&locale=en&search='.$this->token, $secret);
        self::assertSame([['value' => '301', 'count' => 1]], $facets['facets']['type']);

        $this->get('/api/admin/redirections?node='.$outside, $secret);
        self::assertProblemJson(404);
        self::assertSame([$toInside], array_column($this->get('/api/admin/redirections?node='.$inside, $secret)['hydra:member'], 'id'));
    }

    /**
     * Without ROLE_ACCESS_NODES, no target is readable.
     */
    public function testLocaleWithoutNodeAccess(): void
    {
        $this->createRedirection('target', target: $this->createNode());
        $secret = $this->createUser(null, ['ROLE_ACCESS_REDIRECTIONS']);

        self::assertCount(1, $this->get('/api/admin/redirections?search='.$this->token, $secret)['hydra:member']);
        self::assertSame(0, $this->get('/api/admin/redirections?locale=en&search='.$this->token, $secret)['hydra:totalItems']);
    }

    /**
     * @param Persona|string $persona a persona, or a personal token secret
     *
     * @return array<string, mixed>
     */
    private function get(string $uri, Persona|string $persona): array
    {
        $this->em()->clear();

        return self::createClient()->request('GET', $uri, [
            'auth_bearer' => $persona instanceof Persona ? self::personaApiToken($persona)['secret'] : $persona,
            'headers' => ['Accept' => 'application/ld+json'],
        ])->toArray(false);
    }

    private function createRedirection(string $name, ?string $redirectUri = null, int $type = 301, ?int $target = null): int
    {
        $em = $this->em();
        $redirection = (new Redirection())
            ->setQuery('/'.$this->token.'-'.$name)
            ->setRedirectUri($redirectUri)
            ->setType($type)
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
     * @param list<string> $roles
     *
     * @return string personal token secret of a user with these roles
     */
    private function createUser(?int $chroot, array $roles = ['ROLE_ACCESS_NODES', 'ROLE_ACCESS_REDIRECTIONS']): string
    {
        $em = $this->em();
        $user = new User();
        $user->setUsername($this->token.'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_BACKEND_USER', ...$roles]);
        $user->setEnabled(true);
        $user->setChroot(null !== $chroot ? $em->find(Node::class, $chroot) : null);
        $em->persist($user);
        $em->flush();
        $this->users[] = (int) $user->getId();

        return static::getContainer()->get(ApiTokenIssuer::class)->issue($user, 'redirections test', ApiTokenOrigin::CONSOLE, false)['secret'];
    }

    private function em(): EntityManagerInterface
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }
}
