<?php

declare(strict_types=1);

namespace App\Tests;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\GeneratedEntity\NSPage;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use RZ\Roadiz\CoreBundle\Api\Breadcrumbs\NodesSourcesBreadcrumbsFactory;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Attribute;
use RZ\Roadiz\CoreBundle\Entity\AttributeValue;
use RZ\Roadiz\CoreBundle\Entity\AttributeValueTranslation;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodesToNodes;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Entity\RealmNode;
use RZ\Roadiz\CoreBundle\Entity\Role;
use RZ\Roadiz\CoreBundle\Entity\Setting;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Preview\PreviewResolverInterface;
use RZ\Roadiz\CoreBundle\Preview\User\PreviewUser;
use RZ\Roadiz\CoreBundle\Realm\RealmResolverInterface;
use RZ\Roadiz\CoreBundle\Repository\NodesSourcesRepository;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\TwigExtension\AttributesExtension;
use RZ\Roadiz\CoreBundle\TwigExtension\NodesSourcesExtension;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Cmf\Component\Routing\RouteObjectInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Read paths that expose node-sources (breadcrumbs, tree walkers, attribute values,
 * references) must apply realms like the API collections do.
 */
final class RealmReadPathsTest extends ApiTestCase
{
    protected static ?bool $alwaysBootKernel = true;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        foreach (array_reverse($this->created) as [$class, $id]) {
            $entity = $em->find($class, $id);
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }
        static::getContainer()->get('cache.app')->clear();
        parent::tearDown();
    }

    /**
     * Console commands and Messenger workers carry no token, which denies every realm: without
     * any HTTP request, system reads are not filtered. An anonymous visitor has no token either
     * and is filtered.
     */
    public function testFindOneByIsFilteredOnlyWithinARequest(): void
    {
        $source = $this->createPublishedSource('Page');
        $this->attachRealm($this->createRealm(RealmInterface::BEHAVIOUR_DENY), $source->getNode(), RealmInterface::INHERITANCE_NONE);
        $this->resetRealmCaches();
        $container = static::getContainer();
        $container->get(TokenStorageInterface::class)->setToken(null);
        $requestStack = $container->get(RequestStack::class);
        self::assertNull($requestStack->getMainRequest());
        $repository = $container->get(NodesSourcesRepository::class);
        $this->em()->clear();

        self::assertSame($source->getId(), $repository->findOneBy(['id' => $source->getId()])?->getId(), 'System read filtered by realms.');

        $requestStack->push(Request::create('/'));
        try {
            self::assertNull($repository->findOneBy(['id' => $source->getId()]), 'DENY page returned to an anonymous visitor.');
        } finally {
            $requestStack->pop();
        }
    }

    /**
     * Breadcrumbs of a public page must not expose its DENY parent (realm without inheritance).
     */
    public function testBreadcrumbsDoNotExposeDenyParent(): void
    {
        $grandParent = $this->createPublishedSource('Page');
        $grandParent->setTitle('published-grand-parent-' . uniqid());
        $parent = $this->createPublishedSource('Page', $grandParent->getNode());
        $parent->setTitle('deny-parent-title-' . uniqid());
        $marker = 'deny-parent-secret-content-' . uniqid();
        \assert($parent instanceof NSPage);
        $parent->setContent($marker);
        $this->em()->flush();
        $child = $this->createPublishedSource('Page', $parent->getNode());

        $this->attachRealm($this->createRealm(RealmInterface::BEHAVIOUR_DENY), $parent->getNode(), RealmInterface::INHERITANCE_NONE);
        static::getContainer()->get('cache.app')->clear();

        $content = $this->requestWebResponse($child);
        self::assertStringNotContainsString((string) $parent->getTitle(), $content, 'DENY parent title leaked through breadcrumbs.');
        self::assertStringNotContainsString($marker, $content, 'DENY parent content leaked through breadcrumbs.');
        self::assertStringContainsString((string) $grandParent->getTitle(), $content, 'Readable ancestors above a DENY parent stay in breadcrumbs.');
    }

    /**
     * Only realms change breadcrumbs: an unpublished parent stays in them, as in previous versions.
     */
    public function testBreadcrumbsKeepUnpublishedParent(): void
    {
        $grandParent = $this->createPublishedSource('Page');
        $grandParent->setTitle('published-grand-parent-' . uniqid());
        $parent = $this->createPublishedSource('Page', $grandParent->getNode());
        $parent->setTitle('draft-parent-title-' . uniqid());
        $parent->getNode()->setStatus(Node::DRAFT);
        $this->em()->flush();
        $child = $this->createPublishedSource('Page', $parent->getNode());

        $content = $this->requestWebResponse($child);
        self::assertStringContainsString((string) $parent->getTitle(), $content, 'Unpublished parent left out of breadcrumbs.');
        self::assertStringContainsString((string) $grandParent->getTitle(), $content);
    }

    /**
     * The Twig |parent filter must not return a DENY parent.
     */
    public function testTwigParentFilterDoesNotReturnDenyParent(): void
    {
        $this->pushPublicRequest();
        $parent = $this->createPublishedSource('Page');
        $child = $this->createPublishedSource('Page', $parent->getNode());
        $extension = static::getContainer()->get(NodesSourcesExtension::class);
        self::assertSame($parent->getId(), $extension->getParent($child)?->getId(), 'Sanity: a public parent is returned.');

        $this->attachRealm($this->createRealm(RealmInterface::BEHAVIOUR_DENY), $parent->getNode(), RealmInterface::INHERITANCE_NONE);
        static::getContainer()->get('cache.app')->clear();

        self::assertNull($extension->getParent($child), 'DENY parent returned by the |parent filter.');
    }

    /**
     * Back-end users read a DENY parent with the |parent filter, as with findOneBy(): realms gate public delivery.
     */
    public function testTwigParentFilterReturnsDenyParentToBackendUser(): void
    {
        $parent = $this->createPublishedSource('Page');
        $child = $this->createPublishedSource('Page', $parent->getNode());
        $this->attachRealm($this->createRealm(RealmInterface::BEHAVIOUR_DENY), $parent->getNode(), RealmInterface::INHERITANCE_NONE);
        static::getContainer()->get('cache.app')->clear();
        $user = new User();
        $user->setUsername('realm-read-paths-backend');
        static::getContainer()->get(TokenStorageInterface::class)->setToken(
            new UsernamePasswordToken($user, 'main', ['ROLE_BACKEND_USER'])
        );

        self::assertSame($parent->getId(), static::getContainer()->get(NodesSourcesExtension::class)->getParent($child)?->getId());
    }

    /**
     * Only realms change the Twig |parent filter: it returns an unpublished parent, as in previous versions, so that
     * `(ns|parent).title` does not break under a draft parent.
     */
    public function testTwigParentFilterUnpublishedParent(): void
    {
        $parent = $this->createPublishedSource('Page');
        $parent->getNode()->setStatus(Node::DRAFT);
        $this->em()->flush();
        $child = $this->createPublishedSource('Page', $parent->getNode());
        $extension = static::getContainer()->get(NodesSourcesExtension::class);

        self::assertSame($parent->getId(), $extension->getParent($child)?->getId());
    }

    /**
     * Twig node_source_attributes() must not list an attribute value bound to a realm the visitor is not granted.
     */
    public function testTwigAttributesHideValuesOfDeniedRealm(): void
    {
        $page = $this->createPublishedSource('Page');
        $attribute = new Attribute();
        $attribute->setCode('realm-attr-' . uniqid());
        $this->persist($attribute);

        $value = new AttributeValue();
        $value->setAttribute($attribute);
        $value->setNode($page->getNode());
        $value->setRealm($this->createRealm(RealmInterface::BEHAVIOUR_NONE));
        $this->persist($value);
        $valueTranslation = new AttributeValueTranslation();
        $valueTranslation->setAttributeValue($value);
        $valueTranslation->setTranslation($page->getTranslation());
        $valueTranslation->setValue('realm-attribute-value');
        $this->em()->persist($valueTranslation);
        $this->em()->flush();
        $this->em()->clear();

        $page = $this->em()->find(NodesSources::class, $page->getId());
        self::assertNotNull($page);
        self::assertSame([], static::getContainer()->get(AttributesExtension::class)->getNodeSourceAttributeValues($page));
    }

    /**
     * The blocks tree walker of a public page must not list a child block guarded by its own DENY realm.
     */
    public function testWebResponseBlocksDoNotExposeDenyBlock(): void
    {
        $page = $this->createPublishedSource('Page');
        $block = $this->createPublishedSource('BasicBlock', $page->getNode());
        $block->setTitle('deny-block-title-' . uniqid());
        $block->getNode()->setVisible(true);
        $this->em()->flush();

        $this->attachRealm($this->createRealm(RealmInterface::BEHAVIOUR_DENY), $block->getNode(), RealmInterface::INHERITANCE_ROOT);
        static::getContainer()->get('cache.app')->clear();

        // Sanity: the collection extension hides it.
        $response = static::createClient()->request('GET', '/api/nodes_sources', ['query' => ['title' => $block->getTitle()]]);
        self::assertSame(0, $response->toArray(false)['hydra:totalItems'] ?? null);

        $content = $this->requestWebResponse($page);
        self::assertStringNotContainsString((string) $block->getTitle(), $content, 'DENY block leaked through the web response blocks walker.');
    }

    /**
     * The menus tree walker (/api/common_content) must not list a page guarded by a DENY realm.
     */
    public function testCommonContentMenusDoNotExposeDenyPage(): void
    {
        $menu = $this->createPublishedSource('Menu');
        $page = $this->createPublishedSource('Page', $menu->getNode());
        $page->setTitle('deny-menu-page-' . uniqid());
        $page->getNode()->setVisible(true);
        $this->em()->flush();

        $this->attachRealm($this->createRealm(RealmInterface::BEHAVIOUR_DENY), $page->getNode(), RealmInterface::INHERITANCE_ROOT);
        static::getContainer()->get('cache.app')->clear();

        // The common content head needs SEO settings, missing from test fixtures.
        foreach (['site_name', 'seo_description'] as $settingName) {
            if (null === $this->em()->getRepository(Setting::class)->findOneBy(['name' => $settingName])) {
                $this->persist((new Setting())->setName($settingName)->setValue('Realm read paths'));
            }
        }
        $this->em()->clear();
        $response = static::createClient()->request('GET', '/api/common_content');
        self::assertResponseIsSuccessful();
        $content = json_encode($response->toArray(false), \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
        self::assertStringContainsString((string) $menu->getTitle(), $content, 'Sanity: the menu itself is walked.');
        self::assertStringNotContainsString((string) $page->getTitle(), $content, 'DENY page leaked through common_content menus.');
    }

    /**
     * /api/attribute_values must not list the attribute values of a DENY node.
     */
    public function testAttributeValuesOfDenyNodeAreNotListed(): void
    {
        $page = $this->createPublishedSource('Page');
        $this->attachRealm($this->createRealm(RealmInterface::BEHAVIOUR_DENY), $page->getNode(), RealmInterface::INHERITANCE_ROOT);

        $attribute = new Attribute();
        $attribute->setCode('realm-attr-' . uniqid());
        $this->persist($attribute);

        $value = new AttributeValue();
        $value->setAttribute($attribute);
        $value->setNode($page->getNode());
        $this->persist($value);

        $marker = 'deny-attribute-value-' . uniqid();
        $valueTranslation = new AttributeValueTranslation();
        $valueTranslation->setAttributeValue($value);
        $valueTranslation->setTranslation($page->getTranslation());
        $valueTranslation->setValue($marker);
        $this->em()->persist($valueTranslation);
        $this->em()->flush();
        static::getContainer()->get('cache.app')->clear();

        $this->em()->clear();
        $response = static::createClient()->request('GET', '/api/attribute_values', ['query' => ['node.nodeName' => $page->getNode()->getNodeName()]]);
        self::assertResponseIsSuccessful();
        $data = $response->toArray(false);
        $content = json_encode($data, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
        self::assertSame(0, $data['hydra:totalItems'] ?? null, 'Attribute values of a DENY node are listed: ' . $content);
        self::assertStringNotContainsString($marker, $content);
    }

    /**
     * A preview JWT, even carrying ROLE_BACKEND_USER, sent as a plain
     * Bearer must not lift the repository realm filter: node references keep hiding DENY nodes.
     */
    public function testPreviewJwtDoesNotBypassRealmsInReferences(): void
    {
        $denied = $this->createPublishedSource('Page');
        $denied->setTitle('deny-ref-title-' . uniqid());
        $this->em()->flush();
        $this->attachRealm($this->createRealm(RealmInterface::BEHAVIOUR_DENY), $denied->getNode(), RealmInterface::INHERITANCE_ROOT);
        $public = $this->createPublishedSource('Page');
        $this->persist((new NodesToNodes($public->getNode(), $denied->getNode(), $this->referencesField()))->setPosition(1));
        static::getContainer()->get('cache.app')->clear();

        self::assertStringNotContainsString((string) $denied->getTitle(), $this->requestWebResponse($public), 'Sanity: anonymous does not see the DENY reference.');

        // Worst case: a project still requiring ROLE_BACKEND_USER for preview
        $previewRole = 'ROLE_BACKEND_USER';
        // Preview JWTs are issued on behalf of a back-office user, loaded again from its username.
        $user = new User();
        $user->setUsername('preview-user-' . uniqid() . '@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->addRoleEntity($this->realmRole($previewRole));
        $user->setEnabled(true);
        $this->persist($user);
        $jwt = static::getContainer()->get(JWTTokenManagerInterface::class)
            ->create(new PreviewUser($user->getUsername(), [$previewRole]));
        $path = static::getContainer()->get(UrlGeneratorInterface::class)->generate(RouteObjectInterface::OBJECT_BASED_ROUTE_NAME, [
            RouteObjectInterface::ROUTE_OBJECT => $public,
        ]);
        $this->em()->clear();
        $response = static::createClient()->request('GET', '/api/web_response_by_path', [
            'query' => ['path' => $path],
            'headers' => ['Authorization' => 'Bearer ' . $jwt],
        ]);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString((string) $denied->getTitle(), $response->getContent(false), sprintf('Preview JWT (%s) bypasses realms in references.', $previewRole));
    }

    /**
     * Sibling node-sources referenced by the same field, one granted a realm serialization group
     * and the other not, must each get their own fields whatever their order.
     *
     * @dataProvider siblingOrders
     */
    public function testRealmSerializationGroupStaysOnItsNodeSource(bool $grantedFirst): void
    {
        $granted = $this->createPublishedSource('Page');
        $granted->setTitle('granted-sibling-' . uniqid());
        $notGranted = $this->createPublishedSource('Page');
        $notGranted->setTitle('not-granted-sibling-' . uniqid());
        $this->em()->flush();
        $this->attachRealm($this->createPasswordRealm('granted-secret'), $granted->getNode(), RealmInterface::INHERITANCE_NONE);
        $this->attachRealm($this->createPasswordRealm('other-secret'), $notGranted->getNode(), RealmInterface::INHERITANCE_NONE);

        $parent = $this->createPublishedSource('Page');
        foreach ($grantedFirst ? [$granted, $notGranted] : [$notGranted, $granted] as $position => $reference) {
            $this->persist((new NodesToNodes($parent->getNode(), $reference->getNode(), $this->referencesField()))->setPosition($position + 1));
        }
        static::getContainer()->get('cache.app')->clear();

        $data = json_decode($this->requestWebResponse($parent, ['password' => 'granted-secret']), true, 512, \JSON_THROW_ON_ERROR);
        $references = [];
        foreach ($data['item']['nodeReferences'] ?? [] as $reference) {
            $references[$reference['title'] ?? ''] = $reference;
        }
        self::assertArrayHasKey((string) $granted->getTitle(), $references, 'Sanity: references are serialized.');
        self::assertArrayHasKey((string) $notGranted->getTitle(), $references);
        self::assertArrayHasKey('images', $references[(string) $granted->getTitle()], 'Granted realm group lost.');
        self::assertArrayNotHasKey('images', $references[(string) $notGranted->getTitle()], 'Realm group leaked to a sibling.');
    }

    public static function siblingOrders(): array
    {
        return ['granted first' => [true], 'granted last' => [false]];
    }

    /**
     * Breadcrumbs and |parent check realms of all parents with a single query, whatever their
     * depth, and with none when no realm can hide a node from the current user.
     */
    public function testBreadcrumbsRealmQueries(): void
    {
        $this->pushPublicRequest();
        $sources = [$this->createPublishedSource('Page')];
        for ($depth = 1; $depth < 6; ++$depth) {
            $sources[] = $this->createPublishedSource('Page', $sources[$depth - 1]->getNode());
        }
        // Realms exist, but none of those denied to the visitor can hide a node.
        $repository = $this->createRepositoryDenying([$this->createRealm(RealmInterface::BEHAVIOUR_NONE)]);
        self::assertSame(0, $this->countBreadcrumbsQueries($sources[2], $repository), 'Realm query although nothing is denied.');

        $this->attachRealm($this->createRealm(RealmInterface::BEHAVIOUR_DENY), $sources[1]->getNode(), RealmInterface::INHERITANCE_NONE);
        $this->resetRealmCaches();

        self::assertSame(1, $this->countBreadcrumbsQueries($sources[2]));
        self::assertSame(1, $this->countBreadcrumbsQueries($sources[5]), 'Realm queries grow with depth.');
        self::assertSame(1, $this->countParentQueries($sources[2]));

        $this->logIn(['ROLE_BACKEND_USER']);
        $this->resetRealmCaches();

        self::assertSame(0, $this->countBreadcrumbsQueries($sources[5]), 'Realm query for a back-end user.');
        self::assertSame(0, $this->countParentQueries($sources[5]), 'Realm query for a back-end user.');
    }

    private function requestWebResponse(NodesSources $source, array $query = []): string
    {
        $path = static::getContainer()->get(UrlGeneratorInterface::class)->generate(RouteObjectInterface::OBJECT_BASED_ROUTE_NAME, [
            RouteObjectInterface::ROUTE_OBJECT => $source,
        ]);
        $this->em()->clear();
        $response = static::createClient()->request('GET', '/api/web_response_by_path', ['query' => ['path' => $path, ...$query]]);
        self::assertResponseIsSuccessful();

        return json_encode($response->toArray(false), \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
    }

    private function countBreadcrumbsQueries(NodesSources $source, ?NodesSourcesRepository $repository = null): int
    {
        $factory = new NodesSourcesBreadcrumbsFactory($repository ?? static::getContainer()->get(NodesSourcesRepository::class));

        return $this->countAddedQueries(
            function () use ($source): void {
                for ($parent = $source->getParent(); null !== $parent; $parent = $parent->getParent()) {
                    $parent->getNode()->isVisible();
                }
            },
            fn () => $factory->create($source),
        );
    }

    private function countParentQueries(NodesSources $source): int
    {
        $extension = static::getContainer()->get(NodesSourcesExtension::class);

        return $this->countAddedQueries(fn () => $source->getParent(), fn () => $extension->getParent($source));
    }

    /**
     * Queries $measured runs on top of $base (the parent walk any caller already does),
     * realm decisions being resolved beforehand as on any request.
     */
    private function countAddedQueries(callable $base, callable $measured): int
    {
        $resolver = static::getContainer()->get(RealmResolverInterface::class);
        $resolver->getDeniedRealms();
        $connection = $this->em()->getConnection();
        $questions = fn (): int => (int) $connection->fetchAssociative("SHOW SESSION STATUS LIKE 'Questions'")['Value'];
        $count = function (callable $callable) use ($questions): int {
            $before = $questions();
            $callable();

            return $questions() - $before;
        };

        // Base first: it loads the parents, as the walk of $measured would.
        $baseQueries = $count($base);

        return $count($measured) - $baseQueries;
    }

    /**
     * Repository of an anonymous visitor denied exactly $deniedRealms.
     *
     * @param list<Realm> $deniedRealms
     */
    private function createRepositoryDenying(array $deniedRealms): NodesSourcesRepository
    {
        $realmResolver = $this->createMock(RealmResolverInterface::class);
        $realmResolver->method('getDeniedRealms')->willReturn($deniedRealms);
        $container = static::getContainer();
        $repository = new NodesSourcesRepository(
            $container->get(ManagerRegistry::class),
            $container->get(PreviewResolverInterface::class),
            $container->get(EventDispatcherInterface::class),
            $container->get(Security::class),
            null,
        );
        $repository->setRealmResolver($realmResolver);

        return $repository;
    }

    /**
     * @param list<string> $roles
     */
    private function logIn(array $roles): void
    {
        static::getContainer()->get(TokenStorageInterface::class)->setToken(
            new UsernamePasswordToken(new InMemoryUser('realm-read-paths-user', null, $roles), 'main', $roles)
        );
    }

    /**
     * Realms are not applied outside of any HTTP request (console, workers).
     */
    private function pushPublicRequest(): void
    {
        static::getContainer()->get(RequestStack::class)->push(Request::create('/'));
    }

    private function resetRealmCaches(): void
    {
        static::getContainer()->get('cache.app')->clear();
    }

    private function createRealm(string $behaviour): Realm
    {
        $realm = new Realm();
        $realm->setName('realm-' . uniqid());
        $realm->setType(RealmInterface::TYPE_ROLE);
        $realm->setBehaviour($behaviour);
        $realm->setRoleEntity($this->realmRole('ROLE_NEVER_GRANTED_TO_ANONYMOUS'));
        $this->persist($realm);

        return $realm;
    }

    private function createPasswordRealm(string $password): Realm
    {
        $realm = new Realm();
        $realm->setName('realm-' . uniqid());
        $realm->setType(RealmInterface::TYPE_PLAIN_PASSWORD);
        $realm->setBehaviour(RealmInterface::BEHAVIOUR_NONE);
        $realm->setPlainPassword($password);
        $realm->setSerializationGroup('realm_a');
        $this->persist($realm);

        return $realm;
    }

    private function createPublishedSource(string $nodeTypeName, ?Node $parent = null): NodesSources
    {
        $container = static::getContainer();
        $nodeType = $container->get(NodeTypes::class)->get($nodeTypeName);
        $translation = $container->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($nodeType);
        self::assertNotNull($translation);

        $source = $container->get(UniqueNodeGenerator::class)->generate(
            nodeType: $nodeType,
            translation: $translation,
            parent: $parent,
        );
        $source->setPublishedAt(new \DateTime('-1 day'));
        $source->getNode()->setStatus(Node::PUBLISHED);
        $source->getNode()->setVisible(true);
        $this->em()->flush();
        $this->created[] = [Node::class, (int) $source->getNode()->getId()];

        return $source;
    }

    private function attachRealm(Realm $realm, Node $node, string $inheritanceType): void
    {
        $realmNode = new RealmNode();
        $realmNode->setNode($node);
        $realmNode->setRealm($realm);
        $realmNode->setInheritanceType($inheritanceType);
        $this->persist($realmNode);
    }

    private function persist(object $entity): void
    {
        $this->em()->persist($entity);
        $this->em()->flush();
        $this->created[] = [$entity::class, (int) $entity->getId()];
    }

    private function realmRole(string $name): Role
    {
        $role = $this->em()->getRepository(Role::class)->findOneBy(['name' => $name]);
        if (null === $role) {
            $role = new Role($name);
            $this->em()->persist($role);
            $this->em()->flush();
        }

        return $role;
    }

    private function referencesField(): NodeTypeField
    {
        $field = static::getContainer()->get(NodeTypes::class)->get('Page')?->getFieldByName('node_references');
        self::assertInstanceOf(NodeTypeField::class, $field);

        return $field;
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
