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
use Monolog\Handler\TestHandler;
use Monolog\LogRecord;
use RZ\Roadiz\ApiBundle\Admin\Bulk\NodeTranslateBulkAction;
use RZ\Roadiz\ApiBundle\Admin\Listing\AdminListingRegistry;
use RZ\Roadiz\ApiBundle\Admin\Report\MissingSeoMetadataReport;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodesTags;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\TagTranslation;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Enum\NodeTranslationState;
use RZ\Roadiz\CoreBundle\Node\CachedNodeOffspringResolverInterface;
use RZ\Roadiz\CoreBundle\Node\PageBlockResolver;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\NodeType\NodeTypeClassLocator;
use RZ\Roadiz\CoreBundle\Security\Actor;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * Translation states of nodes (PageBlockResolver), their filter and facets on `GET /api/admin/nodes`, and the `nodeType`, `tags` and
 * `locale` facets, `with[]=tags` and `exists[metaDescription]`; translation of a page with its blocks, alone or in bulk. Every page of a test holds the same marker in its title.
 * Default language: `en`; `de` only exists here.
 */
final class NodeTranslationStateTest extends ApiTestCase
{
    use DoctrineTrait;
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    private const string FACETS = '/api/admin/listings/RZ%5CRoadiz%5CCoreBundle%5CEntity%5CNode/facets';

