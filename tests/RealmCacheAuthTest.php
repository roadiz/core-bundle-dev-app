<?php

declare(strict_types=1);

namespace App\Tests;

use ApiPlatform\HttpCache\PurgerInterface;
use ApiPlatform\Metadata\Exception\InvalidArgumentException;
use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\UrlGeneratorInterface;
use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use ApiPlatform\Symfony\Bundle\Test\Client;
use ApiPlatform\Symfony\Doctrine\EventListener\PurgeHttpCacheListener;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Doctrine\Persistence\ManagerRegistry;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Psr\Log\NullLogger;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Cache\CompactTagPurger;
use RZ\Roadiz\CoreBundle\Cache\ReverseProxyCache;
use RZ\Roadiz\CoreBundle\Cache\ReverseProxyCacheLocator;
use RZ\Roadiz\CoreBundle\Doctrine\EventSubscriber\RealmCacheInvalidationSubscriber;
use RZ\Roadiz\CoreBundle\Effect\DeferredEffects;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Entity\RealmNode;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Message\PurgeReverseProxyCacheMessage;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\RealmNodeRepository;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

/**
 * Realm changes must reach the HTTP caches and the realm decisions cache,
 * and realm passwords must only match their clear value.
 */
final class RealmCacheAuthTest extends ApiTestCase
{
    protected static ?bool $alwaysBootKernel = true;

    private const string ROLE = 'ROLE_REALM_CACHE_TEST';

    public function testGrantedBearerResponsesArePrivate(): void
    {
        [$article] = $this->createArticle(RealmInterface::TYPE_ROLE, RealmInterface::BEHAVIOUR_DENY);
        $user = $this->createUser('realm-hdr-'.uniqid().'@test.test', [self::ROLE]);
        $jwt = static::getContainer()->get(JWTTokenManagerInterface::class)->create($user);
        $client = static::createClient();
        $headers = ['Authorization' => 'Bearer '.$jwt];

        foreach ([
            '/api/articles/'.$article->getId() => [],
            '/api/nodes_sources' => ['title' => $article->getTitle()],
            '/api/articles' => ['title' => $article->getTitle()],
        ] as $url => $query) {
            $response = $client->request('GET', $url, ['query' => $query, 'headers' => $headers]);
            self::assertResponseIsSuccessful($url);
            $h = $response->getHeaders(false);
            $cc = $h['cache-control'][0] ?? '';
            self::assertStringContainsString('private', $cc, $url);
            self::assertStringNotContainsString('s-maxage', $cc, $url);
        }
    }

    /**
     * A public node cached anonymously, then put under a DENY realm: the purge
     * must hit at least one cache tag of the cached response.
     */
    public function testJoiningDenyRealmPurgesCachedPublicResponse(): void
    {
        [$article, $realm] = $this->createArticle(RealmInterface::TYPE_ROLE, RealmInterface::BEHAVIOUR_DENY, false);
        $client = static::createClient();
        $tags = $this->anonymousTags($client, '/api/articles/'.$article->getId());
        $listTags = $this->anonymousTags($client, '/api/articles', ['title' => $article->getTitle()]);

        $purged = $this->spyPurge(function (EntityManagerInterface $em) use ($article, $realm): void {
            $realmNode = new RealmNode();
            $realmNode->setNode($em->getReference($article->getNode()::class, $article->getNode()->getId()));
            $realmNode->setRealm($em->getReference(Realm::class, $realm->getId()));
            $realmNode->setInheritanceType(RealmInterface::INHERITANCE_ROOT);
            $em->persist($realmNode);
            $em->flush();
        });
        self::assertNotEmpty(array_intersect($tags, $purged), 'item response not purged');
        self::assertNotEmpty(array_intersect($listTags, $purged), 'collection response not purged');
    }

    /**
     * Node in a HIDE_BLOCKS realm, cached anonymously; realm deleted: its realm nodes go by ON DELETE CASCADE.
     */
    public function testRealmDeletionPurgesCachedPublicResponse(): void
    {
        [$article, $realm] = $this->createArticle(RealmInterface::TYPE_ROLE, RealmInterface::BEHAVIOUR_HIDE_BLOCKS);
        $client = static::createClient();
        $tags = $this->anonymousTags($client, '/api/articles/'.$article->getId());

        $purged = $this->spyPurge(function (EntityManagerInterface $em) use ($realm): void {
            $entity = $em->find(Realm::class, $realm->getId());
            self::assertNotNull($entity);
            $em->remove($entity);
            $em->flush();
        });
        self::assertNotEmpty(array_intersect($tags, $purged), 'item response not purged');
    }

