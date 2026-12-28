<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Kernel\ProdRedirectionKernel;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\ApiBundle\Admin\Node\AddressEffects;
use RZ\Roadiz\ApiBundle\Admin\Node\ReachablePages;
use RZ\Roadiz\ApiBundle\Token\ApiTokenIssuer;
use RZ\Roadiz\ApiBundle\Token\ApiTokenOrigin;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\Redirection;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Entity\UrlAlias;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Routing\NodePathTreeLoader;
use Symfony\Cmf\Component\Routing\RouteObjectInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Node `addresses`, and the `addressEffects` of the writes changing them, with the redirections of `prod`.
 */
final class NodeAddressesTest extends ApiTestCase
{
    use PersonaClientTrait;

    protected static ?bool $alwaysBootKernel = true;

    private string $prefix;
    private int $maxLogId = 0;
    private int $maxNodeId = 0;
    /** @var list<int> */
    private array $users = [];
    private ?string $secondLocale = null;

    #[\Override]
    protected static function getKernelClass(): string
    {
        return ProdRedirectionKernel::class;
    }

    #[\Override]
    protected function setUp(): void
    {
        $this->prefix = 'adr-'.substr(md5(uniqid('', true)), 0, 10);
        $connection = $this->em()->getConnection();
        $this->maxLogId = (int) $connection->fetchOne('SELECT COALESCE(MAX(id), 0) FROM log');
        $this->maxNodeId = (int) $connection->fetchOne('SELECT COALESCE(MAX(id), 0) FROM nodes');
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        foreach ($this->users as $id) {
            if (null !== $user = $em->find(User::class, $id)) {
                $em->remove($user);
            }
        }
        $em->flush();
        $connection = $em->getConnection();
        $connection->executeStatement('DELETE FROM redirections WHERE query LIKE ?', ['%'.$this->prefix.'%']);
        // Children first: node-sources, aliases and redirections follow by cascade.
        $connection->executeStatement('UPDATE nodes SET parent_node_id = NULL WHERE id > ?', [$this->maxNodeId]);
        $connection->executeStatement('DELETE FROM nodes WHERE id > ?', [$this->maxNodeId]);
        if (null !== $this->secondLocale) {
            $connection->executeStatement('DELETE FROM translations WHERE locale = ?', [$this->secondLocale]);
        }
        $connection->executeStatement('DELETE FROM log WHERE id > ?', [$this->maxLogId]);

        parent::tearDown();
    }

    public function testAddressesAreThoseOfTheWebsiteInEachLanguage(): void
    {
        [$default, $second] = $this->translations();
        $parent = $this->node('parent', translations: [$default, $second]);
        $draft = $this->node('draft', $parent, NodeStatus::DRAFT, [$default, $second]);
        $aliased = $this->node('aliased', $parent, translations: [$default, $second]);
        $this->alias($aliased, $second, 'alias');
        $child = $this->node('child', $aliased, translations: [$default, $second]);
        $hidden = $this->node('hidden', $parent);
        $hidden->setVisible(false);
        $underHidden = $this->node('under-hidden', $hidden);
        $block = $this->node('block', $parent, nodeType: 'BasicBlock');
        $this->em()->flush();
        $p = '/'.$this->prefix;
        $s = '/'.$second->getPreferredLocale().$p;
        $expected = [
            $this->id($parent) => [$p.'-parent', $s.'-parent'],
            $this->id($draft) => [$p.'-parent'.$p.'-draft', $s.'-parent'.$p.'-draft'],
            // Without locale prefix: an alias tells the language.
            $this->id($aliased) => [$p.'-parent'.$p.'-aliased', $p.'-parent'.$p.'-alias'],
            $this->id($child) => [$p.'-parent'.$p.'-aliased'.$p.'-child', $s.'-parent'.$p.'-alias'.$p.'-child'],
            $this->id($underHidden) => [$p.'-parent'.$p.'-under-hidden'],
            $this->id($block) => [null],
        ];
        $locales = [$default->getLocale(), $second->getLocale()];
        $router = self::getContainer()->get(UrlGeneratorInterface::class);
        $byId = [];
        foreach ([$parent, $draft, $aliased, $child, $underHidden, $block] as $node) {
            $addresses = array_combine(\array_slice($locales, 0, \count($expected[$this->id($node)])), $expected[$this->id($node)]);
            ksort($addresses);
            $byId[$this->id($node)] = $addresses;
            foreach ($node->getNodeSources() as $source) {
                if (null !== $addresses[$source->getTranslation()->getLocale()]) {
                    self::assertSame($addresses[$source->getTranslation()->getLocale()], $router->generate(
                        RouteObjectInterface::OBJECT_BASED_ROUTE_NAME,
                        [RouteObjectInterface::ROUTE_OBJECT => $source],
                    ));
                }
            }
        }

        foreach ($byId as $id => $addresses) {
            self::assertSame($addresses, $this->request('GET', '/api/admin/nodes/'.$id)['addresses']);
        }
        $listed = array_column($this->request('GET', '/api/admin/nodes?itemsPerPage=50&parent='.$this->id($parent)), 'addresses', 'id');
        self::assertSame($byId[$this->id($draft)], $listed[$this->id($draft)] ?? null);
        self::assertSame($byId[$this->id($block)], $listed[$this->id($block)] ?? null);
        $tree = $this->request('GET', '/api/admin/nodes/'.$this->id($parent).'/tree?depth=2');
        self::assertSame($byId[$this->id($parent)], $tree['addresses']);
        self::assertSame($byId[$this->id($aliased)], array_column($tree['children'], 'addresses', 'id')[$this->id($aliased)] ?? null);
    }

