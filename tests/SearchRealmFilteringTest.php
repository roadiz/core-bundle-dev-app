<?php

declare(strict_types=1);

namespace App\Tests;

use App\GeneratedEntity\NSArticle;
use App\GeneratedEntity\NSBasicBlock;
use App\GeneratedEntity\NSPage;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Entity\RealmNode;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Realm\RealmResolver;
use RZ\Roadiz\CoreBundle\Realm\RealmResolverInterface;
use RZ\Roadiz\CoreBundle\Repository\AllStatusesNodesSourcesRepository;
use RZ\Roadiz\CoreBundle\Repository\NodesSourcesRepository;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\SearchEngine\GlobalNodeSourceSearchHandler;
use RZ\Roadiz\CoreBundle\SearchEngine\SearchResultItemInterface;
use RZ\Roadiz\SolrBundle\ClientRegistryInterface;
use RZ\Roadiz\SolrBundle\Event\NodeSourceSearchQueryEvent;
use RZ\Roadiz\SolrBundle\Event\NodesSources\NodesSourcesIndexingEvent;
use RZ\Roadiz\SolrBundle\EventListener\NodeSourceSearchRealmFilterSubscriber;
use RZ\Roadiz\SolrBundle\Message\SolrReindexMessage;
use RZ\Roadiz\SolrBundle\NodeSourceSearchHandler;
use RZ\Roadiz\SolrBundle\ReservedFieldResolver;
use RZ\Roadiz\SolrBundle\Solarium\AbstractSolarium;
use RZ\Roadiz\SolrBundle\Solarium\SolariumFactoryInterface;
use RZ\Roadiz\SolrBundle\Solarium\SolariumNodeSource;
use RZ\Roadiz\SolrBundle\SolrSearchResults;
use Solarium\QueryType\Select\Query\Query;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Search results follow the same realm rules as API collections: node-sources
 * gated by a DENY realm, and blocks gated by a HIDE_BLOCKS realm, are not
 * returned to a user the realm does not grant.
 */
final class SearchRealmFilteringTest extends KernelTestCase
{
    public function testRealmGatedResultsAreDroppedForAnonymousUsers(): void
    {
        self::bootKernel();
        $public = $this->createSource('Article');
        $denied = $this->createSource('Article', RealmInterface::BEHAVIOUR_DENY);
        $hiddenBlock = $this->createSource('BasicBlock', RealmInterface::BEHAVIOUR_HIDE_BLOCKS);
        $pageWithHiddenBlocks = $this->createSource('Article', RealmInterface::BEHAVIOUR_HIDE_BLOCKS);

        $results = $this->search([$public, $denied, $hiddenBlock, $pageWithHiddenBlocks]);

        self::assertSame([$public->getId(), $pageWithHiddenBlocks->getId()], $this->ids($results));
        self::assertSame(2, $results->getResultCount(), 'Dropped results must not be counted.');
    }

    public function testSearchQueryLeavesOutRealmGatedDocumentsForAnonymousUsers(): void
    {
        self::bootKernel();
        $denied = $this->createSource('Article', RealmInterface::BEHAVIOUR_DENY);
        $hidingBlocks = $this->createSource('Article', RealmInterface::BEHAVIOUR_HIDE_BLOCKS);
        $deniedRealmId = $this->realmIds($denied)[0];
        $hidingBlocksRealmId = $this->realmIds($hidingBlocks)[0];

        $query = $this->searchQuery();

        $denyQuery = $query->getFilterQuery('realm_deny')?->getQuery() ?? '';
        self::assertStringStartsWith('*:* -node_realm_ids_is:(', $denyQuery);
        self::assertMatchesRegularExpression('/\\b'.$deniedRealmId.'\\b/', $denyQuery);
        self::assertDoesNotMatchRegularExpression('/\\b'.$hidingBlocksRealmId.'\\b/', $denyQuery);
        $hideBlocksQuery = $query->getFilterQuery('realm_hide_blocks')?->getQuery() ?? '';
        self::assertStringContainsString('AND node_reachable_b:false)', $hideBlocksQuery);
        self::assertMatchesRegularExpression('/\\b'.$hidingBlocksRealmId.'\\b/', $hideBlocksQuery);
    }