    /**
     * Node already in a NONE realm, cached anonymously; realm switched to DENY.
     */
    public function testRealmBehaviourChangePurgesCachedPublicResponse(): void
    {
        [$article, $realm] = $this->createArticle(RealmInterface::TYPE_ROLE, RealmInterface::BEHAVIOUR_NONE);
        $client = static::createClient();
        $tags = $this->anonymousTags($client, '/api/articles/'.$article->getId());

        $purged = $this->spyPurge(function (EntityManagerInterface $em) use ($realm): void {
            $em->find(Realm::class, $realm->getId())?->setBehaviour(RealmInterface::BEHAVIOUR_DENY);
            $em->flush();
        });
        self::assertNotEmpty(array_intersect($tags, $purged), 'item response not purged');
    }

    /**
     * Nodes are not API resources by default: the purge goes through node-source IRIs.
     */
    public function testRealmBehaviourChangePurgesWithoutNodeResource(): void
    {
        [$article, $realm] = $this->createArticle(RealmInterface::TYPE_ROLE, RealmInterface::BEHAVIOUR_NONE);
        $client = static::createClient();
        $tags = $this->anonymousTags($client, '/api/articles/'.$article->getId());
        $listTags = $this->anonymousTags($client, '/api/articles', ['title' => $article->getTitle()]);

        $purged = $this->spyPurge(function (EntityManagerInterface $em) use ($realm): void {
            $em->find(Realm::class, $realm->getId())?->setBehaviour(RealmInterface::BEHAVIOUR_DENY);
            $em->flush();
        }, false);
        self::assertNotEmpty(array_intersect($tags, $purged), 'item response not purged');
        self::assertNotEmpty(array_intersect($listTags, $purged), 'collection response not purged');
    }

    /**
     * A failing purger is logged: the changes are committed already, the flush must not fail.
     */
    public function testFailingPurgerDoesNotFailFlush(): void
    {
        [, $realm] = $this->createArticle(RealmInterface::TYPE_ROLE, RealmInterface::BEHAVIOUR_NONE);
        $c = static::getContainer();
        $purger = $this->createMock(PurgerInterface::class);
        $purger->method('purge')->willThrowException(new \RuntimeException('Proxy unreachable'));
        $em = $c->get(EntityManagerInterface::class);
        $em->getEventManager()->addEventListener([Events::onFlush, Events::postFlush], new RealmCacheInvalidationSubscriber(
            new TagAwareAdapter(new ArrayAdapter()),
            $c->get('api_platform.iri_converter'),
            $this->createMock(MessageBusInterface::class),
            new ReverseProxyCacheLocator([]),
            new NullLogger(),
            $c->get(RealmNodeRepository::class),
            $purger,
        ));

        $em->find(Realm::class, $realm->getId())?->setBehaviour(RealmInterface::BEHAVIOUR_DENY);
        $em->flush();
        $em->clear();

        self::assertSame(RealmInterface::BEHAVIOUR_DENY, $em->find(Realm::class, $realm->getId())?->getBehaviour());
    }