    public function testEtagIgnoresAddresses(): void
    {
        $parent = $this->node('parent');
        $child = $this->node('child', $parent);
        $this->em()->flush();
        $etag = $this->etag($child);

        $this->request('PATCH', '/api/admin/nodes/'.$this->id($parent), ['visible' => false]);
        self::assertResponseIsSuccessful();

        self::assertSame($etag, $this->etag($child));
        self::assertSame('/'.$this->prefix.'-child', current($this->request('GET', '/api/admin/nodes/'.$this->id($child))['addresses']));
    }

    public function testMoveChangesAddressesOfDescendantsAndRedirectsTheNodeOnly(): void
    {
        [$default, $second] = $this->translations();
        $target = $this->node('target', translations: [$default, $second]);
        $node = $this->node('moved', translations: [$default, $second]);
        $child = $this->node('child', $node, NodeStatus::DRAFT);
        $this->node('block', $node, nodeType: 'BasicBlock');
        $other = $this->node('other');
        $this->em()->flush();
        $p = '/'.$this->prefix;
        $s = '/'.$second->getPreferredLocale().$p;
        // One redirection to take over, one that would loop.
        $retargeted = $this->redirection($p.'-moved', $other);
        $removed = $this->redirection($s.'-target'.$p.'-moved', $other);

        $effects = $this->assertDryRunIsTheRealRun('POST', '/api/admin/nodes/'.$this->id($node).'/move', ['parent' => $this->id($target)]);

        self::assertSame(3, $effects['total']);
        self::assertSame([
            [$this->id($node), $default->getLocale(), $p.'-moved', $p.'-target'.$p.'-moved'],
            [$this->id($node), $second->getLocale(), $s.'-moved', $s.'-target'.$p.'-moved'],
            [$this->id($child), $default->getLocale(), $p.'-moved'.$p.'-child', $p.'-target'.$p.'-moved'.$p.'-child'],
        ], array_map(fn (array $address) => [$address['node'], $address['locale'], $address['before'], $address['after']], $effects['addresses']));
        [$defaultSource, $secondSource] = $this->sourceIds($node, $default, $second);
        [$otherSource] = $this->sourceIds($other, $default);
        self::assertSame([
            ['retargeted', $retargeted, $p.'-moved', 301, $defaultSource, $otherSource],
            ['created', $s.'-moved', 301, $secondSource, null],
            ['removed', $removed, $s.'-target'.$p.'-moved', 302, null, $otherSource],
        ], array_map(fn (array $row) => array_values('created' === $row['action'] ? array_diff_key($row, ['id' => 0]) : $row), $effects['redirections']));

        // Without a new parent, nothing changes.
        $effects = $this->assertDryRunIsTheRealRun('POST', '/api/admin/nodes/'.$this->id($node).'/move', ['position' => 1]);
        self::assertSame(['addresses' => [], 'total' => 0, 'redirections' => []], $effects);
    }

    public function testUnpublishedNodeIsNotRedirected(): void
    {
        $node = $this->node('draft', status: NodeStatus::DRAFT);
        $this->em()->flush();

        $effects = $this->assertDryRunIsTheRealRun('PATCH', '/api/admin/nodes/'.$this->id($node), ['nodeName' => $this->prefix.'-renamed']);

        self::assertSame([1, []], [$effects['total'], $effects['redirections']]);
    }

