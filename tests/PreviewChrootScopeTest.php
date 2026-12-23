<?php

declare(strict_types=1);

namespace App\Tests;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Encoder\JWTEncoderInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Attribute;
use RZ\Roadiz\CoreBundle\Entity\AttributeValue;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodesTags;
use RZ\Roadiz\CoreBundle\Entity\NodesToNodes;
use RZ\Roadiz\CoreBundle\Entity\Redirection;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Node\CachedNodeOffspringResolverInterface;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\NodeRepository;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Routing\RedirectionPathResolver;
use RZ\Roadiz\CoreBundle\TwigExtension\JwtExtension;
use Symfony\Cmf\Component\Routing\RouteObjectInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * In preview mode, a JWT issued to a chrooted user only unveils the unpublished
 * content of its own node subtree: published content stays visible everywhere.
 */
final class PreviewChrootScopeTest extends ApiTestCase
{
    protected static ?bool $alwaysBootKernel = true;

    private string $prefix;
    /** @var array<string, NodesSources> */
    private array $sources = [];
    private ?User $chrootedUser = null;
    private ?User $unrestrictedUser = null;
    private ?Redirection $redirection = null;
    private ?Attribute $attribute = null;
    private ?Tag $tag = null;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $container = static::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $this->prefix = 'pvscope-'.uniqid();

        $this->sources['chroot'] = $this->createPage('chroot', NodeStatus::DRAFT);
        $this->sources['inside'] = $this->createPage('inside', NodeStatus::DRAFT, $this->sources['chroot']->getNode());
        $this->sources['outside'] = $this->createPage('outside', NodeStatus::DRAFT);
        $this->sources['outside_published'] = $this->createPage('outside-published', NodeStatus::PUBLISHED);

        $position = 1;
        foreach (['outside', 'outside_published'] as $target) {
            $em->persist(
                (new NodesToNodes($this->sources['inside']->getNode(), $this->sources[$target]->getNode()))
                    ->setFieldName('node_references')
                    ->setPosition($position++)
            );
        }

        $this->redirection = (new Redirection())
            ->setQuery('/'.$this->prefix.'-redirect')
            ->setRedirectNodeSource($this->sources['outside']);
        $em->persist($this->redirection);

        $this->chrootedUser = $this->createUser('chrooted', $this->sources['chroot']->getNode());
        $this->unrestrictedUser = $this->createUser('unrestricted', null);
        $em->flush();
        $container->get('cache.app')->deleteItem(RedirectionPathResolver::CACHE_KEY);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $container = static::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $offspringResolver = $container->get(CachedNodeOffspringResolverInterface::class);
        // Start from a clean unit of work: managed references would re-persist removed entities.
        $em->clear();

        foreach ([$this->tag, $this->attribute, $this->redirection, $this->chrootedUser, $this->unrestrictedUser] as $entity) {
            if (null !== $entity && null !== $managed = $em->find($entity::class, $entity->getId())) {
                $em->remove($managed);
            }
        }
        $em->flush();

        foreach (array_reverse($this->sources) as $source) {
            $node = $em->find(Node::class, $source->getNode()->getId());
            if (null === $node) {
                continue;
            }
            $offspringResolver->purgeOffspringCache($node);
            foreach ($em->getRepository(NodesToNodes::class)->findBy(['nodeA' => $node]) as $link) {
                $em->remove($link);
            }
            foreach ($em->getRepository(NodesToNodes::class)->findBy(['nodeB' => $node]) as $link) {
                $em->remove($link);
            }
            $em->flush();
            $em->remove($node);
            $em->flush();
        }
        $container->get('cache.app')->deleteItem(RedirectionPathResolver::CACHE_KEY);
        $this->sources = [];
        $this->attribute = null;
        $this->tag = null;