    /**
     * Without search engine results, the global search falls back on the database
     * (source fields, then node name), with the same realm rules.
     */
    public function testDatabaseSearchFollowsRealmRules(): void
    {
        self::bootKernel();
        $term = 'dbsearch'.bin2hex(random_bytes(4));
        $public = $this->createSource('Article');
        $public->setTitle($term.' public');
        $denied = $this->createSource('Article', RealmInterface::BEHAVIOUR_DENY);
        $denied->setTitle($term.' denied');
        $publicByName = $this->createSource('Article');
        $publicByName->getNode()->setNodeName($term.'-name-public');
        $deniedByName = $this->createSource('Article', RealmInterface::BEHAVIOUR_DENY);
        $deniedByName->getNode()->setNodeName($term.'-name-denied');
        static::getContainer()->get(EntityManagerInterface::class)->flush();

        self::assertEqualsCanonicalizing([$public->getId(), $publicByName->getId()], $this->databaseSearch($term));

        $this->logInBackendUser();
        self::assertEqualsCanonicalizing(
            [$public->getId(), $denied->getId(), $publicByName->getId(), $deniedByName->getId()],
            $this->databaseSearch($term)
        );
    }

    /**
     * @return array<int|string|null>
     */
    private function databaseSearch(string $term): array
    {
        $container = static::getContainer();
        $container->get('cache.app')->clear();
        $container->get(RealmResolver::class)->reset();

        return array_map(
            fn (object $source) => $source instanceof NodesSources ? $source->getId() : null,
            // No search engine, as in projects without Solr.
            (new GlobalNodeSourceSearchHandler(
                $container->get(AllStatusesNodesSourcesRepository::class),
                null,
                $container->get(NodesSourcesRepository::class),
            ))->getNodeSourcesBySearchTerm($term, 10)
        );
    }

    public function testSearchQueryIsNotFilteredForBackendUsers(): void
    {
        self::bootKernel();
        $this->createSource('Article', RealmInterface::BEHAVIOUR_DENY);
        $this->logInBackendUser();

        self::assertNull($this->searchQuery()->getFilterQuery('realm_deny'));
    }

    /**
     * A reachable node-source keeps its own text, so users the realm grants find it by its
     * content: the filter queries leave it out for the others.
     */
    public function testRealmGatedPageIndexesItsOwnText(): void
    {
        self::bootKernel();
        $public = $this->createSource('Article');
        $denied = $this->createSource('Article', RealmInterface::BEHAVIOUR_DENY);
        $hidingBlocks = $this->createSource('Article', RealmInterface::BEHAVIOUR_HIDE_BLOCKS);

        foreach ([$denied, $hidingBlocks] as $source) {
            $fields = $this->index($source);
            self::assertSame($this->realmIds($source), $fields['node_realm_ids_is']);
            foreach (['tags_txt', 'content_txt_en', 'summary_t', 'facet_tags_ss', 'price_i'] as $kept) {
                self::assertArrayHasKey($kept, $fields);
            }
            self::assertSame(['Secret title', 'Secret content'], $fields['collection_txt']);
        }

        $publicFields = $this->index($public);
        self::assertSame([], $publicFields['node_realm_ids_is']);
        self::assertArrayHasKey('content_txt_en', $publicFields);
    }