    /**
     * @dataProvider provideSettings
     *
     * @param array<string, mixed> $settings
     */
    public function testSettings(array $settings, ?string $nodeAfter, string $childAfter, int $redirections): void
    {
        $node = $this->node('page');
        $child = $this->node('child', $node);
        $this->em()->flush();
        if (isset($settings['nodeName'])) {
            $settings['nodeName'] = $this->prefix.$settings['nodeName'];
        }

        $effects = $this->assertDryRunIsTheRealRun('PATCH', '/api/admin/nodes/'.$this->id($node), $settings);

        $after = array_column($effects['addresses'], 'after', 'node');
        self::assertSame(null === $nodeAfter ? null : str_replace('~', $this->prefix, $nodeAfter), $after[$this->id($node)] ?? null);
        self::assertSame(str_replace('~', $this->prefix, $childAfter), $after[$this->id($child)] ?? null);
        self::assertCount($redirections, $effects['redirections']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string|null, string, int}>
     */
    public static function provideSettings(): iterable
    {
        yield 'renamed' => [['nodeName' => '-renamed'], '/~-renamed', '/~-renamed/~-child', 1];
        // Hidden nodes are left out of the paths of their descendants only.
        yield 'hidden' => [['visible' => false], null, '/~-child', 0];
        yield 'renamed and hidden' => [['nodeName' => '-renamed', 'visible' => false], '/~-renamed', '/~-child', 1];
    }

    public function testTitleRenamesTheNode(): void
    {
        $node = $this->node('page', nodeType: 'Article');
        $node->setDynamicNodeName(true);
        $this->node('taken');
        $locale = $this->translations(false)[0]->getLocale();
        $this->em()->flush();
        $uri = '/api/admin/nodes/'.$this->id($node).'/sources/'.$locale;

        $effects = $this->assertDryRunIsTheRealRun('PATCH', $uri, ['title' => $this->prefix.' New title']);
        self::assertSame(['/'.$this->prefix.'-new-title'], array_column($effects['addresses'], 'after'));
        self::assertSame([['created', '/'.$this->prefix.'-page']], array_map(fn (array $row) => [$row['action'], $row['query']], $effects['redirections']));

        // The unique suffix is drawn on save: the dry run says so.
        $planned = $this->request('PATCH', $uri.'?dryRun=1', ['title' => $this->prefix.' taken']);
        self::assertCount(1, $planned['warnings']);
        $saved = $this->request('PATCH', $uri, ['title' => $this->prefix.' taken']);
        self::assertMatchesRegularExpression('#^/'.$this->prefix.'-taken-[0-9a-z]{13}$#', $saved['addressEffects']['addresses'][0]['after']);
        self::assertSame(
            $this->request('GET', '/api/admin/nodes/'.$this->id($node))['addresses'][$locale],
            $saved['addressEffects']['addresses'][0]['after'],
        );
        self::assertSame(['created'], array_column($saved['addressEffects']['redirections'], 'action'));
    }

    public function testUrlAliasesAreNotRedirected(): void
    {
        $node = $this->node('page');
        $child = $this->node('child', $node);
        $locale = $this->translations(false)[0]->getLocale();
        $this->em()->flush();
        $uri = '/api/admin/nodes/'.$this->id($node).'/sources/'.$locale.'/url_aliases';
        $p = '/'.$this->prefix;

        $effects = $this->assertDryRunIsTheRealRun('POST', $uri, ['alias' => $this->prefix.' Alias']);
        self::assertSame([$p.'-alias', $p.'-alias'.$p.'-child'], array_column($effects['addresses'], 'after'));
        self::assertSame([], $effects['redirections']);

        $id = (int) $this->em()->getConnection()->fetchOne('SELECT id FROM url_aliases WHERE alias = ?', [$this->prefix.'-alias']);
        $effects = $this->assertDryRunIsTheRealRun('PATCH', $uri.'/'.$id, ['alias' => $this->prefix.'-other']);
        self::assertSame([$p.'-other', $p.'-other'.$p.'-child'], array_column($effects['addresses'], 'after'));

        $planned = $this->request('DELETE', $uri.'/'.$id.'?dryRun=1');
        self::assertSame([$p.'-page', $p.'-page'.$p.'-child'], array_column($planned['addressEffects']['addresses'], 'after'));
        $this->request('DELETE', $uri.'/'.$id);
        self::assertSame([$locale => $p.'-page'.$p.'-child'], $this->request('GET', '/api/admin/nodes/'.$this->id($child))['addresses']);
    }

    public function testChrootedActorIsNotToldAboutOtherNodes(): void
    {
        $chroot = $this->node('chroot');
        $node = $this->node('moved', $chroot);
        $target = $this->node('target', $chroot);
        $outside = $this->node('outside');
        $this->em()->flush();
        $p = '/'.$this->prefix;
        $this->redirection($p.'-chroot'.$p.'-target'.$p.'-moved', $outside);
        $token = $this->chrootedToken($chroot);
        $uri = '/api/admin/nodes/'.$this->id($node).'/move';

        $this->request('POST', $uri.'?dryRun=1', ['parent' => $this->id($outside)], $token);
        self::assertResponseStatusCodeSame(404);

        $effects = $this->assertDryRunIsTheRealRun('POST', $uri, ['parent' => $this->id($target)], $token);
        self::assertSame([$this->id($node)], array_column($effects['addresses'], 'node'));
        self::assertSame([['created', null], ['removed', null]], array_map(
            fn (array $row) => [$row['action'], $row['previousNodeSource']],
            $effects['redirections'],
        ));
    }

    public function testCycleOfParentsEnds(): void
    {
        $first = $this->node('first', nodeType: 'GroupBlock');
        $second = $this->node('second', $first, nodeType: 'GroupBlock');
        $this->em()->flush();
        $ids = [$this->id($first), $this->id($second)];
        $this->em()->getConnection()->executeStatement('UPDATE nodes SET parent_node_id = ? WHERE id = ?', [$ids[1], $ids[0]]);

        $tree = self::getContainer()->get(NodePathTreeLoader::class)->load([$ids[0]], $ids[0]);
        self::assertEqualsCanonicalizing($ids, array_keys($tree->nodes));
        self::assertSame([$ids[0] => null], self::getContainer()->get(ReachablePages::class)->forNodes([$ids[0]], null));
    }

    public function testAddressesAreCapped(): void
    {
        $node = $this->node('page');
        for ($i = 0; $i <= AddressEffects::MAX_ADDRESSES; ++$i) {
            $this->node('child-'.$i, $node);
        }
        $this->em()->flush();

        $effects = $this->assertDryRunIsTheRealRun('PATCH', '/api/admin/nodes/'.$this->id($node), ['nodeName' => $this->prefix.'-renamed']);

        self::assertCount(AddressEffects::MAX_ADDRESSES, $effects['addresses']);
        self::assertSame($this->id($node), $effects['addresses'][0]['node']);
        self::assertSame(AddressEffects::MAX_ADDRESSES + 2, $effects['total']);
    }

    /**
     * Runs the write dry, then for real: same effects, but for the ids of the redirections created, and the redirections
     * and addresses announced are those of the database.
     *
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed> the effects of the real run
     */
    private function assertDryRunIsTheRealRun(string $method, string $uri, array $body, ?string $token = null): array
    {
        $before = $this->redirectionRows();
        $planned = $this->request($method, $uri.'?dryRun=1', $body, $token)['addressEffects'] ?? null;
        self::assertResponseIsSuccessful();
        self::assertIsArray($planned);
        self::assertSame($before, $this->redirectionRows());

        $effects = $this->request($method, $uri, $body, $token)['addressEffects'] ?? null;
        self::assertResponseIsSuccessful();
        self::assertIsArray($effects);
        $withoutCreatedIds = static function (array $effects): array {
            foreach ($effects['redirections'] as &$row) {
                $row['id'] = 'created' === $row['action'] ? null : $row['id'];
            }

            return $effects;
        };
        self::assertSame($planned, $withoutCreatedIds($effects));

        $after = $this->redirectionRows();
        foreach ($effects['redirections'] as $row) {
            if ('removed' === $row['action']) {
                self::assertArrayNotHasKey($row['query'], $after);
                unset($before[$row['query']]);
            } else {
                $before[$row['query']] = [$row['id'], $row['type'], $row['nodeSource']];
            }
        }
        ksort($before);
        self::assertSame($before, $after);
        foreach (\array_slice($effects['addresses'], 0, 3) as $address) {
            self::assertSame($address['after'], $this->request('GET', '/api/admin/nodes/'.$address['node'], token: $token)['addresses'][$address['locale']]);
        }

        return $effects;
    }

    /**
     * @return array<string, array{int, int, int|null}> id, type and node-source of the redirections of the test, by query
     */
    private function redirectionRows(): array
    {
        $rows = [];
        foreach ($this->em()->getConnection()->fetchAllAssociative('SELECT id, query, type, ns_id FROM redirections WHERE query LIKE ?', ['%'.$this->prefix.'%']) as $row) {
            $rows[(string) $row['query']] = [(int) $row['id'], (int) $row['type'], null !== $row['ns_id'] ? (int) $row['ns_id'] : null];
        }
        ksort($rows);

        return $rows;
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array<array-key, mixed>
     */
    private function request(string $method, string $uri, ?array $body = null, ?string $token = null): array
    {
        $token ??= self::personaApiToken(Persona::ADMIN)['secret'];
        $response = self::createClient()->request($method, $uri, [
            'auth_bearer' => $token,
            'headers' => ['Accept' => 'application/json', 'Content-Type' => 'PATCH' === $method ? 'application/merge-patch+json' : 'application/json'],
            ...null !== $body ? ['body' => json_encode($body, \JSON_THROW_ON_ERROR)] : [],
        ]);

        return 204 === $response->getStatusCode() ? [] : $response->toArray(false);
    }

    private function etag(Node $node): string
    {
        $response = self::createClient()->request('GET', '/api/admin/nodes/'.$this->id($node), [
            'auth_bearer' => self::personaApiToken(Persona::ADMIN)['secret'],
            'headers' => ['Accept' => 'application/json'],
        ]);

        return $response->getHeaders()['etag'][0];
    }

    /**
     * @return array{Translation, Translation} the default translation and another one, created for the test
     */
    private function translations(bool $withSecond = true): array
    {
        $default = $this->em()->getRepository(Translation::class)->findOneBy(['defaultTranslation' => true]);
        self::assertInstanceOf(Translation::class, $default);
        if (!$withSecond) {
            return [$default, $default];
        }
        $second = new Translation();
        $second->setLocale('eo');
        $second->setName('Esperanto '.$this->prefix);
        $second->setAvailable(true);
        $this->em()->persist($second);
        $this->em()->flush();
        $this->secondLocale = 'eo';

        return [$default, $second];
    }

    /**
     * Persisted, not flushed.
     *
     * @param list<Translation> $translations the default one by default
     */
    private function node(string $name, ?Node $parent = null, NodeStatus $status = NodeStatus::PUBLISHED, array $translations = [], string $nodeType = 'Page'): Node
    {
        $type = self::getContainer()->get(NodeTypes::class)->get($nodeType);
        self::assertNotNull($type);
        $node = new Node();
        $node->setNodeName($this->prefix.'-'.$name);
        $node->setNodeTypeName($type->getName());
        $node->setDynamicNodeName(false);
        $node->setVisible(true);
        $node->setStatus($status);
        $node->setParent($parent);
        $this->em()->persist($node);
        $class = $type->getSourceEntityFullQualifiedClassName();
        foreach ([] !== $translations ? $translations : [$this->translations(false)[0]] as $translation) {
            $source = new $class($node, $translation);
            self::assertInstanceOf(NodesSources::class, $source);
            $source->setTitle($name);
            $source->setPublishedAt(new \DateTime('-1 day'));
            $this->em()->persist($source);
        }

        return $node;
    }

    private function alias(Node $node, Translation $translation, string $alias): void
    {
        foreach ($node->getNodeSources() as $source) {
            if ($source->getTranslation() === $translation) {
                $urlAlias = (new UrlAlias())->setNodeSource($source)->setAlias($this->prefix.'-'.$alias);
                $source->addUrlAlias($urlAlias);
                $this->em()->persist($urlAlias);
            }
        }
    }

    private function redirection(string $query, Node $target): int
    {
        $redirection = new Redirection();
        $redirection->setQuery($query);
        $redirection->setType(Response::HTTP_FOUND);
        $redirection->setRedirectNodeSource($target->getNodeSources()->first() ?: null);
        $this->em()->persist($redirection);
        $this->em()->flush();

        return (int) $redirection->getId();
    }

    /**
     * @return list<int>
     */
    private function sourceIds(Node $node, Translation ...$translations): array
    {
        return array_map(fn (Translation $translation) => (int) $this->em()->getConnection()->fetchOne(
            'SELECT id FROM nodes_sources WHERE node_id = ? AND translation_id = ?',
            [$node->getId(), $translation->getId()],
        ), array_values($translations));
    }

    private function chrootedToken(Node $chroot): string
    {
        $user = new User();
        $user->setUsername($this->prefix.'@test.test');
        $user->setEmail($this->prefix.'@test.test');
        $user->setPassword('not-used');
        $user->setEnabled(true);
        $user->setUserRoles(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES', 'ROLE_ACCESS_NODES_SETTING']);
        $user->setChroot($this->em()->find(Node::class, $chroot->getId()));
        $this->em()->persist($user);
        $this->em()->flush();
        $this->users[] = (int) $user->getId();

        return self::getContainer()->get(ApiTokenIssuer::class)->issue($user, $this->prefix, ApiTokenOrigin::CONSOLE, false)['secret'];
    }

    private function id(Node $node): int
    {
        return (int) $node->getId();
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
