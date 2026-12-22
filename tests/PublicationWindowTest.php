<?php

declare(strict_types=1);

namespace App\Tests;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use RZ\Roadiz\Core\AbstractEntities\TranslationInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Attribute;
use RZ\Roadiz\CoreBundle\Entity\AttributeValue;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodesTags;
use RZ\Roadiz\CoreBundle\Entity\Redirection;
use RZ\Roadiz\CoreBundle\Entity\Role;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Routing\RedirectionPathResolver;

/**
 * Content whose publication date is not reached yet is only available in preview, however it is reached: redirections,
 * attribute values or tags.
 */
final class PublicationWindowTest extends ApiTestCase
{
    protected static ?bool $alwaysBootKernel = true;

    private string $prefix;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->prefix = 'window-'.uniqid();
    }

    #[\Override]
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
     * @return iterable<string, array{string, int}>
     */
    public static function windowProvider(): iterable
    {
        yield 'published' => ['published', 200];
        yield 'scheduled' => ['scheduled', 404];
        yield 'draft' => ['draft', 404];
    }

    /**
     * @dataProvider windowProvider
     */
    public function testRedirectedNodeSourceIsServedAsItsOwnPath(string $state, int $status): void
    {
        $source = $this->createSource('Page', $state);

        self::assertSame($status, $this->requestPath('/'.$source->getNode()->getNodeName()), 'Own path.');
        self::assertSame($status, $this->requestPath($this->redirectTo($source)), 'Redirection to the node-source.');
        self::assertSame(
            $status,
            $this->requestPath($this->redirectTo('/'.$source->getNode()->getNodeName())),
            'Redirection to the path.'
        );
    }

    /**
     * Only a date in the future hides the target of a redirection and its attribute values.
     */
    public function testNodeSourceWithoutPublicationDateIsStillRead(): void
    {
        $source = $this->createSource('Page', 'published');
        $source->setPublishedAt(null);
        $this->em()->flush();

        self::assertSame(200, $this->requestPath($this->redirectTo($source)));
        $this->createAttributeValue($source->getNode());
        self::assertSame(1, $this->countItems('/api/attribute_values', ['node.nodeName' => $source->getNode()->getNodeName()]));
    }

    public function testRedirectedNodeSourceOfAnUnavailableTranslationIsNotFound(): void
    {
        $translation = (new Translation())->setName('Welsh '.$this->prefix)->setLocale('cy')->setAvailable(false);
        $this->persist($translation);
        $source = $this->createSource('Page', 'published', translation: $translation);

        self::assertSame(404, $this->requestPath('/cy/'.$source->getNode()->getNodeName()), 'Own path.');
        self::assertSame(404, $this->requestPath($this->redirectTo($source)), 'Redirection to the node-source.');
    }

    public function testRedirectedNonReachableNodeSourceIsNotFound(): void
    {
        $block = $this->createSource('BasicBlock', 'published');

        self::assertSame(404, $this->requestPath('/'.$block->getNode()->getNodeName()), 'Own path.');
        self::assertSame(404, $this->requestPath($this->redirectTo($block)), 'Redirection to the node-source.');
    }

    public function testRedirectionChainIsFollowed(): void
    {
        $path = $this->redirectTo($this->createSource('Page', 'published'));

        self::assertSame(200, $this->requestPath($this->redirectTo($this->redirectTo($path))));
    }

    /**
     * Redirections leading back to one of them have no resource.
     */
    public function testRedirectionCycleIsNotFound(): void
    {
        $first = '/'.$this->prefix.'-first';
        $second = '/'.$this->prefix.'-second';
        $self = '/'.$this->prefix.'-self';
        $this->redirectTo($second, $first);
        $this->redirectTo($first, $second);
        $this->redirectTo($self, $self);

        self::assertSame(404, $this->requestPath($first));
        self::assertSame(404, $this->requestPath($self));
    }

    /**
     * @dataProvider windowProvider
     */
    public function testAttributeValuesFollowThePublicationOfTheirNode(string $state, int $status): void
    {
        $node = $this->createSource('Page', $state)->getNode();
        $this->createAttributeValue($node);

        self::assertSame(200 === $status ? 1 : 0, $this->countItems('/api/attribute_values', ['node.nodeName' => $node->getNodeName()]));
    }

    /**
     * @dataProvider windowProvider
     */
    public function testTagsOfNodesFollowTheirPublication(string $state, int $status): void
    {
        $node = $this->createSource('Page', $state)->getNode();
        $this->createTag($this->prefix, $node);

        self::assertSame(200 === $status ? 1 : 0, $this->countItems('/api/tags', ['nodesTags.node.nodeName' => $node->getNodeName()]));
    }

    private function createAttributeValue(Node $node): void
    {
        $attribute = new Attribute();
        $attribute->setCode($this->prefix);
        $this->persist($attribute);
        $value = new AttributeValue();
        $value->setAttribute($attribute);
        $value->setNode($this->em()->getReference(Node::class, $node->getId()));
        $this->persist($value);
    }

    private function createTag(string $name, Node ...$nodes): Tag
    {
        $tag = new Tag();
        $tag->setTagName($name);
        $this->persist($tag);
        foreach ($nodes as $node) {
            $this->em()->persist((new NodesTags())->setNode($node)->setTag($tag));
            $this->em()->flush();
        }

        return $tag;
    }

    /**
     * In preview, a redirection leads to unpublished content, but not to a deleted node.
     */
    public function testRedirectionInPreview(): void
    {
        $user = (new User())->setUsername($this->prefix.'@test.test');
        $user->addRoleEntity($this->em()->getRepository(Role::class)->findOneByName('ROLE_BACKEND_USER'));
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setEnabled(true);
        $this->persist($user);
        $jwt = static::getContainer()->get(JWTTokenManagerInterface::class)->create($user);
        $scheduled = $this->createSource('Page', 'scheduled');
        $deleted = $this->createSource('Page', 'published');
        $deleted->getNode()->setStatus(NodeStatus::DELETED);
        $this->em()->flush();

        self::assertSame(200, $this->requestPath($this->redirectTo($scheduled), $jwt));
        self::assertSame(404, $this->requestPath($this->redirectTo($deleted), $jwt));
    }

    private function requestPath(string $path, ?string $previewJwt = null): int
    {
        static::getContainer()->get('cache.app')->deleteItem(RedirectionPathResolver::CACHE_KEY);
        $this->em()->clear();

        return static::createClient()->request('GET', '/api/web_response_by_path', [
            'query' => ['path' => $path, ...(null !== $previewJwt ? ['_preview' => 1] : [])],
            'headers' => null !== $previewJwt ? ['Authorization' => 'Bearer '.$previewJwt] : [],
        ])->getStatusCode();
    }

    /**
     * @param array<string, string> $query
     */
    private function countItems(string $path, array $query): int
    {
        $this->em()->clear();
        $response = static::createClient()->request('GET', $path, ['query' => $query]);
        self::assertResponseIsSuccessful();

        return $response->toArray()['hydra:totalItems'];
    }

    /**
     * @return string the path of the created redirection
     */
    private function redirectTo(NodesSources|string $target, ?string $path = null): string
    {
        $path ??= '/'.$this->prefix.'-'.\count($this->created);
        $redirection = (new Redirection())->setQuery($path);
        if (\is_string($target)) {
            $redirection->setRedirectUri($target);
        } else {
            $redirection->setRedirectNodeSource($this->em()->find(NodesSources::class, $target->getId()));
        }
        $this->persist($redirection);

        return $path;
    }

    private function createSource(
        string $nodeTypeName,
        string $state,
        ?Node $parent = null,
        ?TranslationInterface $translation = null,
    ): NodesSources {
        $container = static::getContainer();
        $source = $container->get(UniqueNodeGenerator::class)->generate(
            nodeType: $container->get(NodeTypes::class)->get($nodeTypeName) ?? self::fail('Node type is missing.'),
            translation: $translation ?? $container->get(TranslationRepository::class)->findDefault() ?? self::fail('Default translation is missing.'),
            parent: $parent,
        );
        $source->getNode()->setStatus('draft' === $state ? NodeStatus::DRAFT : NodeStatus::PUBLISHED);
        $source->setPublishedAt(new \DateTime('scheduled' === $state ? '+1 day' : '-2 days'));
        $this->em()->flush();
        $this->created[] = [Node::class, (int) $source->getNode()->getId()];

        return $source;
    }

    private function persist(Redirection|Translation|Attribute|AttributeValue|Tag|User $entity): void
    {
        $this->em()->persist($entity);
        $this->em()->flush();
        $this->created[] = [$entity::class, (int) $entity->getId()];
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
