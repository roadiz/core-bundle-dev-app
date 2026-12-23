<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\GeneratedEntity\NSPage;
use App\Story\Persona;
use App\Story\PersonaStory;
use App\Tests\Helper\DoctrineTrait;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use RZ\Roadiz\ApiBundle\Admin\Listing\AdminListingRegistry;
use RZ\Roadiz\ApiBundle\Admin\Node\NodePublication;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Node\CachedNodeOffspringResolverInterface;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Security\Actor;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * `publishedAt`, `unpublishedAt`, `publication` and `website` of `GET /api/admin/nodes`, their facets, `missingLocale`,
 * `under` and the sorts on node-sources they combine with, and the `website` values of the node item, left out of its ETag. Every node of a test holds the same marker in its title.
 */
final class NodePublicationTest extends ApiTestCase
{
    use DoctrineTrait;
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    private string $marker;
    /** @var array<string, int> node id by name */
    private array $nodes = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->marker = 'publication'.bin2hex(random_bytes(5));
        $chrootId = $this->chrootId();

        $this->create('published', $chrootId, ['en' => ['-1 day', null]]);
        $this->create('until later', null, ['en' => ['-1 day', '+1 day']]);
        $this->create('scheduled', $chrootId, ['en' => ['+1 day', '+2 days']]);
        $this->create('expired', null, ['en' => ['-2 days', '-1 day']]);
        $this->create('never shown', null, ['en' => ['+2 days', '+1 day']]);
        $this->create('undated', null, ['en' => [null, null]]);
        $this->create('draft', $chrootId, ['en' => ['-1 day', null]], status: NodeStatus::DRAFT);
        $this->create('translated', $chrootId, ['en' => ['-1 day', null], 'fr' => ['+1 day', null]]);
        $this->create('block', $chrootId, ['en' => ['-1 day', null]], 'BasicBlock');
        $this->create('shadow', null, ['en' => ['-1 day', null]], shadow: true);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->connection()->executeStatement("UPDATE translations SET available = 1 WHERE locale = 'fr'");
        $em = $this->em();
        $em->clear();
        foreach (array_reverse($this->nodes) as $id) {
            $node = $em->find(Node::class, $id);
            if (null !== $node) {
                $em->remove($node);
                $em->flush();
            }
        }
        parent::tearDown();
    }

    public function testFilters(): void
    {
        $expected = [
            'publication=published' => ['published', 'until later', 'translated', 'block', 'shadow'],
            'publication=scheduled' => ['scheduled', 'translated'],
            'publication=scheduled&locale=en' => ['scheduled'],
            'publication=scheduled&locale=fr' => ['translated'],
            'publication=unpublished' => ['expired', 'never shown', 'undated', 'draft'],
            'publication[]=scheduled&publication[]=unpublished&locale=en' => ['scheduled', 'expired', 'never shown', 'undated', 'draft'],
            'website=yes' => ['published', 'until later', 'translated'],
            'website=scheduled' => ['scheduled', 'translated'],
            'website=no' => ['expired', 'never shown', 'undated', 'draft'],
            'website=none' => ['block', 'shadow'],
            'publishedAt[after]=now' => ['scheduled', 'never shown', 'translated'],
            'publishedAt[after]=now&locale=en' => ['scheduled', 'never shown'],
            'publishedAt[before]=now&unpublishedAt[after]=now' => ['until later'],
            'unpublishedAt[before]=now' => ['expired'],
            // Met by one node-source: the published one of `translated` is not ahead.
            'publishedAt[after]=now&publication=published' => [],
            'publishedAt[after]=now&publication=scheduled&nodeType=Page&fields.sub_title[eq]='.$this->marker => ['scheduled', 'translated'],
        ];
        foreach ($expected as $query => $names) {
            self::assertEqualsCanonicalizing(array_map(fn (string $name) => $this->nodes[$name], $names), $this->ids(Persona::EDITOR, $query), $query);
        }
        // Inside the chroot only.
        self::assertEqualsCanonicalizing([$this->nodes['published'], $this->nodes['translated']], $this->ids(Persona::EDITOR_CHROOTED, 'website=yes'));

        foreach (['publication=draft', 'website=maybe', 'publishedAt[since]=now', 'unpublishedAt[after]=nope', 'publication=published&locale=xx'] as $query) {
            $this->get('/api/admin/nodes?'.$query, Persona::EDITOR);
            self::assertProblemJson(400);
        }
    }

    /**
     * Each count is the total of the collection filtered on the value.
     */
    public function testFacetsMatchTheCollection(): void
    {
        foreach ([Persona::EDITOR, Persona::EDITOR_CHROOTED] as $persona) {
            foreach (['', '&locale=en&missingLocale=fr&under='.$this->chrootId(), '&locale=en', '&locale=fr', '&publishedAt[after]=now', '&website=yes', '&nodeType=Page&fields.sub_title[eq]='.$this->marker] as $query) {
                $facets = $this->get('/api/admin/listings/RZ%5CRoadiz%5CCoreBundle%5CEntity%5CNode/facets?facets[]=publication&facets[]=website&search='.$this->marker.$query, $persona)->toArray()['facets'];
                self::assertNotSame([], $facets['publication'], $query);
                foreach (['publication' => NodePublication::PUBLICATIONS, 'website' => NodePublication::WEBSITE] as $name => $values) {
                    $counts = array_column($facets[$name], 'count', 'value');
                    foreach ($values as $value) {
                        if (str_contains($query, $name.'=') && !str_contains($query, $name.'='.$value)) {
                            self::assertArrayNotHasKey($value, $counts);
                            continue;
                        }
                        self::assertCount($counts[$value] ?? 0, $this->ids($persona, $name.'='.$value.$query), $persona->value.' '.$name.'='.$value.$query);
                    }
                }
            }
        }
    }

    /**
     * An unavailable translation is not served to visitors.
     */
    public function testUnavailableTranslationIsNotOnTheWebsite(): void
    {
        $this->connection()->executeStatement("UPDATE translations SET available = 0 WHERE locale = 'fr'");

        self::assertSame([], $this->ids(Persona::EDITOR, 'website=scheduled&locale=fr'));
        self::assertSame([$this->nodes['translated']], $this->ids(Persona::EDITOR, 'website=no&locale=fr'));
        self::assertSame(['en' => 'yes', 'fr' => 'no'], $this->item('translated')['website']);
    }

    /**
     * The item gives the value its filter finds, and its ETag does not change with time.
     */
    public function testItem(): void
    {
        foreach (['published' => 'yes', 'until later' => 'yes', 'scheduled' => 'scheduled', 'expired' => 'no', 'never shown' => 'no', 'undated' => 'no', 'draft' => 'no', 'block' => 'none', 'shadow' => 'none'] as $name => $value) {
            self::assertSame(['en' => $value], $this->item($name)['website'], $name);
        }
        self::assertSame(['en' => 'yes', 'fr' => 'scheduled'], $this->item('translated')['website']);

        // The value depends on the availability of the translation, which the node does not hold.
        $uri = '/api/admin/nodes/'.$this->nodes['translated'];
        $etag = $this->get($uri, Persona::EDITOR)->getHeaders()['etag'][0];
        $this->connection()->executeStatement("UPDATE translations SET available = 0 WHERE locale = 'fr'");
        $response = $this->get($uri, Persona::EDITOR);
        self::assertSame('no', $response->toArray()['website']['fr']);
        self::assertSame($etag, $response->getHeaders()['etag'][0]);
    }

    /**
     * Saved views and signals evaluate the listing without a request.
     */
    public function testListingWithoutRequest(): void
    {
        $listing = self::getContainer()->get(AdminListingRegistry::class)->get(Node::class);
        self::assertNotNull($listing);
        $user = self::persona(Persona::EDITOR_CHROOTED);

        self::assertSame(2, $listing->count(Actor::fromToken(new UsernamePasswordToken($user, 'main', $user->getRoles())), ['search' => $this->marker, 'publication' => ['scheduled']]));
    }

    /**
     * `missingLocale` has its own language: online in one, not translated into another.
     */
    public function testMissingLocale(): void
    {
        $this->create('french only', null, ['fr' => ['-1 day', null]]);
        $expected = [
            'locale=en&website=yes&missingLocale=fr' => ['published', 'until later'],
            'locale=fr&website=yes&missingLocale=en' => ['french only'],
            'missingLocale=en' => ['french only'],
            'locale=en&exists[source]=true&missingLocale=fr&website=scheduled' => ['scheduled'],
            'locale=en&exists[source]=true&missingLocale=en' => [],
            // Unchanged without it.
            'locale=en&exists[source]=false' => ['french only'],
        ];
        foreach ($expected as $query => $names) {
            self::assertSame(array_map(fn (string $name) => $this->nodes[$name], $names), $this->ids(Persona::EDITOR, $query), $query);
        }
    }

    /**
     * `under` lists the node and its descendants at any level.
     */
    public function testUnder(): void
    {
        $this->create('child', $this->nodes['published'], ['en' => ['-1 day', null]]);
        $this->create('grandchild', $this->nodes['child'], ['en' => ['+1 day', null], 'fr' => ['-1 day', null]]);
        $under = 'under='.$this->nodes['published'];
        foreach ([Persona::EDITOR, Persona::EDITOR_CHROOTED] as $persona) {
            self::assertSame([$this->nodes['published'], $this->nodes['child'], $this->nodes['grandchild']], $this->ids($persona, $under));
            self::assertSame([$this->nodes['child']], $this->ids($persona, 'parent='.$this->nodes['published']));
            self::assertSame([$this->nodes['published'], $this->nodes['grandchild'], $this->nodes['child']], $this->ids($persona, $under.'&order[title]=desc'));
            self::assertSame([$this->nodes['grandchild']], $this->ids($persona, $under.'&locale=fr&website=yes'));
        }
        self::assertSame($this->ids(Persona::EDITOR_CHROOTED, ''), $this->ids(Persona::EDITOR, 'under='.$this->chrootId()));
    }

    /**
     * A parent cycle stored in database does not loop forever.
     */
    public function testUnderACycle(): void
    {
        $this->create('top', null, ['en' => ['-1 day', null]]);
        $this->create('bottom', $this->nodes['top'], ['en' => ['-1 day', null]]);
        $this->connection()->executeStatement('UPDATE nodes SET parent_node_id = ? WHERE id = ?', [$this->nodes['bottom'], $this->nodes['top']]);
        $listing = self::getContainer()->get(AdminListingRegistry::class)->get(Node::class);
        self::assertNotNull($listing);

        try {
            self::assertSame(2, $listing->count($this->actor(), ['under' => (string) $this->nodes['top']]));
        } finally {
            $this->connection()->executeStatement('UPDATE nodes SET parent_node_id = NULL WHERE id = ?', [$this->nodes['top']]);
        }
    }

    /**
     * A sort on the node-source of `locale` (else of the default language) changes neither the items nor the total of
     * a filter: a node without this node-source is kept, once, sorted as an empty value, then by id.
     */
    public function testSourceSorts(): void
    {
        $listing = self::getContainer()->get(AdminListingRegistry::class)->get(Node::class);
        self::assertNotNull($listing);
        $this->create('french only', $this->chrootId(), ['fr' => ['-3 days', null]]);
        $values = [];
        foreach ($this->connection()->fetchAllAssociative('SELECT s.node_id, t.locale, s.title, s.published_at FROM nodes_sources s INNER JOIN translations t ON t.id = s.translation_id WHERE s.node_id IN ('.implode(',', $this->nodes).')') as $row) {
            $values[$row['locale']][(int) $row['node_id']] = ['title' => (string) $row['title'], 'publishedAt' => (string) $row['published_at']];
        }
        $filters = [
            '', 'parent='.$this->chrootId(), 'under='.$this->chrootId(), 'missingLocale=fr', 'missingLocale=en', 'exists[source]=true', 'exists[tags]=false',
            'publication=scheduled', 'website[]=yes&website[]=no', 'publishedAt[before]=now', 'status[]=published&status[]=draft', 'visible=true',
            'sharedBlock=false', 'nodeType=Page&fields.sub_title[eq]='.$this->marker,
        ];
        foreach ($filters as $filter) {
            foreach (['', '&locale=en', '&locale=fr'] as $language) {
                parse_str('search='.$this->marker.'&'.$filter.$language, $query);
                // parse_str() replaces the dot of a field filter, API Platform does not.
                if (isset($query['fields_sub_title'])) {
                    $query['fields.sub_title'] = $query['fields_sub_title'];
                    unset($query['fields_sub_title']);
                }
                /** @var array<string, mixed> $query */
                $expected = $this->listed($listing->page($this->actor(), $query, 0, 50)[0]);
                foreach (['title', 'publishedAt'] as $field) {
                    $value = fn (int $id): string => $values['&locale=fr' === $language ? 'fr' : 'en'][$id][$field] ?? '';
                    foreach (['asc' => 1, 'desc' => -1] as $direction => $sign) {
                        usort($expected, fn (int $a, int $b) => $sign * strcmp($value($a), $value($b)) ?: $a <=> $b);
                        [$items, $total] = $listing->page($this->actor(), [...$query, 'order' => [$field => $direction]], 0, 50);
                        self::assertSame($expected, $this->listed($items), $filter.$language.' '.$field.' '.$direction);
                        self::assertSame(\count($expected), $total);
                    }
                }
            }
        }
    }

    public function testSourceSortIsPaginated(): void
    {
        foreach (['order[title]=asc', 'order[title]=desc', 'locale=fr&order[publishedAt]=desc'] as $query) {
            $all = $this->ids(Persona::EDITOR, $query);
            self::assertCount(10, $all);
            $pages = [];
            foreach ([1, 2] as $page) {
                $response = $this->get('/api/admin/nodes?itemsPerPage=5&page='.$page.'&search='.$this->marker.'&'.$query, Persona::EDITOR)->toArray();
                self::assertSame(10, $response['hydra:totalItems']);
                array_push($pages, ...array_column($response['hydra:member'], 'id'));
            }
            self::assertSame($all, $pages, $query);
        }
        // Only `translated` has a French node-source: the others follow by id.
        self::assertSame([$this->nodes['translated'], $this->nodes['published']], \array_slice($all, 0, 2));
    }

    /**
     * @param list<object|array<string, mixed>> $items
     *
     * @return list<int>
     */
    private function listed(array $items): array
    {
        return array_map(function (object|array $item): int {
            self::assertInstanceOf(Node::class, $item);

            return (int) $item->getId();
        }, $items);
    }

    private function actor(): Actor
    {
        $user = self::persona(Persona::EDITOR);

        return Actor::fromToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }

    private function chrootId(): int
    {
        return (int) $this->connection()->fetchOne('SELECT id FROM nodes WHERE node_name = ?', [PersonaStory::CHROOT_NODE_NAME]);
    }

    /**
     * @param array<string, array{string|null, string|null}> $sources publication and unpublication dates by locale
     */
    private function create(string $name, ?int $parentId, array $sources, string $nodeType = 'Page', NodeStatus $status = NodeStatus::PUBLISHED, bool $shadow = false): void
    {
        $em = $this->em();
        $parent = null !== $parentId ? $em->find(Node::class, $parentId) : null;
        $type = self::getContainer()->get(NodeTypes::class)->get($nodeType);
        self::assertNotNull($type);
        $node = null;
        foreach ($sources as $locale => [$publishedAt, $unpublishedAt]) {
            $translation = $em->getRepository(Translation::class)->findOneBy(['locale' => $locale]);
            self::assertInstanceOf(Translation::class, $translation);
            $source = null === $node
                ? self::getContainer()->get(UniqueNodeGenerator::class)->generate(nodeType: $type, translation: $translation, parent: $parent, flush: false)
                : new NSPage($node, $translation);
            $node = $source->getNode();
            $source->setTitle($this->marker.' '.$name);
            $source->setPublishedAt(null !== $publishedAt ? new \DateTime($publishedAt) : null);
            $source->setUnpublishedAt(null !== $unpublishedAt ? new \DateTime($unpublishedAt) : null);
            if ($source instanceof NSPage) {
                $source->setSubTitle($this->marker);
            }
            $em->persist($source);
        }
        self::assertInstanceOf(Node::class, $node);
        $node->setStatus($status);
        $node->setShadow($shadow);
        $em->flush();
        $this->nodes[$name] = (int) $node->getId();
        if (null !== $parent) {
            // The back-office purges it on node creation events, not dispatched here.
            self::getContainer()->get(CachedNodeOffspringResolverInterface::class)->purgeOffspringCache($parent);
        }
    }

    /**
     * @return list<int>
     */
    private function ids(Persona $persona, string $query): array
    {
        $response = $this->get('/api/admin/nodes?itemsPerPage=50&search='.$this->marker.'&'.$query, $persona)->toArray();
        $ids = array_column($response['hydra:member'], 'id');
        self::assertCount($response['hydra:totalItems'], $ids);

        return $ids;
    }

    /**
     * @return array<string, mixed>
     */
    private function item(string $name): array
    {
        return $this->get('/api/admin/nodes/'.$this->nodes[$name], Persona::EDITOR)->toArray();
    }

    private function get(string $uri, Persona $persona): ResponseInterface
    {
        return self::createClient()->request('GET', $uri, ['auth_bearer' => self::personaApiToken($persona)['secret']]);
    }
}