    /**
     * Blocks in a realm hiding content are searchable only by their title.
     */
    public function testRealmGatedBlockIndexesOnlyItsTitleAsText(): void
    {
        self::bootKernel();
        $hiddenBlock = $this->createSource('BasicBlock', RealmInterface::BEHAVIOUR_HIDE_BLOCKS);
        $deniedBlock = $this->createSource('BasicBlock', RealmInterface::BEHAVIOUR_DENY);

        foreach ([$hiddenBlock, $deniedBlock] as $source) {
            $fields = $this->index($source);
            self::assertSame($this->realmIds($source), $fields['node_realm_ids_is']);
            // Filter and facet fields are kept: filter queries leave the document out for users the realm does not grant.
            foreach (['title', 'title_txt_en', 'node_status_i', 'node_type_s', 'locale_s', SolariumNodeSource::IDENTIFIER_KEY, 'facet_tags_ss', 'facet_tags_slugs_ss', 'all_tags_slugs_ss', 'price_i'] as $kept) {
                self::assertArrayHasKey($kept, $fields);
            }
            foreach (['tags_txt', 'content_txt_en', 'summary_t'] as $stripped) {
                self::assertArrayNotHasKey($stripped, $fields);
            }
            self::assertSame(['Secret title'], $fields['collection_txt']);
        }
    }

    /**
     * Pages aggregate their blocks text in their document, but never text gated by a realm
     * hiding content from a public page.
     */
    public function testRealmGatedBlocksTextIsNotAggregatedInPages(): void
    {
        self::bootKernel();
        $term = 'gated'.bin2hex(random_bytes(4));
        $publicPage = $this->createPage($term.'public');
        $this->createBlock($publicPage, $term.'publicblock');
        $this->createBlock($publicPage, $term.'hiddenblock', RealmInterface::BEHAVIOUR_HIDE_BLOCKS);
        $this->createBlock($publicPage, $term.'deniedblock', RealmInterface::BEHAVIOUR_DENY);

        $publicText = $this->indexDocument($publicPage)['collection_txt_en'] ?? '';
        self::assertIsString($publicText);
        self::assertStringContainsString($term.'public', $publicText);
        self::assertStringContainsString($term.'publicblock', $publicText);
        self::assertStringNotContainsString($term.'hiddenblock', $publicText);
        self::assertStringNotContainsString($term.'deniedblock', $publicText);
    }

    /**
     * A field whose serialization groups are all realm groups is only served to users
     * granted a realm with one of them: it is never indexed, whether the node-source is in
     * such a realm, in another one or in none. Fields also holding a public group are.
     */
    public function testFieldsReservedToRealmSerializationGroupsAreNotIndexed(): void
    {
        self::bootKernel();
        $term = 'reserved'.bin2hex(random_bytes(4));
        $this->addDetachedRealm('realm_b');
        foreach ([RealmInterface::BEHAVIOUR_NONE, RealmInterface::BEHAVIOUR_HIDE_BLOCKS, null] as $behaviour) {
            $article = $this->createSource('Article', $behaviour, serializationGroup: 'realm_a');
            self::assertInstanceOf(NSArticle::class, $article);
            $article->setContent($term.'content');
            $article->setRealmASecret($term.'secreta');
            $article->setRealmBSecret($term.'secretb');
            static::getContainer()->get(EntityManagerInterface::class)->flush();

            $fields = $this->indexDocument($article);
            self::assertArrayNotHasKey('realm_a_secret_txt_en', $fields);
            self::assertArrayNotHasKey('realm_b_secret_txt_en', $fields, 'A realm group reserves its fields on any node-source.');
            self::assertSame($term.'content', $fields['content_txt_en'] ?? null);
            $collection = $fields['collection_txt_en'] ?? '';
            self::assertIsString($collection);
            self::assertStringNotContainsString($term.'secreta', $collection);
            self::assertStringNotContainsString($term.'secretb', $collection);
            self::assertStringContainsString($term.'content', $collection);
            self::assertIsArray($fields['collection_txt']);
            self::assertNotContains($term.'secreta', $fields['collection_txt']);
            self::assertNotContains($term.'secretb', $fields['collection_txt']);
        }
    }

