<?php

declare(strict_types=1);

namespace App\Tests;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Encoder\JWTEncoderInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Security\Authenticator\JWTAuthenticator;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodesToNodes;
use RZ\Roadiz\CoreBundle\Entity\Redirection;
use RZ\Roadiz\CoreBundle\Entity\Role;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Entity\User;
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
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;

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
    private ?Role $createdRole = null;

    protected function setUp(): void
    {
        parent::setUp();
        $em = $this->em();
        $this->prefix = 'pvscope-' . uniqid();

        $this->sources['chroot'] = $this->createPage('chroot', Node::DRAFT);
        $this->sources['inside'] = $this->createPage('inside', Node::DRAFT, $this->sources['chroot']->getNode());
        $this->sources['outside'] = $this->createPage('outside', Node::DRAFT);
        $this->sources['outside_published'] = $this->createPage('outside-published', Node::PUBLISHED);

        $position = 1;
        foreach (['outside', 'outside_published'] as $target) {
            $em->persist(
                (new NodesToNodes($this->sources['inside']->getNode(), $this->sources[$target]->getNode()))
                    ->setFieldName('node_references')
                    ->setPosition($position++)
            );
        }

        $this->redirection = (new Redirection())
            ->setQuery('/' . $this->prefix . '-redirect')
            ->setRedirectNodeSource($this->sources['outside']);
        $em->persist($this->redirection);

        $this->chrootedUser = $this->createUser('chrooted', $this->sources['chroot']->getNode());
        $this->unrestrictedUser = $this->createUser('unrestricted', null);
        $em->flush();
        $this->cache()->deleteItem(RedirectionPathResolver::CACHE_KEY);
    }

    protected function tearDown(): void
    {
        $em = $this->em();
        $offspringResolver = $this->service(CachedNodeOffspringResolverInterface::class);
        // Start from a clean unit of work: managed references would re-persist removed entities.
        $em->clear();

        foreach ([$this->redirection, $this->chrootedUser, $this->unrestrictedUser, $this->createdRole] as $entity) {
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
        $this->cache()->deleteItem(RedirectionPathResolver::CACHE_KEY);
        $this->sources = [];

        parent::tearDown();
    }

    public function testJwtOfChrootedUserCarriesChrootClaim(): void
    {
        $jwtManager = $this->service(JWTTokenManagerInterface::class);

        $payload = $jwtManager->parse($jwtManager->create($this->getChrootedUser()));
        self::assertSame($this->sources['chroot']->getNode()->getId(), $payload['chroot_id'] ?? null);

        $payload = $jwtManager->parse($jwtManager->create($this->getUnrestrictedUser()));
        self::assertArrayNotHasKey('chroot_id', $payload, 'JWT of a user without chroot must stay unchanged.');
    }

    public function testPreviewJwtOfChrootedUserCarriesChrootClaim(): void
    {
        $user = $this->getChrootedUser();
        $this->service(TokenStorageInterface::class)->setToken(
            new UsernamePasswordToken($user, 'main', $user->getRoles())
        );

        $previewJwt = $this->service(JwtExtension::class)->createPreviewJwt();
        self::assertNotNull($previewJwt);

        $payload = $this->service(JWTTokenManagerInterface::class)->parse($previewJwt);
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

        $this->requestPreviewWebResponse($jwt, '/' . $this->prefix . '-redirect');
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

    public function testUnrestrictedPreviewWebResponseByPathIsUnchanged(): void
    {
        $jwt = $this->createJwt($this->getUnrestrictedUser());

        $this->requestPreviewWebResponse($jwt, $this->generatePath($this->sources['outside']));
        self::assertResponseIsSuccessful();

        $this->requestPreviewWebResponse($jwt, '/' . $this->prefix . '-redirect');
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
        $legacyJwt = $this->service(JWTEncoderInterface::class)->encode([
            'username' => $user->getUserIdentifier(),
            'roles' => $user->getRoles(),
            'iat' => time(),
            'exp' => time() + 600,
        ]);

        $this->requestPreviewWebResponse($legacyJwt, $this->generatePath($this->sources['outside_published']));
        self::assertResponseStatusCodeSame(403);

        static::createClient()->request('GET', '/api/web_response_by_path', [
            'query' => ['path' => $this->generatePath($this->sources['outside_published'])],
            'headers' => ['Authorization' => 'Bearer ' . $legacyJwt],
        ]);
        self::assertResponseIsSuccessful('Outside preview, a JWT without claim keeps working.');
    }

    public function testSearchRefusesPreviewToChrootedJwt(): void
    {
        static::createClient()->request('GET', '/api/nodes_sources/search', [
            'query' => ['search' => $this->prefix, '_preview' => 1],
            'headers' => ['Authorization' => 'Bearer ' . $this->createJwt($this->getChrootedUser())],
        ]);
        self::assertResponseStatusCodeSame(403);

        $response = static::createClient()->request('GET', '/api/nodes_sources/search', [
            'query' => ['search' => $this->prefix, '_preview' => 1],
            'headers' => ['Authorization' => 'Bearer ' . $this->createJwt($this->getUnrestrictedUser())],
        ]);
        // Solr may be unavailable: only the refusal matters here.
        self::assertNotSame(403, $response->getStatusCode());
    }

    /**
     * StatusAwareRepository (used by generated getters and tree walkers) applies the same scope.
     */
    public function testNodeRepositoryAppliesChrootedPreviewScope(): void
    {
        $request = new Request(server: [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $this->createJwt($this->getChrootedUser()),
        ]);
        $request->attributes->set('preview', true);
        $this->service(RequestStack::class)->push($request);

        // Same authenticator as the `api` firewall, so the token is built exactly as on a real request.
        $authenticator = static::getContainer()->get('security.authenticator.jwt.api');
        self::assertInstanceOf(JWTAuthenticator::class, $authenticator);
        $passport = $authenticator->authenticate($request);
        self::assertInstanceOf(Passport::class, $passport);
        $this->service(TokenStorageInterface::class)->setToken($authenticator->createToken($passport, 'api'));

        // Node creation in setUp() leaves the shared repository in "all statuses" mode: reset it as on a fresh request.
        $repository = $this->service(NodeRepository::class)
            ->setDisplayingAllNodesStatuses(false)
            ->setDisplayingNotPublishedNodes(false);
        $ids = array_map(fn (NodesSources $source) => $source->getNode()->getId(), $this->sources);
        self::assertSame(3, $repository->countBy(['id' => array_values($ids)]));
    }

    private function createPage(string $name, int $status, ?Node $parent = null): NodesSources
    {
        $pageType = $this->service(NodeTypes::class)->get('Page');
        $translation = $this->service(TranslationRepository::class)->findDefault();
        self::assertNotNull($pageType);
        self::assertInstanceOf(Translation::class, $translation);

        $source = $this->service(UniqueNodeGenerator::class)->generate(
            nodeType: $pageType,
            translation: $translation,
            parent: $parent,
        );
        $source->setTitle($this->prefix . '-' . $name);
        $source->getNode()->setNodeName($this->prefix . '-' . $name);
        $source->getNode()->setStatus($status);
        $source->setPublishedAt(new \DateTime('2020-01-01 00:00:00'));
        $this->em()->flush();

        return $source;
    }

    private function createUser(string $name, ?Node $chroot): User
    {
        $user = new User();
        $user->setUsername($this->prefix . '-' . $name . '@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->addRoleEntity($this->getBackendRole());
        $user->setEnabled(true);
        $user->setChroot($chroot);
        $this->em()->persist($user);

        return $user;
    }

    private function getBackendRole(): Role
    {
        $em = $this->em();
        $role = $em->getRepository(Role::class)->findOneBy(['name' => 'ROLE_BACKEND_USER']) ?? $this->createdRole;
        if (null === $role) {
            $this->createdRole = $role = new Role('ROLE_BACKEND_USER');
            $em->persist($role);
        }

        return $role;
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
        return $this->service(JWTTokenManagerInterface::class)->create($user);
    }

    /**
     * @return list<string> titles without the test prefix, sorted
     */
    private function getPreviewCollectionTitles(string $jwt): array
    {
        $response = static::createClient()->request('GET', '/api/pages', [
            'query' => ['title' => $this->prefix, '_preview' => 1],
            'headers' => ['Authorization' => 'Bearer ' . $jwt],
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
            'headers' => ['Authorization' => 'Bearer ' . $jwt],
        ]);

        return $response->toArray(false);
    }

    private function generatePath(NodesSources $source): string
    {
        return $this->service(UrlGeneratorInterface::class)->generate(
            RouteObjectInterface::OBJECT_BASED_ROUTE_NAME,
            [RouteObjectInterface::ROUTE_OBJECT => $source]
        );
    }

    private function cache(): CacheItemPoolInterface
    {
        $cache = static::getContainer()->get('cache.app');
        self::assertInstanceOf(CacheItemPoolInterface::class, $cache);

        return $cache;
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