        parent::tearDown();
    }

    public function testJwtOfChrootedUserCarriesChrootClaim(): void
    {
        $jwtManager = static::getContainer()->get(JWTTokenManagerInterface::class);

        $payload = $jwtManager->parse($jwtManager->create($this->getChrootedUser()));
        self::assertSame($this->sources['chroot']->getNode()->getId(), $payload['chroot_id'] ?? null);

        $payload = $jwtManager->parse($jwtManager->create($this->getUnrestrictedUser()));
        self::assertArrayNotHasKey('chroot_id', $payload, 'JWT of a user without chroot must stay unchanged.');
    }

    public function testPreviewJwtOfChrootedUserCarriesChrootClaim(): void
    {
        $container = static::getContainer();
        $user = $this->getChrootedUser();
        $container->get(TokenStorageInterface::class)->setToken(
            new UsernamePasswordToken($user, 'main', $user->getRoles())
        );

        $previewJwt = $container->get(JwtExtension::class)->createPreviewJwt();
        self::assertNotNull($previewJwt);

        $payload = $container->get(JWTTokenManagerInterface::class)->parse($previewJwt);
        self::assertSame($this->sources['chroot']->getNode()->getId(), $payload['chroot_id'] ?? null);
    }

    public function testChrootedPreviewCollectionOnlyShowsDraftsInsideChroot(): void
    {
        self::assertSame(
            ['chroot', 'inside', 'outside-published'],
            $this->getPreviewCollectionTitles($this->createJwt($this->getChrootedUser()))
        );
    }

    public function testUnrestrictedPreviewCollectionIsUnchanged(): void
    {
        self::assertSame(
            ['chroot', 'inside', 'outside', 'outside-published'],
            $this->getPreviewCollectionTitles($this->createJwt($this->getUnrestrictedUser()))
        );
    }

    public function testChrootedPreviewWebResponseByPath(): void
    {
        $jwt = $this->createJwt($this->getChrootedUser());

        $this->requestPreviewWebResponse($jwt, $this->generatePath($this->sources['outside']));
        self::assertResponseStatusCodeSame(404);

        $this->requestPreviewWebResponse($jwt, '/'.$this->prefix.'-redirect');
        self::assertResponseStatusCodeSame(404);

        $this->requestPreviewWebResponse($jwt, $this->generatePath($this->sources['outside_published']));
        self::assertResponseIsSuccessful();

        $data = $this->requestPreviewWebResponse($jwt, $this->generatePath($this->sources['inside']));
        self::assertResponseIsSuccessful();
        self::assertSame(
            ['outside-published'],
            $this->extractTitles($data['item']['nodeReferences'] ?? []),
            'References to drafts outside the chroot must not be normalized.'
        );
    }

    /**
     * Outside the chroot, expired or scheduled content stays hidden however it is read, as it is without preview.
     */
    public function testChrootedPreviewLeavesOutExpiredContentOutsideChroot(): void
    {
        $this->assertHiddenOutsideChroot('expired');
    }

    public function testChrootedPreviewLeavesOutScheduledContentOutsideChroot(): void
    {
        $this->assertHiddenOutsideChroot('scheduled');
    }

    private function assertHiddenOutsideChroot(string $state): void
    {
        $outside = $this->createPageOutsideItsWindow('outside-'.$state, $state);
        $inside = $this->createPageOutsideItsWindow('inside-'.$state, $state, $this->sources['chroot']->getNode());
        $this->redirection?->setRedirectNodeSource($outside);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        foreach ([$outside, $inside, $this->sources['outside_published']] as $source) {
            $em->persist((new AttributeValue())->setNode($source->getNode())->setAttribute($this->getAttribute()));
        }
        $em->flush();

        $jwt = $this->createJwt($this->getChrootedUser());
        self::assertSame(['chroot', 'inside', 'inside-'.$state, 'outside-published'], $this->getPreviewCollectionTitles($jwt));
        self::assertSame(2, $this->countPreviewAttributeValues($jwt));
        $this->requestPreviewWebResponse($jwt, $this->generatePath($inside));
        self::assertResponseIsSuccessful();
        $this->requestPreviewWebResponse($jwt, $this->generatePath($outside));
        self::assertResponseStatusCodeSame(404);
        $this->requestPreviewWebResponse($jwt, '/'.$this->prefix.'-redirect');
        self::assertResponseStatusCodeSame(404);

        $jwt = $this->createJwt($this->getUnrestrictedUser());
        self::assertContains('outside-'.$state, $this->getPreviewCollectionTitles($jwt));
        self::assertSame(3, $this->countPreviewAttributeValues($jwt));
        $this->requestPreviewWebResponse($jwt, '/'.$this->prefix.'-redirect');
        self::assertResponseIsSuccessful();
    }

    /**
     * A tag shared by several nodes is not found by the unpublished ones outside the chroot.
     */
    public function testChrootedPreviewOnlyFindsSharedTagByPreviewableNodes(): void
    {
        $expired = $this->createPageOutsideItsWindow('outside-expired', 'expired');
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $this->tag = (new Tag())->setTagName($this->prefix);
        $em->persist($this->tag);
        $em->flush();
        foreach ([$this->sources['outside'], $this->sources['inside'], $expired, $this->sources['outside_published']] as $source) {
            $em->persist((new NodesTags())->setNode($source->getNode())->setTag($this->tag));
            $em->flush();
        }

        $chrooted = $this->createJwt($this->getChrootedUser());
        $unrestricted = $this->createJwt($this->getUnrestrictedUser());
        $found = $expected = [];
        foreach (['outside' => 0, 'outside-expired' => 0, 'inside' => 1, 'outside_published' => 1] as $name => $count) {
            foreach (['nodesTags.node.nodeName' => $this->sources[$name]->getNode()->getNodeName(), 'nodesTags.node' => $this->sources[$name]->getNode()->getId()] as $filter => $value) {
                $expected[$name.' '.$filter] = ['chrooted' => $count, 'unrestricted' => 1];
                $found[$name.' '.$filter] = [
                    'chrooted' => $this->countPreviewItems('/api/tags', $chrooted, [$filter => $value]),
                    'unrestricted' => $this->countPreviewItems('/api/tags', $unrestricted, [$filter => $value]),
                ];
            }
        }
        self::assertSame($expected, $found);
    }

    public function testUnrestrictedPreviewWebResponseByPathIsUnchanged(): void
    {
        $jwt = $this->createJwt($this->getUnrestrictedUser());

        $this->requestPreviewWebResponse($jwt, $this->generatePath($this->sources['outside']));
        self::assertResponseIsSuccessful();

        $this->requestPreviewWebResponse($jwt, '/'.$this->prefix.'-redirect');
        self::assertResponseIsSuccessful();

        $data = $this->requestPreviewWebResponse($jwt, $this->generatePath($this->sources['inside']));
        self::assertSame(
            ['outside', 'outside-published'],
            $this->extractTitles($data['item']['nodeReferences'] ?? [])
        );
    }

    public function testChrootedJwtWithoutClaimIsRefusedInPreview(): void
    {
        $user = $this->getChrootedUser();
        $legacyJwt = static::getContainer()->get(JWTEncoderInterface::class)->encode([
            'username' => $user->getUserIdentifier(),
            'roles' => $user->getRoles(),
            'iat' => time(),
            'exp' => time() + 600,
        ]);

        $this->requestPreviewWebResponse($legacyJwt, $this->generatePath($this->sources['outside_published']));
        self::assertResponseStatusCodeSame(403);

        static::createClient()->request('GET', '/api/web_response_by_path', [
            'query' => ['path' => $this->generatePath($this->sources['outside_published'])],
            'headers' => ['Authorization' => 'Bearer '.$legacyJwt],
        ]);
        self::assertResponseIsSuccessful('Outside preview, a JWT without claim keeps working.');
    }

    public function testSearchRefusesPreviewToChrootedJwt(): void
    {
        static::createClient()->request('GET', '/api/search', [
            'query' => ['search' => $this->prefix, '_preview' => 1],
            'headers' => ['Authorization' => 'Bearer '.$this->createJwt($this->getChrootedUser())],
        ]);
        self::assertResponseStatusCodeSame(403);

        $response = static::createClient()->request('GET', '/api/search', [
            'query' => ['search' => $this->prefix, '_preview' => 1],
            'headers' => ['Authorization' => 'Bearer '.$this->createJwt($this->getUnrestrictedUser())],
        ]);
        // Solr may be unavailable in CI: only the refusal matters here.
        self::assertNotSame(403, $response->getStatusCode());
    }

    /**
     * StatusAwareRepository (used by generated getters and tree walkers) applies the same scope.
     */
    public function testNodeRepositoryAppliesChrootedPreviewScope(): void
    {
        $this->createPageOutsideItsWindow('outside-expired', 'expired');
        $container = static::getContainer();
        $request = new Request(server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->createJwt($this->getChrootedUser()),
        ]);
        $request->attributes->set('preview', true);
        $container->get(RequestStack::class)->push($request);

        // Same authenticator as the `api` firewall, so the token is built exactly as on a real request.
        $authenticator = $container->get('security.authenticator.jwt.api');
        $passport = $authenticator->authenticate($request);
        $container->get(TokenStorageInterface::class)->setToken($authenticator->createToken($passport, 'api'));

        $ids = array_map(fn (NodesSources $source) => $source->getNode()->getId(), $this->sources);
        self::assertSame(3, $container->get(NodeRepository::class)->countBy(['id' => array_values($ids)]));
    }

    private function createPage(string $name, NodeStatus $status, ?Node $parent = null): NodesSources
    {
        $container = static::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $pageType = $container->get(NodeTypes::class)->get('Page') ?? throw new \RuntimeException('Page node type is missing.');
        $translation = $container->get(TranslationRepository::class)->findDefault() ?? throw new \RuntimeException('Default translation is missing.');

        $source = $container->get(UniqueNodeGenerator::class)->generate(
            nodeType: $pageType,
            translation: $translation,
            parent: $parent,
        );
        $source->setTitle($this->prefix.'-'.$name);
        $source->getNode()->setNodeName($this->prefix.'-'.$name);
        $source->getNode()->setStatus($status);
        $source->setPublishedAt(new \DateTime('2020-01-01 00:00:00'));
        $em->flush();

        return $source;
    }

    private function createPageOutsideItsWindow(string $name, string $state, ?Node $parent = null): NodesSources
    {
        $source = $this->createPage($name, NodeStatus::PUBLISHED, $parent);
        if ('scheduled' === $state) {
            $source->setPublishedAt(new \DateTime('+1 day'));
        } else {
            $source->setUnpublishedAt(new \DateTime('2020-02-01 00:00:00'));
        }
        static::getContainer()->get(EntityManagerInterface::class)->flush();

        return $this->sources[$name] = $source;
    }

    private function getAttribute(): Attribute
    {
        if (null === $this->attribute) {
            $this->attribute = new Attribute();
            $this->attribute->setCode($this->prefix);
            static::getContainer()->get(EntityManagerInterface::class)->persist($this->attribute);
        }

        return $this->attribute;
    }

    private function countPreviewAttributeValues(string $jwt): int
    {
        return $this->countPreviewItems('/api/attribute_values', $jwt, ['attribute.code' => $this->getAttribute()->getCode()]);
    }

    /**
     * @param array<string, int|string> $query
     */
    private function countPreviewItems(string $path, string $jwt, array $query): int
    {
        $response = static::createClient()->request('GET', $path, [
            'query' => [...$query, '_preview' => 1],
            'headers' => ['Authorization' => 'Bearer '.$jwt],
        ]);
        self::assertResponseIsSuccessful();

        return $response->toArray()['hydra:totalItems'];
    }

    private function createUser(string $name, ?Node $chroot): User
    {
        $user = new User();
        $user->setUsername($this->prefix.'-'.$name.'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_BACKEND_USER']);
        $user->setEnabled(true);
        $user->setChroot($chroot);
        static::getContainer()->get(EntityManagerInterface::class)->persist($user);

        return $user;
    }

    private function getChrootedUser(): User
    {
        return $this->chrootedUser ?? throw new \LogicException('Missing user.');
    }

    private function getUnrestrictedUser(): User
    {
        return $this->unrestrictedUser ?? throw new \LogicException('Missing user.');
    }

    private function createJwt(User $user): string
    {
        return static::getContainer()->get(JWTTokenManagerInterface::class)->create($user);
    }

    /**
     * @return list<string> titles without the test prefix, sorted
     */
    private function getPreviewCollectionTitles(string $jwt): array
    {
        $response = static::createClient()->request('GET', '/api/pages', [
            'query' => ['title' => $this->prefix, '_preview' => 1],
            'headers' => ['Authorization' => 'Bearer '.$jwt],
        ]);
        self::assertResponseIsSuccessful();

        return $this->extractTitles($response->toArray(false)['hydra:member'] ?? []);
    }

    /**
     * @param array<array<string, mixed>> $items
     *
     * @return list<string>
     */
    private function extractTitles(array $items): array
    {
        $titles = array_map(
            fn (array $item) => substr((string) ($item['title'] ?? ''), \strlen($this->prefix) + 1),
            $items
        );
        sort($titles);

        return $titles;
    }

    /**
     * @return array<string, mixed>
     */
    private function requestPreviewWebResponse(string $jwt, string $path): array
    {
        $response = static::createClient()->request('GET', '/api/web_response_by_path', [
            'query' => ['path' => $path, '_preview' => 1],
            'headers' => ['Authorization' => 'Bearer '.$jwt],
        ]);

        return $response->toArray(false);
    }

    private function generatePath(NodesSources $source): string
    {
        return static::getContainer()->get(UrlGeneratorInterface::class)->generate(
            RouteObjectInterface::OBJECT_BASED_ROUTE_NAME,
            [RouteObjectInterface::ROUTE_OBJECT => $source]
        );
    }
}