    /**
     * Reverse proxy pages of the realm nodes are purged too, when frontends are configured.
     */
    public function testRealmBehaviourChangeQueuesReverseProxyPurge(): void
    {
        [$article, $realm] = $this->createArticle(RealmInterface::TYPE_ROLE, RealmInterface::BEHAVIOUR_NONE);
        $messages = [];
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message) use (&$messages): Envelope {
            $messages[] = $message;

            return new Envelope($message);
        });
        $c = static::getContainer();
        $em = $c->get(EntityManagerInterface::class);
        $em->getEventManager()->addEventListener([Events::onFlush, Events::postFlush], new RealmCacheInvalidationSubscriber(
            new TagAwareAdapter(new ArrayAdapter()),
            $c->get('api_platform.iri_converter'),
            $bus,
            new ReverseProxyCacheLocator([new ReverseProxyCache('default', 'varnish', 'example.test', 3)]),
            new NullLogger(),
            $c->get(RealmNodeRepository::class),
        ));

        $em->find(Realm::class, $realm->getId())?->setBehaviour(RealmInterface::BEHAVIOUR_DENY);
        $em->flush();

        $purged = array_map(
            fn (PurgeReverseProxyCacheMessage $message) => $message->getNodeSourceId(),
            array_filter($messages, fn (object $message) => $message instanceof PurgeReverseProxyCacheMessage)
        );
        self::assertContains($article->getId(), $purged);
    }

    /**
     * Node-sources of a realm are purged by batches, from their ids: the same IRIs as from the entities.
     */
    public function testRealmChangePurgesNodeSourcesByBatches(): void
    {
        [$article, $realm] = $this->createArticle(RealmInterface::TYPE_ROLE, RealmInterface::BEHAVIOUR_NONE);
        $c = static::getContainer();
        $em = $c->get(EntityManagerInterface::class);
        $articles = [$article];
        for ($i = 0; $i < 2; ++$i) {
            $other = $c->get(UniqueNodeGenerator::class)->generate(
                nodeType: $c->get(NodeTypes::class)->get('Article') ?? $this->fail('no Article'),
                translation: $c->get(TranslationRepository::class)->findDefault() ?? $this->fail('no translation'),
            );
            $em->persist((new RealmNode())
                ->setNode($other->getNode())
                ->setRealm($realm)
                ->setInheritanceType(RealmInterface::INHERITANCE_NONE));
            $articles[] = $other;
        }
        $em->flush();
        $iriConverter = $c->get('api_platform.iri_converter');
        $expected = array_map(fn (NodesSources $source) => $iriConverter->getIriFromResource($source), $articles);
        $spy = new class implements PurgerInterface {
            /** @var list<list<string>> */
            public array $calls = [];

            public function purge(array $iris): void
            {
                $this->calls[] = $iris;
            }

            public function getResponseHeaders(array $iris): array
            {
                return [];
            }
        };
        $messages = [];
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message) use (&$messages): Envelope {
            $messages[] = $message;

            return new Envelope($message);
        });
        $em->getEventManager()->addEventListener([Events::onFlush, Events::postFlush], new RealmCacheInvalidationSubscriber(
            new TagAwareAdapter(new ArrayAdapter()),
            $iriConverter,
            $bus,
            new ReverseProxyCacheLocator([new ReverseProxyCache('default', 'varnish', 'example.test', 3)]),
            new NullLogger(),
            $c->get(RealmNodeRepository::class),
            $spy,
            batchSize: 2,
        ));

        $em->find(Realm::class, $realm->getId())?->setBehaviour(RealmInterface::BEHAVIOUR_DENY);
        $em->flush();

        self::assertCount(2, $spy->calls);
        self::assertEqualsCanonicalizing($expected, array_merge(...$spy->calls));
        $purgedIds = array_map(
            fn (PurgeReverseProxyCacheMessage $message) => $message->getNodeSourceId(),
            array_values(array_filter($messages, fn (object $message) => $message instanceof PurgeReverseProxyCacheMessage))
        );
        self::assertEqualsCanonicalizing(array_map(fn (NodesSources $source) => $source->getId(), $articles), $purgedIds);
    }

    /**
     * Purged before the realm decisions are invalidated, a response could be cached again with the former ones.
     */
    public function testRealmDecisionsAreInvalidatedBeforeAnyHttpPurge(): void
    {
        [, $firstRealm] = $this->createArticle(RealmInterface::TYPE_ROLE, RealmInterface::BEHAVIOUR_NONE);
        [, $secondRealm] = $this->createArticle(RealmInterface::TYPE_ROLE, RealmInterface::BEHAVIOUR_NONE);
        $order = [];
        $cache = $this->createMock(TagAwareCacheInterface::class);
        $cache->method('invalidateTags')->willReturnCallback(function () use (&$order): bool {
            $order[] = 'realm decisions';

            return true;
        });
        $purger = $this->createMock(PurgerInterface::class);
        $purger->method('purge')->willReturnCallback(function () use (&$order): void {
            $order[] = 'http purge';
        });
        $c = static::getContainer();
        $em = $c->get(EntityManagerInterface::class);
        $effects = $c->get(DeferredEffects::class);
        $em->getEventManager()->addEventListener([Events::onFlush, Events::postFlush], new RealmCacheInvalidationSubscriber(
            $cache,
            $c->get('api_platform.iri_converter'),
            $this->createMock(MessageBusInterface::class),
            new ReverseProxyCacheLocator([]),
            new NullLogger(),
            $c->get(RealmNodeRepository::class),
            new CompactTagPurger($purger, $effects),
            $effects,
        ));

        // One batch, two operations.
        (new TransactionRunner($c->get(ManagerRegistry::class), $effects))->run(function () use ($em, $firstRealm, $secondRealm): void {
            foreach ([$firstRealm, $secondRealm] as $realm) {
                $em->find(Realm::class, $realm->getId())?->setBehaviour(RealmInterface::BEHAVIOUR_DENY);
                $em->flush();
            }
        });

        self::assertSame(['realm decisions', 'http purge', 'http purge'], $order);
    }

    /**
     * Same order outside a run, where API Platform purges as soon as the changes are flushed.
     */
    public function testRealmDecisionsAreInvalidatedBeforeApiPlatformPurges(): void
    {
        $listeners = array_map(
            fn (object $listener) => $listener::class,
            array_values(static::getContainer()->get(EntityManagerInterface::class)->getEventManager()->getListeners(Events::postFlush)),
        );

        self::assertContains(PurgeHttpCacheListener::class, $listeners);
        self::assertLessThan(
            array_search(PurgeHttpCacheListener::class, $listeners, true),
            array_search(RealmCacheInvalidationSubscriber::class, $listeners, true),
        );
    }

    public function testDeletedUserLosesUserRealmGrant(): void
    {
        $user = $this->createUser('realm-del-'.uniqid().'@test.test', ['ROLE_USER']);
        [$article] = $this->createArticle(RealmInterface::TYPE_USER, RealmInterface::BEHAVIOUR_DENY, true, $user);
        $jwt = static::getContainer()->get(JWTTokenManagerInterface::class)->create($user);
        $client = static::createClient();
        self::assertSame(1, $this->countArticle($client, $article, [], $jwt));

        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->remove($em->find(User::class, $user->getId()));
        $em->flush();

        self::assertSame(0, $this->countArticle($client, $article, [], $jwt), 'deleted user still granted (cached decision)');
    }

    public function testStoredHashIsNotAcceptedAsRealmPassword(): void
    {
        [$article, $realm] = $this->createArticle(RealmInterface::TYPE_PLAIN_PASSWORD, RealmInterface::BEHAVIOUR_DENY);
        $client = static::createClient();
        self::assertSame(0, $this->countArticle($client, $article));
        self::assertSame(0, $this->countArticle($client, $article, ['password' => (string) $realm->getPlainPassword()]), 'bcrypt hash accepted as password');
    }

    public function testLegacyPlaintextRealmPasswordIsStillAccepted(): void
    {
        [$article, $realm] = $this->createArticle(RealmInterface::TYPE_PLAIN_PASSWORD, RealmInterface::BEHAVIOUR_DENY);
        static::getContainer()->get(EntityManagerInterface::class)->getConnection()
            ->executeStatement('UPDATE realms SET plain_password = ? WHERE id = ?', ['legacy-secret', $realm->getId()]);
        static::getContainer()->get('cache.app')->clear();

        $client = static::createClient();
        self::assertSame(0, $this->countArticle($client, $article, ['password' => 'wrong-secret']));
        self::assertSame(1, $this->countArticle($client, $article, ['password' => 'legacy-secret']));
    }

    /**
     * @param callable(EntityManagerInterface): void $change
     * @param bool                                   $nodeIsResource false: as in projects without a Node API resource
     *
     * @return string[]
     */
    private function spyPurge(callable $change, bool $nodeIsResource = true): array
    {
        $c = static::getContainer();
        $spy = new class implements PurgerInterface {
            public array $tags = [];

            public function purge(array $iris): void
            {
                array_push($this->tags, ...$iris);
            }

            public function getResponseHeaders(array $iris): array
            {
                return [];
            }
        };
        $listener = new PurgeHttpCacheListener(
            new CompactTagPurger($spy),
            $c->get('api_platform.iri_converter'),
            $c->get('api_platform.resource_class_resolver'),
            $c->get('api_platform.property_accessor'),
            null,
            null,
            $c->get('api_platform.metadata.resource.metadata_collection_factory'),
        );
        $iriConverter = $c->get('api_platform.iri_converter');
        if (!$nodeIsResource) {
            $iriConverter = new readonly class($iriConverter) implements IriConverterInterface {
                public function __construct(private IriConverterInterface $decorated)
                {
                }

                public function getResourceFromIri(string $iri, array $context = [], ?Operation $operation = null): object
                {
                    return $this->decorated->getResourceFromIri($iri, $context, $operation);
                }

                public function getIriFromResource(object|string $resource, int $referenceType = UrlGeneratorInterface::ABS_PATH, ?Operation $operation = null, array $context = []): ?string
                {
                    if ($resource instanceof Node || Node::class === $resource) {
                        throw new InvalidArgumentException('Node is not an API resource.');
                    }

                    return $this->decorated->getIriFromResource($resource, $referenceType, $operation, $context);
                }
            };
        }
        $realmListener = new RealmCacheInvalidationSubscriber(
            new TagAwareAdapter(new ArrayAdapter()),
            $iriConverter,
            $this->createMock(MessageBusInterface::class),
            new ReverseProxyCacheLocator([]),
            new NullLogger(),
            $c->get(RealmNodeRepository::class),
            new CompactTagPurger($spy),
        );
        $em = $c->get(EntityManagerInterface::class);
        if ($nodeIsResource) {
            $em->getEventManager()->addEventListener([Events::preUpdate, Events::onFlush, Events::postFlush], $listener);
        }
        $em->getEventManager()->addEventListener([Events::onFlush, Events::postFlush], $realmListener);
        $change($em);

        return array_values(array_unique($spy->tags));
    }

    /** @return string[] */
    private function anonymousTags(Client $client, string $url, array $query = []): array
    {
        $response = $client->request('GET', $url, ['query' => $query]);
        self::assertResponseIsSuccessful();
        $h = $response->getHeaders(false);
        $raw = $h['cache-tags'][0] ?? $h['xkey'][0] ?? '';

        return array_values(array_filter(preg_split('/[\s,]+/', $raw) ?: []));
    }

    /** @return array{0: NodesSources, 1: Realm} */
    private function createArticle(string $type, string $behaviour, bool $attach = true, ?User $realmUser = null): array
    {
        $c = static::getContainer();
        $em = $c->get(EntityManagerInterface::class);
        $article = $c->get(UniqueNodeGenerator::class)->generate(
            nodeType: $c->get(NodeTypes::class)->get('Article') ?? $this->fail('no Article'),
            translation: $c->get(TranslationRepository::class)->findDefault() ?? $this->fail('no translation'),
        );
        $article->getNode()->setStatus(NodeStatus::PUBLISHED);
        $article->getNode()->setTtl(5);

        $realm = new Realm();
        $realm->setName('realm-cache-'.uniqid());
        $realm->setType($type);
        $realm->setBehaviour($behaviour);
        match ($type) {
            RealmInterface::TYPE_PLAIN_PASSWORD => $realm->setPlainPassword('realm-secret'),
            RealmInterface::TYPE_ROLE => $realm->setRole(self::ROLE),
            RealmInterface::TYPE_USER => $realm->setUsers(new ArrayCollection(null !== $realmUser ? [$em->find(User::class, $realmUser->getId())] : [])),
        };
        $em->persist($realm);
        if ($attach) {
            $rn = new RealmNode();
            $rn->setNode($article->getNode());
            $rn->setRealm($realm);
            $rn->setInheritanceType(RealmInterface::INHERITANCE_ROOT);
            $em->persist($rn);
        }
        $em->flush();
        $c->get('cache.app')->clear();

        return [$article, $realm];
    }

    private function createUser(string $username, array $roles): User
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $user = new User();
        $user->setUsername($username);
        $user->setEmail($username);
        $user->setPassword('not-used');
        $user->setUserRoles($roles);
        $user->setEnabled(true);
        $em->persist($user);
        $em->flush();

        return $user;
    }

    private function countArticle(Client $client, NodesSources $article, array $query = [], ?string $jwt = null): int
    {
        $response = $client->request('GET', '/api/nodes_sources', [
            'query' => ['title' => $article->getTitle(), ...$query],
            'headers' => null !== $jwt ? ['Authorization' => 'Bearer '.$jwt] : [],
        ]);
        self::assertResponseIsSuccessful();

        return $response->toArray(false)['hydra:totalItems'] ?? -1;
    }
}