    public function testFieldsHoldingAPublicGroupAreIndexed(): void
    {
        self::bootKernel();
        $term = 'mixed'.bin2hex(random_bytes(4));
        $this->addDetachedRealm('realm_b');
        $this->setFieldSerializationGroups('Article', 'realm_b_secret', ['nodes_sources_default', 'realm_b']);
        $article = $this->createSource('Article');
        self::assertInstanceOf(NSArticle::class, $article);
        $article->setRealmBSecret($term.'secretb');
        static::getContainer()->get(EntityManagerInterface::class)->flush();

        self::assertSame($term.'secretb', $this->indexDocument($article)['realm_b_secret_txt_en'] ?? null);
    }

    /**
     * Blocks are only served the realm groups of their page realms: a block field reserved
     * to realm groups is not aggregated in the page document, whatever the page realms.
     */
    public function testBlockFieldsReservedToRealmGroupsAreNotAggregated(): void
    {
        self::bootKernel();
        $term = 'blockreserved'.bin2hex(random_bytes(4));
        $this->addDetachedRealm('realm_a');
        $this->setFieldSerializationGroups('BasicBlock', 'contenttest', ['realm_a']);

        $em = static::getContainer()->get(EntityManagerInterface::class);
        foreach ([RealmInterface::BEHAVIOUR_NONE, null] as $behaviour) {
            $page = $this->createSource('Page');
            self::assertInstanceOf(NSPage::class, $page);
            if (null !== $behaviour) {
                // Not ROOT: its descendants would inherit the realm.
                $this->addRealm($em, $page->getNode(), $behaviour, 'realm_a', RealmInterface::INHERITANCE_NONE);
            }
            $page->setContent($term.'page');
            $block = $this->createSource('BasicBlock', parent: $page->getNode());
            self::assertInstanceOf(NSBasicBlock::class, $block);
            $block->setContent($term.'public');
            $block->setContenttest($term.'secret');
            $em->flush();
            self::assertSame([], $this->realmIds($block), 'The block must be in no realm.');

            $text = $this->indexDocument($page)['collection_txt_en'] ?? '';
            self::assertIsString($text);
            self::assertStringContainsString($term.'page', $text);
            self::assertStringContainsString($term.'public', $text);
            self::assertStringNotContainsString($term.'secret', $text);
        }
    }

