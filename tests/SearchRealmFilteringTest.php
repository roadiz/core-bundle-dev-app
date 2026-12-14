<?php

declare(strict_types=1);

namespace App\Tests;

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
use RZ\Roadiz\CoreBundle\SearchEngine\NodeSourceSearchHandler;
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
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getUnitOfWork')->willReturn($unitOfWork);

        $subscriber->onFlush(new OnFlushEventArgs($em));
        self::assertSame([], $sent, 'Nothing may be sent before the flush.');
        $subscriber->postFlush();

        self::assertSame([12, 13], array_map(fn (SolrReindexMessage $message) => $message->getIdentifier(), $sent));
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

    private function createSource(string $nodeTypeName, ?string $realmBehaviour = null): NodesSources
    {
        $nodeType = $this->service(NodeTypes::class)->get($nodeTypeName);
        $translation = $this->service(TranslationRepository::class)->findDefault();
        self::assertNotNull($nodeType);
        self::assertInstanceOf(Translation::class, $translation);

        $source = $this->service(UniqueNodeGenerator::class)->generate(nodeType: $nodeType, translation: $translation);
        $source->getNode()->setStatus(Node::PUBLISHED);
        $this->em()->flush();
        $this->created[] = [Node::class, (int) $source->getNode()->getId()];

        if (null !== $realmBehaviour) {
            $this->addRealm($source->getNode(), $realmBehaviour);
        }

        return $source;
    }

    /**
     * A role realm without role is granted to nobody.
     */
    private function addRealm(Node $node, string $behaviour): void
    {
        $realm = new Realm();
        $realm->setName('search-realm-' . uniqid());
        $realm->setType(RealmInterface::TYPE_ROLE);
        $realm->setBehaviour($behaviour);
        $this->persist($realm);

        $realmNode = new RealmNode();
        $realmNode->setNode($node);
        $realmNode->setRealm($realm);
        $realmNode->setInheritanceType(RealmInterface::INHERITANCE_ROOT);
        $this->persist($realmNode);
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
