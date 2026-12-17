<?php

declare(strict_types=1);

namespace App\Tests;

use App\GeneratedEntity\NSArticle;
use App\GeneratedEntity\NSBasicBlock;
use App\GeneratedEntity\NSPage;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\UnitOfWork;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\NullLogger;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Entity\RealmNode;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Event\NodesSources\NodesSourcesIndexingEvent;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Realm\RealmResolverInterface;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Preview\PreviewChrootResolver;
use RZ\Roadiz\CoreBundle\Preview\PreviewResolverInterface;
use RZ\Roadiz\CoreBundle\Repository\NodesSourcesRepository;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\SearchEngine\AbstractSolarium;
use RZ\Roadiz\CoreBundle\SearchEngine\ClientRegistry;
use RZ\Roadiz\CoreBundle\SearchEngine\GlobalNodeSourceSearchHandler;
use RZ\Roadiz\CoreBundle\SearchEngine\Message\SolrReindexMessage;
use RZ\Roadiz\CoreBundle\SearchEngine\ReservedFieldResolver;
use RZ\Roadiz\CoreBundle\SearchEngine\NodeSourceSearchHandler;
use RZ\Roadiz\CoreBundle\SearchEngine\SolariumFactoryInterface;
use RZ\Roadiz\CoreBundle\SearchEngine\SolariumNodeSource;
use RZ\Roadiz\CoreBundle\SearchEngine\SolrSearchResultItem;
use RZ\Roadiz\CoreBundle\SearchEngine\SolrSearchResults;
use RZ\Roadiz\CoreBundle\SearchEngine\Subscriber\NodeSourceSearchRealmFilterSubscriber;
use RZ\Roadiz\CoreBundle\SearchEngine\Subscriber\SolariumSubscriber;
use Solarium\Core\Client\Client;
use Solarium\Core\Query\Result\ResultInterface;
use Solarium\QueryType\Select\Query\Query;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Envelope;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Search results follow the same realm rules as API collections: node-sources
 * gated by a DENY realm, and blocks gated by a HIDE_BLOCKS realm, are not
 * returned to a user the realm does not grant.
 */