    /**
     * Changing a realm serialization group changes which fields are reserved: the nodes of
     * the node-types holding the old or new group are reindexed, with their ancestors.
     */
    public function testRealmSerializationGroupChangeReindexesNodeTypesHoldingIt(): void
    {
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $page = $this->createSource('Page');
        $article = $this->createSource('Article', parent: $page->getNode());
        $realm = $this->addDetachedRealm('unused_'.bin2hex(random_bytes(4)));
        $transport = static::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $transport->reset();

        $realm->setSerializationGroup('realm_b');
        $em->flush();

        $reindexed = [];
        foreach ($transport->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof SolrReindexMessage && Node::class === $message->getClassname()) {
                $reindexed[] = $message->getIdentifier();
            }
        }
        self::assertContains($article->getNode()->getId(), $reindexed);
        self::assertContains($page->getNode()->getId(), $reindexed);
    }

    /**
     * A public page aggregates its blocks text, but not the blocks gated by a realm hiding
     * content (deny or hide_blocks), title included, nor their own children.
     */
    public function testRealmGatedBlocksAreNotAggregatedInPublicPages(): void
    {
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $term = 'gated'.bin2hex(random_bytes(4));
        $page = $this->createSource('Page');
        $page->setTitle($term.'page');
        foreach (['public' => null, 'hidden' => RealmInterface::BEHAVIOUR_HIDE_BLOCKS, 'denied' => RealmInterface::BEHAVIOUR_DENY] as $name => $behaviour) {
            $block = $this->createSource('BasicBlock', $behaviour, parent: $page->getNode());
            self::assertInstanceOf(NSBasicBlock::class, $block);
            $block->setTitle($term.$name.'title');
            $block->setContent($term.$name.'content');
            $group = $this->createSource('GroupBlock', $behaviour, parent: $page->getNode());
            $child = $this->createSource('BasicBlock', parent: $group->getNode());
            self::assertInstanceOf(NSBasicBlock::class, $child);
            $child->setContent($term.$name.'child');
        }
        $em->flush();

        $text = $this->indexDocument($page)['collection_txt_en'] ?? '';
        self::assertIsString($text);
        self::assertStringContainsString($term.'publiccontent', $text);
        self::assertStringContainsString($term.'publicchild', $text);
        foreach (['hidden', 'denied'] as $name) {
            self::assertStringNotContainsString($term.$name.'title', $text);
            self::assertStringNotContainsString($term.$name.'content', $text);
            self::assertStringNotContainsString($term.$name.'child', $text);
        }
    }

    /**
     * A page in a DENY realm is left out for users the realm does not grant: it keeps the
     * text of its blocks inheriting that realm, whoever runs the indexing, but not of a
     * block gated by another realm. A page in a HIDE_BLOCKS realm stays
     * visible to everyone: it aggregates no block text.
     */
    public function testDeniedPageAggregatesBlocksSharingItsRealm(): void
    {
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $term = 'denypage'.bin2hex(random_bytes(4));
        $deniedPage = $this->createPage($term.'page');
        $pageRealm = $this->addRealm($em, $deniedPage->getNode(), RealmInterface::BEHAVIOUR_DENY);
        $inheriting = $this->createSource('BasicBlock', parent: $deniedPage->getNode());
        self::assertInstanceOf(NSBasicBlock::class, $inheriting);
        $inheriting->setTitle($term.'inherited');
        $otherDeny = $this->createSource('BasicBlock', RealmInterface::BEHAVIOUR_DENY, $deniedPage->getNode());
        self::assertInstanceOf(NSBasicBlock::class, $otherDeny);
        $otherDeny->setTitle($term.'otherdeny');
        $hidingPage = $this->createPage($term.'hidingpage', RealmInterface::BEHAVIOUR_HIDE_BLOCKS);
        $this->createBlock($hidingPage, $term.'hidingpageblock');
        $em->flush();
        // Blocks inherit the page DENY realm when saved.
        self::assertSame([$pageRealm->getId()], $this->realmIds($inheriting));
        self::assertContains($pageRealm->getId(), $this->realmIds($otherDeny));
        self::assertCount(2, $this->realmIds($otherDeny));

        $deniedText = $this->indexDocument($deniedPage)['collection_txt_en'] ?? '';
        self::assertIsString($deniedText);
        self::assertStringContainsString($term.'page', $deniedText);
        self::assertStringContainsString($term.'inherited', $deniedText);
        self::assertStringNotContainsString($term.'otherdeny', $deniedText);

        $hidingText = $this->indexDocument($hidingPage)['collection_txt_en'] ?? '';
        self::assertIsString($hidingText);
        self::assertStringContainsString($term.'hidingpage', $hidingText);
        self::assertStringNotContainsString($term.'hidingpageblock', $hidingText);
    }

    /**
     * Users the realm grants are not filtered: they find the gated page by its own text.
     */
    public function testSearchQueryIsNotFilteredForGrantedUsers(): void
    {
        self::bootKernel();
        $denied = $this->createSource('Article', RealmInterface::BEHAVIOUR_DENY);
        $hidingBlocks = $this->createSource('Article', RealmInterface::BEHAVIOUR_HIDE_BLOCKS);
        $realmIds = [...$this->realmIds($denied), ...$this->realmIds($hidingBlocks)];
        self::assertNotNull($this->searchQuery()->getFilterQuery('realm_deny'));

        $user = new User();
        $user->setUsername('search-realm-member');
        static::getContainer()->get(TokenStorageInterface::class)->setToken(
            new UsernamePasswordToken($user, 'main', ['ROLE_USER', 'ROLE_SEARCH_REALM_TEST'])
        );

        $query = $this->searchQuery();
        $filters = ($query->getFilterQuery('realm_deny')?->getQuery() ?? '').' '.($query->getFilterQuery('realm_hide_blocks')?->getQuery() ?? '');
        foreach ($realmIds as $realmId) {
            self::assertDoesNotMatchRegularExpression('/\\b'.$realmId.'\\b/', $filters);
        }
    }

    public function testBackendUsersGetRealmGatedResults(): void
    {
        self::bootKernel();
        $public = $this->createSource('Article');
        $denied = $this->createSource('Article', RealmInterface::BEHAVIOUR_DENY);

        $this->logInBackendUser();

        self::assertSame([$public->getId(), $denied->getId()], $this->ids($this->search([$public, $denied])));
    }

    private function logInBackendUser(): void
    {
        $user = new User();
        $user->setUsername('search-realm-backend');
        static::getContainer()->get(TokenStorageInterface::class)->setToken(
            new UsernamePasswordToken($user, 'main', ['ROLE_BACKEND_USER'])
        );
    }

    private function createRealmSubscriber(): NodeSourceSearchRealmFilterSubscriber
    {
        $container = static::getContainer();
        $container->get('cache.app')->clear();
        $container->get(RealmResolver::class)->reset();

        return new NodeSourceSearchRealmFilterSubscriber(
            $container->get(RealmResolverInterface::class),
            $container->get(Security::class),
        );
    }

    private function searchQuery(): Query
    {
        $query = new Query();
        $this->createRealmSubscriber()->onSearchQuery(new NodeSourceSearchQueryEvent($query, []));

        return $query;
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
            'node_type_s' => 'Article',
            'locale_s' => 'en',
            SolariumNodeSource::IDENTIFIER_KEY => $source->getId(),
            'facet_tags_ss' => ['Secret tag'],
            'facet_tags_slugs_ss' => ['secret-tag'],
            'all_tags_slugs_ss' => ['secret-tag'],
            'tags_txt' => ['Secret tag'],
            'content_txt_en' => 'Secret content',
            'summary_t' => 'Secret summary',
            'price_i' => 42,
            'collection_txt' => ['Secret title', 'Secret content'],
        ], $this->createMock(AbstractSolarium::class));
        $this->createRealmSubscriber()->onIndexing($event);

        return $event->getAssociations();
    }

    /**
     * @return array<int|string|null>
     */
    private function realmIds(NodesSources $source): array
    {
        return array_map(
            fn (RealmInterface $realm) => $realm->getId(),
            static::getContainer()->get(RealmResolverInterface::class)->getRealms($source->getNode())
        );
    }

    /**
     * @return array<int|string|null>
     */
    private function ids(SolrSearchResults $results): array
    {
        return array_map(
            fn (SearchResultItemInterface $item) => $item->getItem() instanceof NodesSources ? $item->getItem()->getId() : null,
            $results->getResultItems()
        );
    }

    /**
     * Hydrates a Solr response listing the given node-sources, in this order.
     *
     * @param NodesSources[] $sources
     */
    private function search(array $sources): SolrSearchResults
    {
        $container = static::getContainer();
        $container->get('cache.app')->clear();
        $container->get(RealmResolver::class)->reset();

        $handler = new NodeSourceSearchHandler(
            $this->createMock(ClientRegistryInterface::class),
            $container->get(EntityManagerInterface::class),
            new NullLogger(),
            new EventDispatcher(),
            2,
            3,
        );
        $response = ['response' => [
            'numFound' => \count($sources),
            'docs' => array_map(fn (NodesSources $source) => [
                'id' => 'ns_'.$source->getId(),
                'document_type_s' => SolariumNodeSource::DOCUMENT_TYPE,
                SolariumNodeSource::IDENTIFIER_KEY => $source->getId(),
            ], $sources),
        ]];

        $results = (new \ReflectionMethod($handler, 'createSearchResultsFromResponse'))->invoke($handler, $response);
        self::assertInstanceOf(SolrSearchResults::class, $results);

        return $results;
    }

    /**
     * @return array<string, mixed>
     */
    private function indexDocument(NodesSources $source): array
    {
        $container = static::getContainer();
        $container->get('cache.app')->clear();
        $container->get(RealmResolver::class)->reset();
        $container->get(ReservedFieldResolver::class)->reset();

        return $container->get(SolariumFactoryInterface::class)->createWithNodesSources($source)->getFieldsAssoc();
    }

    private function createPage(string $content, ?string $realmBehaviour = null): NSPage
    {
        $page = $this->createSource('Page', $realmBehaviour);
        self::assertInstanceOf(NSPage::class, $page);
        $page->setContent($content);
        static::getContainer()->get(EntityManagerInterface::class)->flush();

        return $page;
    }

    private function createBlock(NodesSources $parent, string $content, ?string $realmBehaviour = null): void
    {
        $block = $this->createSource('BasicBlock', $realmBehaviour, $parent->getNode());
        self::assertInstanceOf(NSBasicBlock::class, $block);
        $block->setContent($content);
        static::getContainer()->get(EntityManagerInterface::class)->flush();
    }

    private function createSource(string $nodeTypeName, ?string $realmBehaviour = null, ?Node $parent = null, ?string $serializationGroup = null): NodesSources
    {
        $container = static::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $nodeType = $container->get(NodeTypes::class)->get($nodeTypeName);
        $translation = $container->get(TranslationRepository::class)->findDefault();
        if (null === $nodeType || null === $translation) {
            $this->fail('Node type or default translation is missing.');
        }

        $source = $container->get(UniqueNodeGenerator::class)->generate(nodeType: $nodeType, translation: $translation, parent: $parent);
        $source->getNode()->setStatus(NodeStatus::PUBLISHED);
        if (null !== $realmBehaviour) {
            $this->addRealm($em, $source->getNode(), $realmBehaviour, $serializationGroup);
        }
        $em->flush();

        return $source;
    }

    /**
     * @param array<string> $groups
     */
    private function setFieldSerializationGroups(string $nodeTypeName, string $fieldName, array $groups): void
    {
        $field = static::getContainer()->get(NodeTypes::class)->get($nodeTypeName)?->getFieldByName($fieldName);
        self::assertNotNull($field);
        $field->setSerializationGroups($groups);
    }

    private function addDetachedRealm(string $serializationGroup): Realm
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $realm = new Realm();
        $realm->setName('search-realm-'.uniqid());
        $realm->setType(RealmInterface::TYPE_ROLE);
        $realm->setRole('ROLE_SEARCH_REALM_TEST');
        $realm->setSerializationGroup($serializationGroup);
        $em->persist($realm);
        $em->flush();

        return $realm;
    }

    private function addRealm(EntityManagerInterface $em, Node $node, string $behaviour, ?string $serializationGroup = null, string $inheritanceType = RealmInterface::INHERITANCE_ROOT): Realm
    {
        $realm = new Realm();
        $realm->setName('search-realm-'.uniqid());
        $realm->setType(RealmInterface::TYPE_ROLE);
        $realm->setRole('ROLE_SEARCH_REALM_TEST');
        $realm->setBehaviour($behaviour);
        $realm->setSerializationGroup($serializationGroup);
        $em->persist($realm);

        $realmNode = new RealmNode();
        $realmNode->setNode($node);
        $realmNode->setRealm($realm);
        $realmNode->setInheritanceType($inheritanceType);
        $em->persist($realmNode);

        return $realm;
    }
}
