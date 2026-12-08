<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Helper\EffectsCollectorTrait;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\TestHandler;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Event\Node\NodeTaggedEvent;
use RZ\Roadiz\CoreBundle\Node\NodeCreationInput;
use RZ\Roadiz\CoreBundle\Node\NodeCreator;
use RZ\Roadiz\CoreBundle\Node\NodeTagger;
use RZ\Roadiz\CoreBundle\Repository\TagRepository;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * NodeTagger votes EDIT_TAGS on each node for an explicit actor, checks without any effect, keeps the tags
 * order and dispatches NodeTaggedEvent after the flush, inside the transaction, once for each changed node.
 * The back-office node tags form and bulk tagging go through it.
 */
final class NodeTaggerTest extends WebTestCase
{
    use EffectsCollectorTrait;

    private const array ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES'];

    private KernelBrowser $client;
    private string $prefix;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->prefix = 'ntg-'.substr(md5(uniqid('', true)), 0, 10);
    }

    #[\Override]
    protected function tearDown(): void
    {
        if (!$this->em()->isOpen()) {
            static::getContainer()->get('doctrine')->resetManager();
        }
        $em = $this->em();
        $em->clear();
        foreach (array_reverse($this->created) as [$class, $id]) {
            $entity = $em->find($class, $id);
            if (null === $entity) {
                continue;
            }
            if ($entity instanceof Node) {
                foreach ($entity->getChildren() as $child) {
                    $em->remove($child);
                }
            }
            $em->remove($entity);
            $em->flush();
        }

        parent::tearDown();
    }

    public function testReadOnlyActorCanOnlyCheckWithoutEffect(): void
    {
        $tag = $this->createTag('a');
        $node = $this->createNode('check');
        $events = self::collectEvents(NodeTaggedEvent::class);
        $actor = $this->actor(self::ROLES, readOnly: true);

        $check = $this->tagger()->check($actor, $node, [$tag]);
        self::assertTrue($check->isValid());
        self::assertSame([sprintf('nodes/%s/tags', $node->getId()) => ['from' => [], 'to' => [$tag->getId()]]], $check->changes);
        try {
            $this->tagger()->setTags($actor, $node, [$tag]);
            self::fail('A read-only actor must not tag a node.');
        } catch (ReadOnlyActorException) {
        }
        try {
            $this->tagger()->applyMany($actor, [$node], [$tag]);
            self::fail('A read-only actor must not tag nodes.');
        } catch (ReadOnlyActorException) {
        }

        self::assertCount(0, $events);
        self::assertCount(0, $this->reload($node)->getTags());
    }

    public function testEachNodeIsVoted(): void
    {
        $tag = $this->createTag('a');
        $chroot = $this->createNode('chroot');
        $inside = $this->createNode('inside', $chroot);
        $chrooted = $this->actor(self::ROLES, chroot: $chroot);

        foreach ([
            'no node or tag role' => [$this->actor(['ROLE_BACKEND_USER']), [$inside]],
            'chroot itself' => [$chrooted, [$chroot]],
            'one node of many is the chroot' => [$chrooted, [$inside, $chroot]],
        ] as $label => [$actor, $nodes]) {
            try {
                $this->tagger()->checkMany($actor, $nodes, [$tag]);
                self::fail($label.': tagging must be denied.');
            } catch (AccessDeniedException) {
            }
        }

        self::assertTrue($this->tagger()->check($chrooted, $inside, [$tag])->isValid());
        self::assertTrue($this->tagger()->check($this->actor(['ROLE_BACKEND_USER', 'ROLE_ACCESS_TAGS']), $inside, [$tag])->isValid());
    }

    public function testSetTagsKeepsOrderAndDispatchesAfterFlushInsideTransaction(): void
    {
        $a = $this->createTag('a');
        $b = $this->createTag('b');
        $node = $this->createNode('order');
        $connection = $this->em()->getConnection();
        $seen = [];
        static::getContainer()->get('event_dispatcher')->addListener(
            NodeTaggedEvent::class,
            function (NodeTaggedEvent $event) use ($connection, &$seen): void {
                $seen[] = [
                    $event->getNode()->getId(),
                    $connection->isTransactionActive(),
                    (int) $connection->fetchOne('SELECT COUNT(*) FROM nodes_tags WHERE node_id = ?', [$event->getNode()->getId()]),
                ];
            }
        );

        $this->tagger()->setTags(Actor::system(), $node, [$b, $a, $b]);

        self::assertSame([[$node->getId(), true, 2]], $seen);
        self::assertSame([$b->getId(), $a->getId()], $this->tagIds($this->reload($node)));
        $handler = static::getContainer()->get('monolog.handler.test');
        self::assertInstanceOf(TestHandler::class, $handler);
        self::assertTrue($handler->hasInfoThatContains($node->getNodeName()));

        // Same tags in the same order: nothing to save.
        $node = $this->reload($node);
        $this->tagger()->setTags(Actor::system(), $node, $node->getTags()->getValues());
        self::assertCount(1, $seen);
    }

    public function testApplyManyChangesOnlyNodesThatChange(): void
    {
        $a = $this->createTag('a');
        $b = $this->createTag('b');
        $tagged = $this->createNode('tagged');
        $other = $this->createNode('other');
        $tagged->setTags([$b, $a]);
        $this->em()->flush();
        $events = self::collectEvents(NodeTaggedEvent::class);

        $check = $this->tagger()->checkMany(Actor::system(), [$tagged, $other], [$a]);
        self::assertSame([sprintf('nodes/%s/tags', $other->getId())], array_keys($check->changes));
        self::assertSame(1, $this->tagger()->applyMany(Actor::system(), [$tagged, $other], [$a]));
        self::assertSame([$other->getId()], array_map(fn (NodeTaggedEvent $event) => $event->getNode()->getId(), $events->getArrayCopy()));

        // Detached tags are matched by id.
        $this->em()->clear();
        $taggedNode = $this->em()->find(Node::class, $tagged->getId());
        $otherNode = $this->em()->find(Node::class, $other->getId());
        self::assertNotNull($taggedNode);
        self::assertNotNull($otherNode);
        self::assertSame(2, $this->tagger()->applyMany(Actor::system(), [$taggedNode, $otherNode], [], [$a]));
        self::assertSame([$b->getId()], $this->tagIds($this->reload($tagged)));
        self::assertSame([], $this->tagIds($this->reload($other)));
        self::assertCount(3, $events);
    }

    public function testBackofficeNodeTagsFormGoesThroughTagger(): void
    {
        $a = $this->createTag('a');
        $b = $this->createTag('b');
        $node = $this->createNode('form');
        $events = self::collectEvents(NodeTaggedEvent::class);
        $this->login(self::ROLES);

        $crawler = $this->client->request('GET', '/rz-admin/nodes/edit/'.$node->getId().'/tags');
        self::assertResponseIsSuccessful();
        $csrf = $crawler->filter('input[name="node_tags[_token]"]')->attr('value');
        $this->client->request('POST', '/rz-admin/nodes/edit/'.$node->getId().'/tags', [
            'node_tags' => ['nodesTags' => [(string) $b->getId(), (string) $a->getId()], '_token' => $csrf],
        ]);

        self::assertResponseRedirects('/rz-admin/nodes/edit/'.$node->getId().'/tags');
        self::assertSame([$b->getId(), $a->getId()], $this->tagIds($this->reload($node)));
        self::assertCount(1, $events);
    }

    public function testBackofficeBulkTaggingDispatchesOneEventPerNode(): void
    {
        $tag = $this->createTag('a');
        $first = $this->createNode('first');
        $second = $this->createNode('second');
        $events = self::collectEvents(NodeTaggedEvent::class);
        $this->login(self::ROLES);

        $this->submitBulkTag([$first, $second], (string) $tag->getTagName(), 'submitTag');
        self::assertResponseRedirects();
        self::assertSame([$tag->getId()], $this->tagIds($this->reload($first)));
        self::assertSame([$tag->getId()], $this->tagIds($this->reload($second)));
        self::assertCount(2, $events);

        $this->submitBulkTag([$first], (string) $tag->getTagName(), 'submitUntag');
        self::assertResponseRedirects();
        self::assertSame([], $this->tagIds($this->reload($first)));
        self::assertCount(3, $events);
    }

    public function testBulkTaggingVotesNodesBeforeCreatingTags(): void
    {
        $chroot = $this->createNode('bulk-chroot');
        $this->login(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES', 'ROLE_ACCESS_TAGS'], $chroot);

        $name = $this->prefix.'-missing';
        $this->submitBulkTag([$chroot], $name, 'submitTag');

        self::assertResponseStatusCodeSame(403);
        self::assertNull(static::getContainer()->get(TagRepository::class)->findByPath($name));
    }

    public function testBulkTaggingCreatesMissingTagsOfAPathWithTheTagsRoleOnly(): void
    {
        $node = $this->createNode('bulk-path');
        $root = $this->prefix.'-path';
        $path = $root.'/'.$this->prefix.' Path Child';
        $tags = static::getContainer()->get(TagRepository::class);

        $this->login(self::ROLES);
        $this->submitBulkTag([$node], $path, 'submitTag');
        self::assertResponseRedirects();
        self::assertNull($tags->findByPath($root), 'Without the tags role, missing tags are not created.');
        self::assertSame([], $this->tagIds($this->reload($node)));

        $this->login([...self::ROLES, 'ROLE_ACCESS_TAGS']);
        $first = $this->prefix.'-path-first';
        $this->submitBulkTag([$node], $first.','.$root.'/!!!', 'submitTag');
        self::assertResponseRedirects();
        self::assertNull($tags->findByPath($root), 'A path with an invalid tag name creates nothing.');
        self::assertNull($tags->findByPath($first), 'Valid paths are not created when another one is invalid.');

        $this->submitBulkTag([$node], $path, 'submitTag');
        self::assertResponseRedirects();
        $child = $tags->findByPath($path);
        self::assertInstanceOf(Tag::class, $child);
        $this->created[] = [Tag::class, (int) $child->getParent()?->getId()];
        self::assertSame($root, $child->getParent()?->getTagName());
        self::assertSame([$child->getId()], $this->tagIds($this->reload($node)));
    }

    /**
     * @param list<Node> $nodes
     */
    private function submitBulkTag(array $nodes, string $tagPath, string $button): void
    {
        $crawler = $this->client->request('GET', '/rz-admin/nodes');
        self::assertResponseIsSuccessful();
        $csrf = $crawler->filter('input[name="tagForm[_token]"]')->attr('value');

        $this->client->request('POST', '/rz-admin/nodes', [
            'tagForm' => [
                'nodesIds' => json_encode(array_map(fn (Node $node) => $node->getId(), $nodes)),
                'tagsPaths' => $tagPath,
                $button => '',
                '_token' => $csrf,
            ],
        ]);
    }

    /**
     * @param list<string> $roles
     */
    private function actor(array $roles, bool $readOnly = false, ?Node $chroot = null): Actor
    {
        $user = new User();
        $user->setUsername($this->prefix.'-'.uniqid().'@test.test');
        $user->setUserRoles($roles);
        if (null !== $chroot) {
            $user->setChroot($chroot);
        }
        $token = new UsernamePasswordToken($user, 'main', $user->getRoles());
        if ($readOnly) {
            $token->setAttribute(Actor::READ_ONLY_ATTRIBUTE, true);
        }

        return Actor::fromToken($token);
    }

    /**
     * @param list<string> $roles
     */
    private function login(array $roles, ?Node $chroot = null): void
    {
        $user = new User();
        $user->setUsername($this->prefix.'-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles($roles);
        $user->setEnabled(true);
        $user->setChroot($chroot);
        $this->em()->persist($user);
        $this->em()->flush();
        // Removed before the nodes it may be chrooted on.
        $this->created[] = [User::class, (int) $user->getId()];

        $this->client->loginUser($user, 'main');
    }

    private function createTag(string $suffix): Tag
    {
        $tag = new Tag();
        $tag->setTagName($this->prefix.'-'.$suffix);
        $this->em()->persist($tag);
        $this->em()->flush();
        $this->created[] = [Tag::class, (int) $tag->getId()];

        return $tag;
    }

    private function createNode(string $suffix, ?Node $parent = null): Node
    {
        $nodeType = static::getContainer()->get(NodeTypes::class)->get('Page');
        self::assertNotNull($nodeType);
        $translation = static::getContainer()->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($translation);
        $node = static::getContainer()->get(NodeCreator::class)
            ->create(Actor::system(), new NodeCreationInput($nodeType, $translation, $parent, $this->prefix.' '.$suffix))
            ->getNode();
        $node->setNodeName($this->prefix.'-'.$suffix);
        $this->em()->flush();
        if (null === $parent) {
            $this->created[] = [Node::class, (int) $node->getId()];
        }

        return $node;
    }

    /**
     * @return list<int|string|null>
     */
    private function tagIds(Node $node): array
    {
        return array_map(fn (Tag $tag) => $tag->getId(), $node->getTags()->getValues());
    }

    private function reload(Node $node): Node
    {
        $this->em()->clear();
        $reloaded = $this->em()->find(Node::class, $node->getId());
        self::assertInstanceOf(Node::class, $reloaded);

        return $reloaded;
    }

    private function tagger(): NodeTagger
    {
        return static::getContainer()->get(NodeTagger::class);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
