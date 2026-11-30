<?php

declare(strict_types=1);

namespace App\Tests;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Entity\RealmNode;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use Symfony\Cmf\Component\Routing\RouteObjectInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/*
 * Functional coverage of realm-based API filtering.
 *
 * Builds its own minimal Article node + DENY-behaviour Realm directly through
 * the entity manager rather than the shared DataFixtures, since no realm
 * fixture exists yet.
 */
final class RealmApiTest extends ApiTestCase
{
    protected static ?bool $alwaysBootKernel = true;

    private const string DENIED_ROLE = 'ROLE_NEVER_GRANTED_TO_ANONYMOUS';

    /**
     * Creates a published Article node placed under a DENY-behaviour Realm
     * that requires a role nobody (especially not an anonymous user) has.
     */
    private function createDeniedArticle(EntityManagerInterface $em): NodesSources
    {
        $container = static::getContainer();
        $articleType = $container->get(NodeTypes::class)->get('Article');
        if (null === $articleType) {
            $this->fail('Article node type is missing.');
        }

        $translation = $container->get(TranslationRepository::class)->findDefault();
        if (null === $translation) {
            $this->fail('Default translation is missing.');
        }

        $article = $container->get(UniqueNodeGenerator::class)->generate(
            nodeType: $articleType,
            translation: $translation,
        );
        $article->getNode()->setStatus(NodeStatus::PUBLISHED);
        $em->flush();

        $realm = new Realm();
        $realm->setName('h2-deny-realm-'.uniqid());
        $realm->setType(RealmInterface::TYPE_ROLE);
        $realm->setBehaviour(RealmInterface::BEHAVIOUR_DENY);
        $realm->setRole(self::DENIED_ROLE);
        $em->persist($realm);

        $realmNode = new RealmNode();
        $realmNode->setNode($article->getNode());
        $realmNode->setRealm($realm);
        $realmNode->setInheritanceType(RealmInterface::INHERITANCE_ROOT);
        $em->persist($realmNode);
        $em->flush();

        // RealmResolver::getGrantedRealms()/getDeniedRealms() cache their
        // result per-user for 1h (Redis-backed cache.app, shared across the
        // whole test run): flush it so this freshly created realm is seen.
        $container->get('cache.app')->clear();

        return $article;
    }

    public function testDenyRealmBlocksAnonymousWebResponseByPath(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $article = $this->createDeniedArticle($em);

        $urlGenerator = static::getContainer()->get(UrlGeneratorInterface::class);
        $path = $urlGenerator->generate(RouteObjectInterface::OBJECT_BASED_ROUTE_NAME, [
            RouteObjectInterface::ROUTE_OBJECT => $article,
        ]);

        static::createClient()->request('GET', '/api/web_response_by_path', [
            'query' => ['path' => $path],
        ]);

        /*
         * Real current behavior: RealmsAwareWebResponseOutputDataTransformerTrait::injectRealms()
         * throws Symfony's UnauthorizedHttpException for a DENY realm the anonymous user isn't
         * granted, which HttpKernel maps to HTTP 401 (not 403, despite the "deny" naming).
         */
        self::assertResponseStatusCodeSame(401);
    }

    /**
     * Guards $node with a DENY-behaviour plain-password Realm, runs $assertions,
     * then removes the realm so the shared test database stays untouched.
     */
    private function withPasswordRealm(Node $node, callable $assertions): void
    {
        $container = static::getContainer();
        $em = $container->get(EntityManagerInterface::class);

        $realm = new Realm();
        $realm->setName('password-deny-realm-'.uniqid());
        $realm->setType(RealmInterface::TYPE_PLAIN_PASSWORD);
        $realm->setBehaviour(RealmInterface::BEHAVIOUR_DENY);
        $realm->setPlainPassword('not-sent-by-anonymous');
        $em->persist($realm);

        $realmNode = new RealmNode();
        $realmNode->setNode($node);
        $realmNode->setRealm($realm);
        $realmNode->setInheritanceType(RealmInterface::INHERITANCE_ROOT);
        $em->persist($realmNode);
        $em->flush();
        $container->get('cache.app')->clear();

        try {
            $assertions();
        } finally {
            $container = static::getContainer();
            $em = $container->get(EntityManagerInterface::class);
            $em->remove($em->find(RealmNode::class, $realmNode->getId()));
            $em->remove($em->find(Realm::class, $realm->getId()));
            $em->flush();
            $container->get('cache.app')->clear();
        }
    }

    private function assertPasswordChallenge(string $path): void
    {
        $response = static::createClient()->request('GET', '/api/web_response_by_path', [
            'query' => ['path' => $path],
        ]);

        self::assertResponseStatusCodeSame(401, sprintf('Path "%s" must answer 401.', $path));
        self::assertStringStartsWith('PasswordQuery', $response->getHeaders(false)['www-authenticate'][0] ?? '');
    }

    private function getHomeNode(): Node
    {
        $home = static::getContainer()->get(EntityManagerInterface::class)->getRepository(Node::class)->findOneBy(['home' => true]);
        if (null === $home) {
            $this->fail('Home node is missing.');
        }

        return $home;
    }

    /**
     * A non-home page guarded by a password realm challenges the visitor.
     */
    public function testPasswordRealmChallengesPage(): void
    {
        $home = $this->getHomeNode();
        $child = $home->getChildren()->first() ?: $this->fail('Home child node is missing.');
        $source = $child->getNodeSources()->first() ?: $this->fail('Home child source is missing.');
        $path = static::getContainer()->get(UrlGeneratorInterface::class)->generate(RouteObjectInterface::OBJECT_BASED_ROUTE_NAME, [
            RouteObjectInterface::ROUTE_OBJECT => $source,
        ]);

        $this->withPasswordRealm($child, fn () => $this->assertPasswordChallenge($path));
    }

    /**
     * The home page itself must challenge the visitor too, instead of hiding behind a 404.
     */
    public function testPasswordRealmChallengesHomePage(): void
    {
        $home = $this->getHomeNode();
        $locale = static::getContainer()->get(TranslationRepository::class)->findDefault()?->getLocale() ?? 'en';

        $this->withPasswordRealm($home, function () use ($locale) {
            $this->assertPasswordChallenge('/');
            $this->assertPasswordChallenge('/'.$locale);
        });
    }

    /**
     * NodesSourcesRealmExtension filters realm-gated NodesSources rows out of
     * collections, mirroring AttributeValueRealmExtension, so a DENY-realm
     * node no longer leaks through /api/nodes_sources for anonymous users.
     */
    public function testAnonymousNodesSourcesCollectionShouldExcludeDenyRealmNode(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $article = $this->createDeniedArticle($em);
        $title = $article->getTitle();

        $response = static::createClient()->request('GET', '/api/nodes_sources', [
            'query' => ['title' => $title],
        ]);
        self::assertResponseIsSuccessful();

        $data = $response->toArray(false);
        $totalItems = $data['hydra:totalItems'] ?? null;

        self::assertSame(
            0,
            $totalItems,
            'DENY-realm NodesSources must not appear in /api/nodes_sources for anonymous users.'
        );
    }
}