    private string $marker;
    /** @var array<string, int> node id by name */
    private array $nodes = [];
    /** @var list<int> */
    private array $tags = [];
    /** @var array<string, int> tag id by name */
    private array $tagIds = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->marker = 'state'.bin2hex(random_bytes(5));
        $em = $this->em();
        $em->persist((new Translation())->setLocale('de')->setName('Deutsch '.$this->marker)->setAvailable(true));
        $em->flush();
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach (array_reverse($this->nodes) as $id) {
            $this->connection()->executeStatement('DELETE FROM nodes WHERE id = ?', [$id]);
        }
        foreach ($this->tags as $id) {
            $this->connection()->executeStatement('DELETE FROM tags WHERE id = ?', [$id]);
        }
        $this->connection()->executeStatement("DELETE FROM translations WHERE locale = 'de'");
        parent::tearDown();
    }

    /**
     * One page by rule: its blocks, and its expected state in `de`.
     */
    public function testRules(): void
    {
        $all = ['en', 'de'];
        $this->page('no source', ['en']);
        $this->page('no block', $all);

        $this->page('translated', $all);
        $this->block('translated block', 'translated', $all);

        $this->page('gap', $all);
        $this->block('gap block', 'gap', ['en', 'fr']);

        $this->page('nested gap', $all);
        $this->block('nested group', 'nested gap', $all, 'GroupBlock');
        $this->block('nested block', 'nested group', ['en']);

        $this->page('invisible', $all);
        $this->block('invisible block', 'invisible', ['en'], visible: false);
        $this->page('draft', $all);
        $this->block('draft block', 'draft', ['en'], status: NodeStatus::DRAFT);
        $this->page('scheduled', $all);
        $this->block('scheduled block', 'scheduled', ['en'], publishedAt: '+1 day');
        $this->page('nested in invisible', $all);
        $this->block('invisible group', 'nested in invisible', $all, 'GroupBlock', visible: false);
        $this->block('block of invisible', 'invisible group', ['en']);

        // Made for French only, with what it holds.
        $this->page('other language', $all);
        $this->block('french group', 'other language', ['fr'], 'GroupBlock');
        $this->block('block of french', 'french group', ['en']);

        // The gap is that of the sub-page.
        $this->page('parent', $all);
        $this->page('sub-page', $all, 'parent');
        $this->block('block of sub-page', 'sub-page', ['en']);
        $this->page('parent of untranslated', $all);
        $this->page('untranslated sub-page', ['en'], 'parent of untranslated');

        // Items of a list, and shared blocks, are not blocks of the page; the placement is.
        $this->page('list', $all);
        $this->block('container', 'list', $all, 'GroupBlock', container: true);
        $this->block('item', 'container', ['en']);
        $this->page('holds shared', $all);
        $this->block('shared container', 'holds shared', ['en'], 'SharedBlocks');
        $this->block('shared block', 'shared container', ['en']);
        $this->page('places shared', $all);
        $this->block('placement', 'places shared', ['en'], 'AliasBlock');

        $expected = [
            'no source' => 'missing', 'no block' => 'complete', 'translated' => 'complete', 'gap' => 'partial', 'nested gap' => 'partial',
            'invisible' => 'complete', 'draft' => 'complete', 'scheduled' => 'complete', 'nested in invisible' => 'complete',
            'other language' => 'complete', 'parent' => 'complete', 'sub-page' => 'partial', 'parent of untranslated' => 'complete',
            'untranslated sub-page' => 'missing', 'list' => 'complete', 'holds shared' => 'complete', 'places shared' => 'partial',
            // A block is complete with its node-source, whatever it holds.
            'nested group' => 'complete', 'nested block' => 'missing', 'container' => 'complete',
        ];
        $rows = array_column($this->get('/api/admin/nodes?itemsPerPage=100&search='.$this->marker, Persona::EDITOR)->toArray()['hydra:member'], 'translationState', 'id');
        self::assertSame(['de' => 'partial', 'en' => 'complete', 'fr' => 'missing'], $rows[$this->nodes['gap']]);
        foreach ($expected as $name => $state) {
            self::assertSame($state, $rows[$this->nodes[$name]]['de'], $name);
            self::assertSame($rows[$this->nodes[$name]], $this->get('/api/admin/nodes/'.$this->nodes[$name], Persona::EDITOR)->toArray()['translationState'], $name);
        }

        // The filter finds the same nodes.
        foreach (['complete', 'partial', 'missing'] as $state) {
            self::assertSame(
                array_keys(array_filter($rows, fn (array $row) => $state === $row['de'])),
                $this->ids(Persona::EDITOR, 'translationState[de]='.$state),
                $state,
            );
        }
        self::assertSame(
            array_keys(array_filter($rows, fn (array $row) => 'complete' !== $row['de'])),
            $this->ids(Persona::EDITOR, 'translationState[de]=missing,partial'),
        );

        $blocks = self::getContainer()->get(PageBlockResolver::class);
        $ids = fn (string ...$names): array => array_map(fn (string $name) => $this->nodes[$name], array_values($names));
        self::assertSame($ids('nested group', 'nested block'), $blocks->findBlockIds($this->nodes['nested gap']));
        self::assertSame($ids('invisible group', 'block of invisible'), $blocks->findBlockIds($this->nodes['nested in invisible']));
        self::assertSame([], $blocks->findBlockIds($this->nodes['parent']));
        self::assertSame($ids('container'), $blocks->findBlockIds($this->nodes['list']));
        self::assertSame([], $blocks->findBlockIds($this->nodes['holds shared']));
    }

    /**
     * `translationState` has its own languages, whatever `locale`, and stays inside the chroot.
     */
    public function testCombinations(): void
    {
        $this->page('online', ['en', 'fr', 'de'], $this->chrootId());
        $this->block('online block', 'online', ['en', 'fr']);
        $this->page('offline', ['en', 'fr', 'de'], publishedAt: '+1 day');
        $this->block('offline block', 'offline', ['en', 'fr']);
        $this->page('french', ['en', 'fr']);

        $expected = [
            'locale=fr&website=yes&translationState[de]=partial' => ['online'],
            'locale=fr&website=yes&translationState[de]=partial,missing' => ['online', 'french'],
            'locale=fr&website=scheduled&translationState[de]=partial' => ['offline'],
            'nodeType=Page&translationState[de]=missing&translationState[fr]=complete' => ['french'],
            'nodeType=Page&translationState[de]=partial&translationState[fr]=partial' => [],
            'nodeType=Page&translationState[de]=' => ['online', 'offline', 'french'],
            'nodeType=Page&translationState[de]=complete,partial,missing' => ['online', 'offline', 'french'],
        ];
        foreach ($expected as $query => $names) {
            self::assertSame(array_map(fn (string $name) => $this->nodes[$name], $names), $this->ids(Persona::EDITOR, $query), $query);
        }
        self::assertSame([$this->nodes['online']], $this->ids(Persona::EDITOR_CHROOTED, 'translationState[de]=partial'));

        foreach (['translationState=partial', 'translationState[]=partial', 'translationState[xx]=partial', 'translationState[de]=done', 'translationState[de][]=partial', 'path=/unknown&translationState[de]=done'] as $query) {
            $this->get('/api/admin/nodes?'.$query, Persona::EDITOR);
            self::assertProblemJson(400);
        }
    }

    /**
     * Each count is the total of the collection filtered on the value.
     */
    public function testFacetsMatchTheCollection(): void
    {
        $this->page('a', ['en', 'fr', 'de'], $this->chrootId());
        $this->block('a block', 'a', ['en', 'fr']);
        $this->page('b', ['en', 'fr']);
        $this->page('c', ['fr'], publishedAt: '+1 day');
        $this->tag('a', 'one');
        $this->tag('b', 'one');
        $this->tag('b', 'two');

        $facets = ['nodeType', 'tags', 'locale', 'translationState[de]', 'translationState[en]'];
        foreach ([Persona::EDITOR, Persona::EDITOR_CHROOTED] as $persona) {
            foreach (['', '&nodeType=Page', '&locale=fr&website=yes', '&website=yes', '&translationState[de]=partial,missing', '&tags[]='.$this->tags[0]] as $query) {
                $response = $this->facets($persona, $facets, $query);
                self::assertSame($facets, array_keys($response));
                foreach ($response as $name => $values) {
                    self::assertSame(\count($values), \count(array_unique(array_column($values, 'value'))));
                    foreach ($values as ['value' => $value, 'count' => $count]) {
                        $filter = match ($name) {
                            'tags' => 'tags[]='.$value,
                            'locale' => 'exists[source]=true&locale='.$value,
                            default => $name.'='.$value,
                        };
                        // Repeated parameters replace the filter: only compare where the facet is not filtered.
                        if (!str_contains($query, explode('[', $name)[0])) {
                            self::assertCount($count, $this->ids($persona, $filter.$query), $persona->value.' '.$filter.$query);
                        }
                    }
                }
            }
        }

        $counts = fn (string $name, string $query = '', Persona $persona = Persona::EDITOR): array => array_column($this->facets($persona, [$name], $query)[$name], 'count', 'value');
        self::assertSame(['Page' => 3, 'BasicBlock' => 1], $counts('nodeType'));
        self::assertSame([$this->tags[0] => 2, $this->tags[1] => 1], $counts('tags'));
        self::assertSame([$this->tags[0] => 1], $counts('tags', '', Persona::EDITOR_CHROOTED));
        self::assertSame(['fr' => 3, 'en' => 2, 'de' => 1], $counts('locale', '&nodeType=Page'));
        self::assertSame(['missing' => 2, 'partial' => 1], $counts('translationState[de]', '&nodeType=Page'));
        self::assertSame(['missing' => 1, 'partial' => 1], $counts('translationState[de]', '&nodeType=Page&locale=fr&website=yes'));
        self::assertSame(['partial' => 1], $counts('translationState[de]', '&nodeType=Page&translationState[de]=partial'));

        foreach (['translationState', 'translationState[xx]', 'translationState[de'] as $name) {
            $this->get(self::FACETS.'?'.http_build_query(['facets' => [$name]]), Persona::EDITOR);
            self::assertProblemJson(400);
        }
    }

    /**
     * Bulk actions and saved views take the filter in a JSON body, the export in the query.
     */
    public function testBulkViewAndExport(): void
    {
        $this->page('partial', ['en', 'de']);
        $this->block('partial block', 'partial', ['en']);
        $this->page('missing', ['en']);
        $this->page('complete', ['en', 'de']);
        $filters = ['search' => $this->marker, 'nodeType' => ['Page'], 'translationState' => ['de' => 'missing,partial']];

        $result = $this->post('/api/admin/nodes/bulk/hide?dryRun=1', ['filters' => $filters])->toArray();
        self::assertSame(2, $result['matched']);

        $view = $this->post('/api/admin/views', ['name' => $this->marker, 'resourceClass' => Node::class, 'filters' => $filters])->toArray();
        try {
            $items = $this->get($view['@id'].'/items', Persona::EDITOR)->toArray();
            self::assertSame([$this->nodes['partial'], $this->nodes['missing']], array_column($items['hydra:member'], 'id'));
        } finally {
            $this->connection()->executeStatement('DELETE FROM api_views WHERE name = ?', [$this->marker]);
        }

        $csv = $this->get('/api/admin/nodes/export/csv?locale=en&'.http_build_query($filters), Persona::EDITOR)->getContent();
        self::assertStringContainsString($this->marker.' missing', $csv);
        self::assertStringNotContainsString($this->marker.' complete', $csv);
    }

    /**
     * `blocks` completes a partial page: every block with a node-source in `from` or in the default translation, not the
     * sub-pages.
     */
    public function testTranslatePageWithItsBlocks(): void
    {
        $this->page('page', ['en', 'de']);
        $this->block('done', 'page', ['en', 'de']);
        $this->block('gap', 'page', ['en', 'fr']);
        $this->block('group', 'page', ['en'], 'GroupBlock');
        $this->block('nested', 'group', ['en']);
        $this->block('nested in done', 'page', ['en', 'de'], 'GroupBlock');
        $this->block('deep gap', 'nested in done', ['en']);
        $this->block('draft', 'page', ['en'], status: NodeStatus::DRAFT);
        $this->block('invisible', 'page', ['en'], visible: false);
        $this->block('deleted', 'page', ['en'], status: NodeStatus::DELETED);
        $this->block('french group', 'page', ['fr'], 'GroupBlock');
        $this->block('in french group', 'french group', ['en']);
        $this->page('sub-page', ['en'], 'page');
        $this->block('block of sub-page', 'sub-page', ['en']);
        $uri = '/api/admin/nodes/'.$this->nodes['page'].'/translate';
        $changes = fn (array $body): array => $this->post($uri.'?dryRun=1', ['to' => 'de', ...$body])->toArray()['changes'];

        $names = ['gap', 'group', 'nested', 'deep gap', 'draft', 'invisible'];
        self::assertEqualsCanonicalizing($this->paths($names, 'de'), array_keys($changes(['blocks' => true])));
        // Copied from French when asked, else from the default language.
        $fromFrench = $changes(['blocks' => true, 'from' => 'fr']);
        self::assertEqualsCanonicalizing($this->paths([...$names, 'french group', 'in french group'], 'de'), array_keys($fromFrench));
        self::assertSame(['fr', 'en'], [$fromFrench[$this->paths(['gap'], 'de')[0]]['to'], $fromFrench[$this->paths(['nested'], 'de')[0]]['to']]);
        // `offspring` wins, and keeps translating everything.
        $offspring = $changes(['offspring' => true]);
        self::assertSame($offspring, $changes(['offspring' => true, 'blocks' => true]));
        self::assertEqualsCanonicalizing($this->paths([...$names, 'deleted', 'french group', 'in french group', 'sub-page', 'block of sub-page'], 'de'), array_keys($offspring));

        self::assertSame('partial', $this->state('page'));
        self::assertSame('complete', $this->post($uri, ['to' => 'de', 'blocks' => true])->toArray()['translationState']['de']);
        // One log, about the page.
        self::assertSame([$this->nodes['page']], $this->loggedNodes());
        self::assertSame('complete', $this->state('page'));
        self::assertSame(['missing', 'missing'], [$this->state('sub-page'), $this->state('french group')]);
        // Nothing left to do, while a node alone is refused once translated.
        self::assertSame([], $changes(['blocks' => true]));
        $this->post($uri, ['to' => 'de', 'blocks' => true]);
        self::assertResponseStatusCodeSame(200);
        $this->post($uri, ['to' => 'de']);
        self::assertProblemJson(422);
    }

    /**
     * "Translate into…" on the pages listed as missing or partial: once done, the filters no longer match them.
     */
    public function testBulkTranslate(): void
    {
        $this->page('partial', ['en', 'de']);
        $this->block('partial block', 'partial', ['en']);
        $this->page('missing', ['en']);
        $this->block('missing block', 'missing', ['en']);
        $this->page('complete', ['en', 'de']);
        $uri = '/api/admin/nodes/bulk/translate';
        $body = [
            'filters' => ['search' => $this->marker, 'nodeType' => ['Page'], 'translationState' => ['de' => 'missing,partial']],
            'parameters' => ['to' => 'de', 'blocks' => true],
        ];
        $paths = $this->paths(['partial block', 'missing', 'missing block'], 'de');

        $summary = fn (array $result): array => [$result['dryRun'], $result['matched'], $result['accepted'], $result['refused']];
        $result = $this->post($uri.'?dryRun=1', $body)->toArray();
        self::assertSame([true, 2, 2, 0], $summary($result));
        self::assertEqualsCanonicalizing($paths, array_keys($result['changes']));
        self::assertSame(['partial', 'missing'], [$this->state('partial'), $this->state('missing')]);
        self::assertSame([], $this->loggedNodes());

        $result = $this->post($uri, $body)->toArray();
        self::assertSame([false, 2, 2, 0], $summary($result));
        self::assertEqualsCanonicalizing($paths, array_keys($result['changes']));
        self::assertSame(['complete', 'complete', 'complete'], array_map($this->state(...), ['partial', 'missing', 'missing block']));
        self::assertEqualsCanonicalizing([$this->nodes['partial'], $this->nodes['missing']], $this->loggedNodes());

        self::assertSame(0, $this->post($uri, $body)->toArray()['matched']);
        // Already translated: accepted, nothing to do, with or without `blocks`.
        foreach ([true, false] as $blocks) {
            $result = $this->post($uri, ['ids' => [$this->nodes['partial'], $this->nodes['complete']], 'parameters' => ['to' => 'de', 'blocks' => $blocks]])->toArray();
            self::assertSame([false, 2, 2, 0, []], [...$summary($result), $result['changes']]);
        }
    }

    /**
     * A page selected with its sub-page is translated once, whatever their order.
     */
    public function testBulkTranslateOverlappingSubtrees(): void
    {
        $this->page('parent', ['en']);
        $this->page('child', ['en'], 'parent');
        $this->page('grandchild', ['en'], 'child');

        $result = $this->post('/api/admin/nodes/bulk/translate', [
            'ids' => [$this->nodes['child'], $this->nodes['parent']],
            'parameters' => ['to' => 'de', 'offspring' => true],
        ])->toArray();
        self::assertSame([2, 2], [$result['matched'], $result['accepted']]);
        self::assertEqualsCanonicalizing($this->paths(['parent', 'child', 'grandchild'], 'de'), array_keys($result['changes']));
        self::assertSame(3, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM nodes_sources ns INNER JOIN translations t ON t.id = ns.translation_id WHERE t.locale = 'de'"));
        self::assertEqualsCanonicalizing([$this->nodes['parent'], $this->nodes['child']], $this->loggedNodes());
    }

    public function testBulkTranslateRightsAndErrors(): void
    {
        $this->page('inside', ['en'], $this->chrootId());
        $this->page('outside', ['en']);
        $uri = '/api/admin/nodes/bulk/translate';
        $parameters = ['to' => 'de', 'blocks' => true];

        // The chroot itself is readable but refused, the node outside is only counted.
        $result = $this->post($uri, ['ids' => [$this->nodes['inside'], $this->nodes['outside'], $this->chrootId()], 'parameters' => $parameters], Persona::EDITOR_CHROOTED)->toArray();
        self::assertSame([3, 1, 2, [$this->chrootId()]], [$result['matched'], $result['accepted'], $result['refused'], $result['refusedIds']]);
        self::assertSame($this->paths(['inside'], 'de'), array_keys($result['changes']));
        self::assertSame(['complete', 'missing'], [$this->state('inside'), $this->state('outside')]);

        $selection = ['ids' => [$this->nodes['outside']]];
        $this->post($uri, [...$selection, 'parameters' => $parameters], readOnly: true);
        self::assertProblemJson(403);
        foreach ([[], ['to' => 'xx'], ['to' => ['de']], ['to' => 'de', 'from' => 'xx'], ['to' => 'de', 'blocks' => 'yes'], ['to' => 'de', 'offspring' => 1]] as $invalid) {
            $this->post($uri.'?dryRun=1', [...$selection, 'parameters' => $invalid]);
            self::assertProblemJson(422);
        }
        self::assertSame('missing', $this->state('outside'));
    }

    /**
     * The selection is refused as a whole, before loading what it reaches.
     */
    public function testBulkTranslateIsBounded(): void
    {
        $this->page('page', ['en']);
        $this->block('block', 'page', ['en']);
        $connection = $this->connection();
        $row = $connection->fetchAssociative('SELECT * FROM nodes WHERE id = ?', [$this->nodes['block']]);
        self::assertIsArray($row);
        unset($row['id']);
        $connection->beginTransaction();
        for ($i = 1; $i < NodeTranslateBulkAction::MAX_SOURCES; ++$i) {
            $connection->insert('nodes', ['node_name' => $this->marker.'-'.$i] + $row);
        }
        $connection->commit();

        foreach (['?dryRun=1', ''] as $query) {
            $problem = $this->post('/api/admin/nodes/bulk/translate'.$query, ['ids' => [$this->nodes['page']], 'parameters' => ['to' => 'de', 'offspring' => true]])->toArray(false);
            self::assertProblemJson(422);
            self::assertStringContainsString((string) (NodeTranslateBulkAction::MAX_SOURCES + 1), $problem['violations'][0]['message']);
        }
        self::assertSame('missing', $this->state('page'));
    }

    /**
     * The state changes with the blocks, which the node does not hold.
     */
    public function testEtagIsStable(): void
    {
        $this->page('page', ['en', 'de']);
        $uri = '/api/admin/nodes/'.$this->nodes['page'];
        $response = $this->get($uri, Persona::EDITOR);
        self::assertSame('complete', $response->toArray()['translationState']['de']);
        $etag = $response->getHeaders()['etag'][0];

        $this->block('block', 'page', ['en']);
        $response = $this->get($uri, Persona::EDITOR);
        self::assertSame('partial', $response->toArray()['translationState']['de']);
        self::assertSame($etag, $response->getHeaders()['etag'][0]);

        self::assertNull($this->get($uri.'/export', Persona::EDITOR)->toArray()['translationState']);
    }

    /**
     * Without the option `tags` is null; with it, the tags are those of the item.
     */
    public function testCollectionWithTags(): void
    {
        $this->page('tagged', ['en']);
        $this->page('untagged', ['en']);
        $this->tag('tagged', 'one');
        $this->tag('tagged', 'two');

        $tags = fn (string $query): array => array_column($this->get('/api/admin/nodes?search='.$this->marker.$query, Persona::EDITOR)->toArray()['hydra:member'], 'tags', 'id');
        self::assertSame([$this->nodes['tagged'] => null, $this->nodes['untagged'] => null], $tags(''));
        foreach (['', '&locale=fr'] as $locale) {
            $expected = $this->get('/api/admin/nodes/'.$this->nodes['tagged'].'?'.$locale, Persona::EDITOR)->toArray()['tags'];
            self::assertSame($this->tags, array_column($expected, 'id'));
            self::assertSame([$this->nodes['tagged'] => $expected, $this->nodes['untagged'] => []], $tags('&with[]=tags'.$locale));
        }
        $this->get('/api/admin/nodes?with[]=realms', Persona::EDITOR);
        self::assertProblemJson(400);
    }

    /**
     * Same definition as the `missing_seo_metadata` report.
     */
    public function testMetaDescription(): void
    {
        $this->page('none', ['en', 'fr']);
        $this->page('described', ['en', 'fr'], meta: ['en' => 'A meta-description of more than twenty characters.']);
        $this->page('short', ['en'], meta: ['en' => 'Too short']);
        $this->page('fallback', ['en'], content: 'A content of more than twenty characters.');
        $this->page('hidden', ['en'], noIndex: true);
        $this->block('block', 'none', ['en']);

        $expected = [
            'exists[metaDescription]=false&locale=en' => ['none', 'short'],
            'exists[metaDescription]=false&locale=fr' => ['none', 'described'],
            'exists[metaDescription]=false&locale=fr&website=yes&translationState[de]=missing' => ['none', 'described'],
            'exists[metaDescription]=false&locale=fr&website=no' => [],
            'exists[metaDescription]=true&locale=en' => ['described', 'fallback'],
            'exists[metaDescription]=false&locale=de' => [],
            'exists[metaDescription]=false' => ['none', 'described', 'short'],
        ];
        foreach ($expected as $query => $names) {
            self::assertSame(array_map(fn (string $name) => $this->nodes[$name], $names), $this->ids(Persona::EDITOR, $query), $query);
        }
        self::assertSame([['value' => 'fr', 'count' => 2], ['value' => 'en', 'count' => 2]], array_reverse($this->facets(Persona::EDITOR, ['locale'], '&exists[metaDescription]=false')['locale']));

        // Published nodes without meta-description, on the whole site.
        foreach ([Persona::EDITOR, Persona::EDITOR_CHROOTED] as $persona) {
            [$rows] = self::getContainer()->get(MissingSeoMetadataReport::class)->run($this->actor($persona), ['locale' => 'en'], 0, 1000);
            $reported = array_column(array_filter($rows, fn (array $row) => \in_array('metaDescription', $row['missing'], true)), 'node');
            $listing = self::getContainer()->get(AdminListingRegistry::class)->get(Node::class);
            self::assertNotNull($listing);
            [$items] = $listing->page($this->actor($persona), ['locale' => 'en', 'status' => 'published', 'exists' => ['metaDescription' => 'false']], 0, 1000);
            self::assertSame($reported, array_map(fn (object|array $node) => $node instanceof Node ? $node->getId() : null, $items));
        }
    }

    /**
     * One query for the states and one for the tags, whatever the number of nodes.
     */
    public function testQueriesDoNotGrowWithNodes(): void
    {
        foreach (range(1, 6) as $index) {
            $this->page('page '.$index, ['en', 'de']);
            $this->block('block '.$index, 'page '.$index, ['en']);
            $this->tag('page '.$index, 'tag '.$index);
        }
        $pages = array_values(array_filter($this->nodes, fn (string $name) => str_starts_with($name, 'page'), \ARRAY_FILTER_USE_KEY));
        $blocks = self::getContainer()->get(PageBlockResolver::class);
        $repository = self::getContainer()->get(AdminNodeRepository::class);
        // Node-types are read once.
        $blocks->getTranslationStates([]);

        foreach ([[$pages[0]], $pages] as $ids) {
            $em = $this->em();
            $em->clear();
            $before = $this->statements();
            $states = $blocks->getTranslationStates($ids);
            self::assertSame(1, $this->statements() - $before);
            self::assertCount(\count($ids), $states);
            self::assertSame(NodeTranslationState::PARTIAL, $states[$ids[0]]['de']);

            $nodes = $repository->findByIds($ids);
            $before = $this->statements();
            $repository->loadTags($ids);
            foreach ($nodes as $node) {
                foreach ($node->getTags() as $tag) {
                    self::assertSame('en', $tag->getTranslatedTagsByDefaultTranslation()?->getTranslation()->getLocale());
                }
                self::assertCount(1, $node->getTags());
            }
            self::assertSame(1, $this->statements() - $before);
        }
    }

    /**
     * SELECT statements of the connection so far.
     */
    private function statements(): int
    {
        return (int) $this->connection()->fetchAllKeyValue("SHOW SESSION STATUS LIKE 'Com_select'")['Com_select'];
    }

    /**
     * @param list<string>          $locales
     * @param array<string, string> $meta    meta-description by locale
     */
    private function page(string $name, array $locales, string|int|null $parent = null, string $publishedAt = '-1 day', array $meta = [], ?string $content = null, bool $noIndex = false): void
    {
        $this->create($name, 'Page', $parent, $locales, $publishedAt, function (NodesSources $source, string $locale) use ($meta, $content, $noIndex): void {
            $source->setMetaDescription($meta[$locale] ?? '');
            $source->setNoIndex($noIndex);
            self::assertInstanceOf(NSPage::class, $source);
            $source->setContent($content);
        });
    }

    /**
     * @param list<string> $locales
     */
    private function block(string $name, string $parent, array $locales, string $nodeType = 'BasicBlock', NodeStatus $status = NodeStatus::PUBLISHED, bool $visible = true, bool $container = false, string $publishedAt = '-1 day'): void
    {
        $this->create($name, $nodeType, $parent, $locales, $publishedAt, function (NodesSources $source) use ($status, $visible, $container): void {
            $source->getNode()->setStatus($status)->setVisible($visible)->setHidingChildren($container);
        });
    }

    /**
     * @param list<string>                          $locales
     * @param \Closure(NodesSources, string): mixed $configure
     */
    private function create(string $name, string $nodeType, string|int|null $parent, array $locales, string $publishedAt, \Closure $configure): void
    {
        $em = $this->em();
        $type = self::getContainer()->get(NodeTypes::class)->get($nodeType);
        self::assertInstanceOf(NodeType::class, $type);
        $class = self::getContainer()->get(NodeTypeClassLocator::class)->getSourceEntityFullQualifiedClassName($type);
        $parentNode = null !== $parent ? $em->find(Node::class, \is_string($parent) ? $this->nodes[$parent] : $parent) : null;
        $node = null;
        foreach ($locales as $locale) {
            $translation = $em->getRepository(Translation::class)->findOneBy(['locale' => $locale]);
            self::assertInstanceOf(Translation::class, $translation);
            $source = null === $node
                ? self::getContainer()->get(UniqueNodeGenerator::class)->generate(nodeType: $type, translation: $translation, parent: $parentNode, flush: false)
                : new $class($node, $translation);
            self::assertInstanceOf(NodesSources::class, $source);
            $node = $source->getNode();
            $node->setStatus(NodeStatus::PUBLISHED);
            $node->setVisible(true);
            $source->setTitle($this->marker.' '.$name);
            $source->setPublishedAt(new \DateTime($publishedAt));
            $configure($source, $locale);
            $em->persist($source);
        }
        self::assertInstanceOf(Node::class, $node);
        $em->flush();
        $this->nodes[$name] = (int) $node->getId();
        if (null !== $parentNode) {
            // The back-office purges it on node creation events, not dispatched here.
            self::getContainer()->get(CachedNodeOffspringResolverInterface::class)->purgeOffspringCache($parentNode);
        }
    }

    private function tag(string $node, string $name): void
    {
        $em = $this->em();
        $tagName = $this->marker.' '.$name;
        $tag = isset($this->tagIds[$name]) ? $em->find(Tag::class, $this->tagIds[$name]) : null;
        if (null === $tag) {
            $tag = (new Tag())->setTagName($tagName);
            $translation = $em->getRepository(Translation::class)->findOneBy(['locale' => 'en']);
            self::assertInstanceOf(Translation::class, $translation);
            $em->persist($tag);
            $em->persist((new TagTranslation($tag, $translation))->setName($tagName));
            $em->flush();
            $this->tags[] = $this->tagIds[$name] = (int) $tag->getId();
        }
        $entity = $em->find(Node::class, $this->nodes[$node]);
        self::assertInstanceOf(Node::class, $entity);
        $em->persist((new NodesTags())->setNode($entity)->setTag($tag));
        $em->flush();
        $this->connection()->executeStatement('UPDATE nodes_tags SET position = tag_id WHERE node_id = ?', [$this->nodes[$node]]);
    }

    private function state(string $name): string
    {
        return self::getContainer()->get(PageBlockResolver::class)->getTranslationStates([$this->nodes[$name]])[$this->nodes[$name]]['de']->value;
    }

    /**
     * @param list<string> $names
     *
     * @return list<string> change paths of new node-sources
     */
    private function paths(array $names, string $locale): array
    {
        return array_map(fn (string $name) => 'nodes/'.$this->nodes[$name].'/sources/'.$locale, $names);
    }

    /**
     * @return list<int|null> node of each node-source logged by the last request
     */
    private function loggedNodes(): array
    {
        $handler = self::getContainer()->get('monolog.handler.test');
        self::assertInstanceOf(TestHandler::class, $handler);
        $sources = array_filter(array_map(fn (LogRecord $record) => $record->context['entity'] ?? null, $handler->getRecords()), fn (mixed $entity) => $entity instanceof NodesSources);

        return array_values(array_map(fn (NodesSources $source) => $source->getNode()->getId(), $sources));
    }

    private function chrootId(): int
    {
        return (int) $this->connection()->fetchOne('SELECT id FROM nodes WHERE node_name = ?', [PersonaStory::CHROOT_NODE_NAME]);
    }

    private function actor(Persona $persona): Actor
    {
        $user = self::persona($persona);

        return Actor::fromToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }

    /**
     * @return list<int>
     */
    private function ids(Persona $persona, string $query): array
    {
        $response = $this->get('/api/admin/nodes?itemsPerPage=100&search='.$this->marker.'&'.$query, $persona)->toArray();
        $ids = array_column($response['hydra:member'], 'id');
        self::assertCount($response['hydra:totalItems'], $ids);

        return $ids;
    }

    /**
     * @param list<string> $names
     *
     * @return array<string, list<array{value: string|int, count: int}>>
     */
    private function facets(Persona $persona, array $names, string $query): array
    {
        return $this->get(self::FACETS.'?'.http_build_query(['facets' => $names]).'&search='.$this->marker.$query, $persona)->toArray()['facets'];
    }

    private function get(string $uri, Persona $persona): ResponseInterface
    {
        return self::createClient()->request('GET', $uri, ['auth_bearer' => self::personaApiToken($persona)['secret']]);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function post(string $uri, array $body, Persona $persona = Persona::EDITOR, bool $readOnly = false): ResponseInterface
    {
        return self::createClient()->request('POST', $uri, ['auth_bearer' => self::personaApiToken($persona, $readOnly)['secret'], 'json' => $body]);
    }
}