final class SearchRealmFilteringTest extends KernelTestCase
{
    /**
     * @var list<array{class-string, int}>
     */
    private array $created = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
    }

    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        // Reverse order: realm nodes before realms and nodes.
        foreach (array_reverse($this->created) as [$class, $id]) {
            $entity = $em->find($class, $id);
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }
        $this->clearCache();

        parent::tearDown();
    }

    public function testRealmGatedResultsAreLeftOutForAnonymousUsers(): void
    {
        $public = $this->createSource('Page');
        $denied = $this->createSource('Page', RealmInterface::BEHAVIOUR_DENY);
        $hiddenBlock = $this->createSource('BasicBlock', RealmInterface::BEHAVIOUR_HIDE_BLOCKS);
        $pageWithHiddenBlocks = $this->createSource('Page', RealmInterface::BEHAVIOUR_HIDE_BLOCKS);

        [$results, $query] = $this->search([$public, $denied, $hiddenBlock, $pageWithHiddenBlocks]);

        self::assertSame([$public->getId(), $pageWithHiddenBlocks->getId()], $this->ids($results));
        self::assertSame(2, $results->getResultCount(), 'Dropped results must not be counted.');
        $denyQuery = $query->getFilterQuery('realm_deny')?->getQuery() ?? '';
        self::assertStringStartsWith('*:* -node_realm_ids_is:(', $denyQuery);
        self::assertMatchesRegularExpression('/\\b' . $this->realmIds($denied)[0] . '\\b/', $denyQuery);
        $hideBlocksQuery = $query->getFilterQuery('realm_hide_blocks')?->getQuery() ?? '';
        self::assertStringContainsString('AND node_reachable_b:false)', $hideBlocksQuery);
        self::assertMatchesRegularExpression('/\\b' . $this->realmIds($hiddenBlock)[0] . '\\b/', $hideBlocksQuery);
    }

    /**
     * Same rule as API collections: being a back-end user grants no realm.
     */
    public function testBackendUsersAreFilteredLikeApiCollections(): void
    {
        $public = $this->createSource('Page');
        $denied = $this->createSource('Page', RealmInterface::BEHAVIOUR_DENY);
        $this->logInBackendUser();

        [$results, $query] = $this->search([$public, $denied]);

        self::assertSame([$public->getId()], $this->ids($results));
        self::assertNotNull($query->getFilterQuery('realm_deny'));
    }

    public function testBackOfficeSearchesIgnoreRealms(): void
    {
        $public = $this->createSource('Page');
        $denied = $this->createSource('Page', RealmInterface::BEHAVIOUR_DENY);
        $this->logInBackendUser();

        [$results, $query] = $this->search([$public, $denied], ['ignoreRealms' => true]);

        self::assertSame([$public->getId(), $denied->getId()], $this->ids($results));
        self::assertNull($query->getFilterQuery('realm_deny'));
        self::assertArrayNotHasKey('ignoreRealms', $query->getParams());
    }

    /**
     * Global search runs the realm filter, unless the caller (back-office) asks to ignore realms.
     */
    public function testGlobalSearchFiltersRealmsUnlessAskedNotTo(): void
    {
        $source = new NodesSources(new Node(), new Translation());
        $repository = $this->createMock(NodesSourcesRepository::class);
        $repository->expects(self::exactly(2))
            ->method('findBySearchQuery')
            ->withConsecutive(['secret', 10, false], ['secret', 10, true])
            ->willReturn([new SolrSearchResultItem($source)]);
        $em = $this->createMock(ObjectManager::class);
        $em->method('getRepository')->willReturn($repository);
        $handler = new GlobalNodeSourceSearchHandler($em);

        self::assertSame([$source], $handler->getNodeSourcesBySearchTerm('secret', 10));
        self::assertSame([$source], $handler->getNodeSourcesBySearchTerm('secret', 10, null, true));
    }

    /**
     * Without search engine results, the global search falls back on the database
     * with the same realm rules; back-office searches ignore realms.
     */
    public function testGlobalDatabaseSearchFollowsRealmRules(): void
    {
        $term = 'dbsearch' . bin2hex(random_bytes(4));
        $public = $this->createSource('Page');
        $public->setTitle($term . ' public');
        $denied = $this->createSource('Page', RealmInterface::BEHAVIOUR_DENY);
        $denied->setTitle($term . ' denied');
        $this->em()->flush();
        $this->clearCache();

        // No search engine, as in projects without Solr.
        $repository = new NodesSourcesRepository(
            $this->service(ManagerRegistry::class),
            $this->service(PreviewResolverInterface::class),
            $this->service(EventDispatcherInterface::class),
            $this->service(Security::class),
            null
        );
        $repository->setRealmResolver($this->service(RealmResolverInterface::class));
        $repository->setPreviewChrootResolver($this->service(PreviewChrootResolver::class));
        $em = $this->createMock(ObjectManager::class);
        $em->method('getRepository')->willReturn($repository);
        $handler = new GlobalNodeSourceSearchHandler($em);
        $ids = fn (array $sources) => array_map(fn (NodesSources $source) => $source->getId(), $sources);

        self::assertSame([$public->getId()], $ids($handler->getNodeSourcesBySearchTerm($term, 10)));
        self::assertEqualsCanonicalizing(
            [$public->getId(), $denied->getId()],
            $ids($handler->getNodeSourcesBySearchTerm($term, 10, null, true))
        );
    }

    public function testRealmGatedSourceIndexesOnlyItsTitleAsText(): void
    {
        $public = $this->createSource('Page');
        $denied = $this->createSource('Page', RealmInterface::BEHAVIOUR_DENY);

        $deniedFields = $this->index($denied);
        self::assertSame($this->realmIds($denied), $deniedFields['node_realm_ids_is']);
        // Filter and facet fields are kept: filter queries leave the document out for users the realm does not grant.
        $kept = [
            'title', 'title_txt_en', 'node_status_i', 'node_type_s', 'locale_s',
            SolariumNodeSource::IDENTIFIER_KEY, 'facet_tags_ss', 'all_tags_slugs_ss', 'price_i',
        ];
        foreach ($kept as $field) {
            self::assertArrayHasKey($field, $deniedFields);
        }
        foreach (['tags_txt', 'content_txt_en', 'summary_t'] as $stripped) {
            self::assertArrayNotHasKey($stripped, $deniedFields);
        }
        self::assertSame(['Secret title'], $deniedFields['collection_txt']);

        $publicFields = $this->index($public);
        self::assertSame([], $publicFields['node_realm_ids_is']);
        self::assertArrayHasKey('facet_tags_ss', $publicFields);
        self::assertArrayHasKey('content_txt_en', $publicFields);
    }

    /**
     * Realm ids are indexed: nodes gaining or losing a realm, inherited ones
     * included, are reindexed once the flush is committed.
     */
    public function testRealmNodeChangesReindexTheirNodeAfterFlush(): void
    {
        $sent = [];
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message) use (&$sent): Envelope {
            $sent[] = $message instanceof Envelope ? $message->getMessage() : $message;

            return Envelope::wrap($message);
        });
        $subscriber = new SolariumSubscriber($bus);
        $joined = new RealmNode();
        $joined->setNode($this->createConfiguredMock(Node::class, ['getId' => 12]));
        $left = new RealmNode();
        $left->setNode($this->createConfiguredMock(Node::class, ['getId' => 13]));
        $created = new RealmNode();
        $created->setNode($this->createConfiguredMock(Node::class, ['getId' => null]));

        $unitOfWork = $this->createMock(UnitOfWork::class);
        $unitOfWork->method('getScheduledEntityInsertions')->willReturn([$joined, $created, new \stdClass()]);
        $unitOfWork->method('getScheduledEntityDeletions')->willReturn([$left]);
        $unitOfWork->method('getScheduledEntityUpdates')->willReturn([]);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getUnitOfWork')->willReturn($unitOfWork);

        $subscriber->onFlush(new OnFlushEventArgs($em));
        self::assertSame([], $sent, 'Nothing may be sent before the flush.');
        $subscriber->postFlush();

        self::assertSame([12, 13], array_map(fn (SolrReindexMessage $message) => $message->getIdentifier(), $sent));
    }

    /**
     * Pages aggregate their blocks text: a block gaining or losing a realm leaves stale
     * text in its ancestors documents, which are reindexed too (once each).
     */
    public function testRealmNodeChangesAlsoReindexAncestors(): void
    {
        $sent = [];
        $subscriber = $this->createSolariumSubscriber($sent);
        $page = $this->createConfiguredMock(Node::class, ['getId' => 10]);
        $group = $this->createConfiguredMock(Node::class, ['getId' => 20, 'getParent' => $page]);
        $joined = new RealmNode();
        $joined->setNode($this->createConfiguredMock(Node::class, ['getId' => 30, 'getParent' => $group]));
        $sibling = new RealmNode();
        $sibling->setNode($this->createConfiguredMock(Node::class, ['getId' => 31, 'getParent' => $group]));

        $subscriber->onFlush($this->onFlushArgs([$joined, $sibling]));
        $subscriber->postFlush();

        self::assertEqualsCanonicalizing([30, 20, 10, 31], array_map(fn (SolrReindexMessage $message) => $message->getIdentifier(), $sent));
    }

    public function testRealmBehaviourChangeReindexesItsNodesAndAncestors(): void
    {
        $sent = [];
        $subscriber = $this->createSolariumSubscriber($sent);
        $page = $this->createConfiguredMock(Node::class, ['getId' => 10]);
        $realmNode = new RealmNode();
        $realmNode->setNode($this->createConfiguredMock(Node::class, ['getId' => 30, 'getParent' => $page]));
        $changed = new Realm();
        $changed->getRealmNodes()->add($realmNode);
        $renamed = new Realm();
        $renamed->getRealmNodes()->add($realmNode);

        $subscriber->onFlush($this->onFlushArgs(
            [],
            [$changed, $renamed],
            [[$changed, ['behaviour' => ['none', 'deny']]], [$renamed, ['name' => ['a', 'b']]]],
        ));
        $subscriber->postFlush();

        self::assertEqualsCanonicalizing([30, 10], array_map(fn (SolrReindexMessage $message) => $message->getIdentifier(), $sent));
    }

    /**
     * A field whose serialization groups are all realm groups is only served to users
     * granted a realm with one of them: it is never indexed, whether the node-source is in
     * such a realm, in another one or in none. Fields also holding a public group are.
     */
    public function testFieldsReservedToRealmSerializationGroupsAreNotIndexed(): void
    {
        $term = 'reserved' . bin2hex(random_bytes(4));
        $this->addDetachedRealm('realm_b');
        foreach ([RealmInterface::BEHAVIOUR_NONE, RealmInterface::BEHAVIOUR_HIDE_BLOCKS, null] as $behaviour) {
            $article = $this->createSource('Article', $behaviour, 'realm_a');
            self::assertInstanceOf(NSArticle::class, $article);
            $article->setContent($term . 'content');
            $article->setRealmASecret($term . 'secreta');
            $article->setRealmBSecret($term . 'secretb');
            $this->em()->flush();

            $fields = $this->withSerializationGroups($article, ['realm_a_secret' => ['Realm-A'], 'realm_b_secret' => ['realm_b']], fn () => $this->indexDocument($article));
            self::assertArrayNotHasKey('realm_a_secret_txt_en', $fields);
            self::assertArrayNotHasKey('realm_b_secret_txt_en', $fields, 'A realm group reserves its fields on any node-source.');
            if (RealmInterface::BEHAVIOUR_HIDE_BLOCKS !== $behaviour) {
                self::assertSame($term . 'content', $fields['content_txt_en'] ?? null);
            }
            $collection = $fields['collection_txt_en'] ?? '';
            self::assertIsString($collection);
            self::assertStringNotContainsString($term . 'secreta', $collection);
            self::assertStringNotContainsString($term . 'secretb', $collection);
            self::assertIsArray($fields['collection_txt']);
            self::assertNotContains($term . 'secreta', $fields['collection_txt']);
            self::assertNotContains($term . 'secretb', $fields['collection_txt']);
        }
    }

    public function testFieldsHoldingAPublicGroupAreIndexed(): void
    {
        $term = 'mixed' . bin2hex(random_bytes(4));
        $this->addDetachedRealm('realm_b');
        $article = $this->createSource('Article');
        self::assertInstanceOf(NSArticle::class, $article);
        $article->setRealmBSecret($term . 'secretb');
        $this->em()->flush();

        $fields = $this->withSerializationGroups($article, ['realm_b_secret' => ['nodes_sources_default', 'realm_b']], fn () => $this->indexDocument($article));
        self::assertSame($term . 'secretb', $fields['realm_b_secret_txt_en'] ?? null);
    }

    /**
     * Blocks are only served the realm groups of their page realms: a block field reserved
     * to realm groups is not aggregated in the page document, whatever the page realms.
     */
    public function testBlockFieldsReservedToRealmGroupsAreNotAggregated(): void
    {
        $term = 'blockreserved' . bin2hex(random_bytes(4));
        $this->addDetachedRealm('realm_a');
        foreach ([RealmInterface::BEHAVIOUR_NONE, null] as $behaviour) {
            $page = $this->createSource('Page', $behaviour, 'realm_a');
            self::assertInstanceOf(NSPage::class, $page);
            $page->setContent($term . 'page');
            $block = $this->createSource('BasicBlock', parent: $page->getNode());
            self::assertInstanceOf(NSBasicBlock::class, $block);
            $block->setContent($term . 'secret');
            $this->em()->flush();
            self::assertSame($this->realmIds($page), $this->realmIds($block), 'The block inherits the realms of its page only.');
            $text = $this->indexDocument($page)['collection_txt_en'] ?? '';
            self::assertIsString($text);
            self::assertStringContainsString($term . 'secret', $text, 'Blocks text is aggregated in the page document.');

            $text = $this->withSerializationGroups($block, ['content' => ['Realm-A']], fn () => $this->indexDocument($page))['collection_txt_en'] ?? '';
            self::assertIsString($text);
            self::assertStringContainsString($term . 'page', $text);
            self::assertStringNotContainsString($term . 'secret', $text);
        }
    }

    /**
     * Changing a realm serialization group changes which fields are reserved: the nodes of
     * the node-types holding the old or new group are reindexed, with their ancestors.
     */
    public function testRealmSerializationGroupChangeReindexesNodeTypesHoldingIt(): void
    {
        $page = $this->createSource('Page');
        $article = $this->createSource('Article', parent: $page->getNode());
        self::assertInstanceOf(NSArticle::class, $article);
        $sent = [];
        $subscriber = $this->createSolariumSubscriber($sent, $this->service(ReservedFieldResolver::class));
        $realm = new Realm();

        $this->withSerializationGroups($article, ['realm_b_secret' => ['realm_b']], function () use ($subscriber, $realm): array {
            $subscriber->onFlush($this->onFlushArgs(
                updates: [$realm],
                changeSets: [[$realm, ['serializationGroup' => ['unused_' . bin2hex(random_bytes(4)), 'realm_b']]]],
                nodeRepository: $this->em()->getRepository(Node::class),
            ));

            return [];
        });
        $subscriber->postFlush();

        $reindexed = array_map(fn (SolrReindexMessage $message) => $message->getIdentifier(), $sent);
        self::assertContains($article->getNode()->getId(), $reindexed);
        self::assertContains($page->getNode()->getId(), $reindexed);
    }

    /**
     * A public page aggregates its blocks text, but not the blocks gated by a realm hiding
     * content (deny or hide_blocks), title included, nor their own children.
     */
    public function testRealmGatedBlocksAreNotAggregatedInPublicPages(): void
    {
        $term = 'gated' . bin2hex(random_bytes(4));
        $page = $this->createSource('Page');
        $page->setTitle($term . 'page');
        foreach (['public' => null, 'hidden' => RealmInterface::BEHAVIOUR_HIDE_BLOCKS, 'denied' => RealmInterface::BEHAVIOUR_DENY] as $name => $behaviour) {
            $block = $this->createSource('BasicBlock', $behaviour, parent: $page->getNode());
            self::assertInstanceOf(NSBasicBlock::class, $block);
            $block->setTitle($term . $name . 'title');
            $block->setContent($term . $name . 'content');
            $group = $this->createSource('GroupBlock', $behaviour, parent: $page->getNode());
            $child = $this->createSource('BasicBlock', parent: $group->getNode());
            self::assertInstanceOf(NSBasicBlock::class, $child);
            $child->setContent($term . $name . 'child');
        }
        $this->em()->flush();

        $text = $this->indexDocument($page)['collection_txt_en'] ?? '';
        self::assertIsString($text);
        self::assertStringContainsString($term . 'publiccontent', $text);
        self::assertStringContainsString($term . 'publicchild', $text);
        foreach (['hidden', 'denied'] as $name) {
            self::assertStringNotContainsString($term . $name . 'title', $text);
            self::assertStringNotContainsString($term . $name . 'content', $text);
            self::assertStringNotContainsString($term . $name . 'child', $text);
        }
    }

    /**
     * A page in a DENY realm is indexed by its title only (see NodeSourceSearchRealmFilterSubscriber):
     * the text of its blocks, inheriting its realm or not, never reaches its document.
     */
    public function testDeniedPageDocumentKeepsOnlyItsTitle(): void
    {
        $term = 'denypage' . bin2hex(random_bytes(4));
        $page = $this->createSource('Page');
        self::assertInstanceOf(NSPage::class, $page);
        $page->setTitle($term . 'title');
        $page->setContent($term . 'page');
        $pageRealm = $this->addRealm($page->getNode(), RealmInterface::BEHAVIOUR_DENY);
        $inheriting = $this->createSource('BasicBlock', parent: $page->getNode());
        self::assertInstanceOf(NSBasicBlock::class, $inheriting);
        $inheriting->setContent($term . 'inherited');
        $this->attachRealm($inheriting->getNode(), $pageRealm);
        $this->em()->flush();

        $fields = $this->indexDocument($page);
        self::assertSame([$term . 'title'], $fields['collection_txt']);
        self::assertSame($term . 'title', $fields['collection_txt_en'] ?? null);
    }

    /**
     * Node-types are stored: field serialization groups are only changed in memory while
     * indexing, then restored before any flush.
     *
     * @param array<string, array<string>> $groups field serialization groups, by field name
     * @param callable(): array<string, mixed> $index
     *
     * @return array<string, mixed>
     */
    private function withSerializationGroups(NodesSources $source, array $groups, callable $index): array
    {
        $previous = [];
        foreach ($groups as $name => $fieldGroups) {
            $field = $source->getNode()->getNodeType()->getFieldByName($name);
            self::assertInstanceOf(NodeTypeField::class, $field);
            $previous[$name] = [$field, $field->getSerializationGroups()];
            $field->setSerializationGroups($fieldGroups);
        }
        try {
            return $index();
        } finally {
            foreach ($previous as [$field, $fieldGroups]) {
                $field->setSerializationGroups($fieldGroups);
            }
        }
    }

    /**
     * @param list<object> $sent
     */
    private function createSolariumSubscriber(array &$sent, ?ReservedFieldResolver $reservedFieldResolver = null): SolariumSubscriber
    {
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message) use (&$sent): Envelope {
            $sent[] = $message instanceof Envelope ? $message->getMessage() : $message;

            return Envelope::wrap($message);
        });

        return new SolariumSubscriber($bus, $reservedFieldResolver);
    }

    /**
     * @param list<object>                              $insertions
     * @param list<object>                              $updates
     * @param list<array{object, array<string, mixed>}> $changeSets
     */
    private function onFlushArgs(array $insertions = [], array $updates = [], array $changeSets = [], ?object $nodeRepository = null): OnFlushEventArgs
    {
        $unitOfWork = $this->createStub(UnitOfWork::class);
        $unitOfWork->method('getScheduledEntityInsertions')->willReturn($insertions);
        $unitOfWork->method('getScheduledEntityDeletions')->willReturn([]);
        $unitOfWork->method('getScheduledEntityUpdates')->willReturn($updates);
        $unitOfWork->method('getEntityChangeSet')->willReturnMap($changeSets);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getUnitOfWork')->willReturn($unitOfWork);
        if (null !== $nodeRepository) {
            $em->method('getRepository')->willReturn($nodeRepository);
        }

        return new OnFlushEventArgs($em);
    }

    /**
     * @return array<string, mixed>
     */
    private function indexDocument(NodesSources $source): array
    {
        $this->clearCache();
        $this->service(ReservedFieldResolver::class)->reset();

        return $this->service(SolariumFactoryInterface::class)->createWithNodesSources($source)->getFieldsAssoc();
    }

    private function logInBackendUser(): void
    {
        $user = new User();
        $user->setUsername('search-realm-backend');
        $this->service(TokenStorageInterface::class)->setToken(
            new UsernamePasswordToken($user, 'main', ['ROLE_BACKEND_USER'])
        );
    }

    /**
     * Searches with a Solr client answering the given node-sources, in this order.
     *
     * @param NodesSources[] $sources
     *
     * @return array{0: SolrSearchResults, 1: Query} results and the query sent to Solr
     */
    private function search(array $sources, array $args = []): array
    {
        $this->clearCache();
        $sent = new Query();
        $result = $this->createMock(ResultInterface::class);
        $result->method('getData')->willReturn(['response' => [
            'numFound' => \count($sources),
            'docs' => array_map(fn (NodesSources $source) => [
                'id' => 'ns_' . $source->getId(),
                'document_type_s' => SolariumNodeSource::DOCUMENT_TYPE,
                SolariumNodeSource::IDENTIFIER_KEY => $source->getId(),
            ], $sources),
        ]]);
        $client = $this->createMock(Client::class);
        $client->method('createSelect')->willReturn($sent);
        $client->method('execute')->willReturn($result);
        $container = new Container();
        $container->set('roadiz_core.solr.client', $client);

        $handler = new NodeSourceSearchHandler(
            new ClientRegistry($container),
            $this->em(),
            new NullLogger(),
            new EventDispatcher()
        );
        $handler->setRealmResolver($this->service(RealmResolverInterface::class));
        $results = $handler->search('secret', $args);
        self::assertInstanceOf(SolrSearchResults::class, $results);

        return [$results, $sent];
    }

    /**
     * @return array<int|string|null>
     */
    private function ids(SolrSearchResults $results): array
    {
        return array_map(
            fn (SolrSearchResultItem $item) => $item->getItem() instanceof NodesSources ? $item->getItem()->getId() : null,
            $results->getResultItems()
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function index(NodesSources $source): array
    {
        $event = new NodesSourcesIndexingEvent($source, [
            'title' => 'Secret title',
            'title_txt_en' => 'Secret title',
            'node_status_i' => 20,
            'node_type_s' => 'Page',
            'locale_s' => 'en',
            SolariumNodeSource::IDENTIFIER_KEY => $source->getId(),
            'facet_tags_ss' => ['Secret tag'],
            'all_tags_slugs_ss' => ['secret-tag'],
            'tags_txt' => ['Secret tag'],
            'content_txt_en' => 'Secret content',
            'summary_t' => 'Secret summary',
            'price_i' => 42,
            'collection_txt' => ['Secret title', 'Secret content'],
        ], $this->createMock(AbstractSolarium::class));
        $this->clearCache();
        (new NodeSourceSearchRealmFilterSubscriber($this->service(RealmResolverInterface::class)))->onIndexing($event);

        return $event->getAssociations();
    }

    /**
     * @return array<int|string|null>
     */
    private function realmIds(NodesSources $source): array
    {
        return array_map(
            fn (RealmInterface $realm) => $realm->getId(),
            $this->service(RealmResolverInterface::class)->getRealms($source->getNode())
        );
    }

    private function createSource(string $nodeTypeName, ?string $realmBehaviour = null, ?string $serializationGroup = null, ?Node $parent = null): NodesSources
    {
        $nodeType = $this->service(NodeTypes::class)->get($nodeTypeName);
        $translation = $this->service(TranslationRepository::class)->findDefault();
        self::assertNotNull($nodeType);
        self::assertInstanceOf(Translation::class, $translation);

        $source = $this->service(UniqueNodeGenerator::class)->generate(nodeType: $nodeType, translation: $translation, parent: $parent);
        $source->getNode()->setStatus(Node::PUBLISHED);
        $this->em()->flush();
        $this->created[] = [Node::class, (int) $source->getNode()->getId()];

        if (null !== $realmBehaviour) {
            $this->addRealm($source->getNode(), $realmBehaviour, $serializationGroup);
        }

        return $source;
    }

    /**
     * A role realm without role is granted to nobody.
     */
    private function addRealm(Node $node, string $behaviour, ?string $serializationGroup = null): Realm
    {
        $realm = new Realm();
        $realm->setName('search-realm-' . uniqid());
        $realm->setType(RealmInterface::TYPE_ROLE);
        $realm->setBehaviour($behaviour);
        $realm->setSerializationGroup($serializationGroup);
        $this->persist($realm);

        $realmNode = new RealmNode();
        $realmNode->setNode($node);
        $realmNode->setRealm($realm);
        $realmNode->setInheritanceType(RealmInterface::INHERITANCE_ROOT);
        $this->persist($realmNode);

        return $realm;
    }

    /**
     * Inherited realm node, as applied to descendants.
     */
    private function attachRealm(Node $node, Realm $realm): void
    {
        $realmNode = new RealmNode();
        $realmNode->setNode($node);
        $realmNode->setRealm($realm);
        $realmNode->setInheritanceType(RealmInterface::INHERITANCE_AUTO);
        $this->persist($realmNode);
    }

    private function addDetachedRealm(string $serializationGroup): void
    {
        $realm = new Realm();
        $realm->setName('search-realm-' . uniqid());
        $realm->setType(RealmInterface::TYPE_ROLE);
        $realm->setSerializationGroup($serializationGroup);
        $this->persist($realm);
    }

    private function persist(Realm|RealmNode $entity): void
    {
        $this->em()->persist($entity);
        $this->em()->flush();
        $this->created[] = [$entity::class, (int) $entity->getId()];
    }

    private function clearCache(): void
    {
        $cache = static::getContainer()->get('cache.app');
        self::assertInstanceOf(CacheItemPoolInterface::class, $cache);
        $cache->clear();
    }

    private function em(): EntityManagerInterface
    {
        return $this->service(EntityManagerInterface::class);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    private function service(string $id): object
    {
        $service = static::getContainer()->get($id);
        self::assertInstanceOf($id, $service);

        return $service;
    }
}
