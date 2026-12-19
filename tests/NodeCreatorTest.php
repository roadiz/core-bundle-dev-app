<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Helper\EffectsCollectorTrait;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Event\Node\NodeCreatedEvent;
use RZ\Roadiz\CoreBundle\Event\NodesSources\NodesSourcesCreatedEvent;
use RZ\Roadiz\CoreBundle\Model\PositionPlacement;
use RZ\Roadiz\CoreBundle\Node\NodeCreationInput;
use RZ\Roadiz\CoreBundle\Node\NodeCreator;
use RZ\Roadiz\CoreBundle\Node\NodeDuplicatorService;
use RZ\Roadiz\CoreBundle\Node\NodeTranstyperService;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * NodeCreator votes CREATE on the parent, the status role for non-default flags and the tags role for a tag,
 * for an explicit actor, checks without any effect, and dispatches NodeCreatedEvent and NodesSourcesCreatedEvent
 * after the flush, inside the transaction. The back-office creations go through it.
 */
final class NodeCreatorTest extends WebTestCase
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
        $this->prefix = 'ncr-'.substr(md5(uniqid('', true)), 0, 10);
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
            // Created nodes are not tracked: remove them with their parent.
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
        $parent = $this->createParent('check');
        $events = self::collectEvents(NodeCreatedEvent::class);
        $actor = $this->actor(self::ROLES, readOnly: true);

        self::assertTrue($this->creator()->check($actor, $this->input($parent))->isValid());
        try {
            $this->creator()->create($actor, $this->input($parent));
            self::fail('A read-only actor must not create a node.');
        } catch (ReadOnlyActorException) {
        }

        self::assertCount(0, $events);
        self::assertCount(0, $this->reload($parent)->getChildren());
    }

    public function testActorMustBeGrantedOnParentFlagsAndTag(): void
    {
        $chroot = $this->createParent('chroot');
        $outside = $this->createParent('outside');
        $published = new Node();
        $published->setStatus(NodeStatus::PUBLISHED);
        $deleted = new Node();
        $deleted->setStatus(NodeStatus::DELETED);

        foreach ([
            'no nodes role' => [$this->actor(['ROLE_BACKEND_USER']), $this->input($outside)],
            'parent outside chroot' => [$this->actor(self::ROLES, chroot: $chroot), $this->input($outside)],
            'root from chroot' => [$this->actor(self::ROLES, chroot: $chroot), $this->input(null)],
            'status without status role' => [$this->actor(self::ROLES), $this->input($outside, node: $published)],
            'tag without tags role' => [$this->actor(self::ROLES), $this->input($outside, tag: $this->createTag())],
            'deleted status without deletion role' => [$this->actor([...self::ROLES, 'ROLE_ACCESS_NODES_STATUS']), $this->input($outside, node: $deleted)],
        ] as $label => [$actor, $input]) {
            try {
                $this->creator()->check($actor, $input);
                self::fail($label.': the creation must be denied.');
            } catch (AccessDeniedException) {
            }
        }

        // Under its chroot, the status role is enough to set a status.
        $statusActor = $this->actor([...self::ROLES, 'ROLE_ACCESS_NODES_STATUS'], chroot: $chroot);
        self::assertTrue($this->creator()->check($statusActor, $this->input($chroot, node: $published))->isValid());
    }

    public function testCreateDispatchesEventsAfterFlushInsideTransaction(): void
    {
        $parent = $this->createParent('events');
        $tag = $this->createTag();
        $connection = $this->em()->getConnection();
        $seen = [];
        $dispatcher = static::getContainer()->get('event_dispatcher');
        $dispatcher->addListener(NodeCreatedEvent::class, function (NodeCreatedEvent $event) use ($connection, &$seen): void {
            $seen[] = [NodeCreatedEvent::class, $connection->isTransactionActive(), (int) $connection->fetchOne('SELECT COUNT(*) FROM nodes WHERE id = ?', [$event->getNode()->getId()])];
        });
        $dispatcher->addListener(NodesSourcesCreatedEvent::class, function (NodesSourcesCreatedEvent $event) use ($connection, &$seen): void {
            $seen[] = [NodesSourcesCreatedEvent::class, $connection->isTransactionActive(), (int) $connection->fetchOne('SELECT COUNT(*) FROM nodes_sources WHERE id = ?', [$event->getNodeSource()->getId()])];
        });
        $template = new Node();
        $template->setStatus(NodeStatus::PUBLISHED);
        $template->setLocked(true);

        $source = $this->creator()->create(Actor::system(), $this->input($parent, tag: $tag, pushToTop: true, node: $template));

        self::assertSame([
            [NodeCreatedEvent::class, true, 1],
            [NodesSourcesCreatedEvent::class, true, 1],
        ], $seen);
        $node = $this->reload($source->getNode());
        self::assertSame($parent->getId(), $node->getParent()?->getId());
        self::assertTrue($node->getStatus()->isPublished());
        self::assertTrue($node->isLocked());
        self::assertEquals(1.0, $node->getPosition());
        self::assertSame([$tag->getId()], array_map(fn (Tag $t) => $t->getId(), $node->getTags()->toArray()));
        self::assertStringStartsWith('Page ', (string) $node->getNodeSources()->first()?->getTitle());
    }

    /**
     * pushToTop puts each new node first and renumbers its siblings, without ties.
     */
    public function testPushToTopRenumbersSiblings(): void
    {
        $parent = $this->createParent('push');
        $first = $this->creator()->create(Actor::system(), $this->input($parent, pushToTop: true))->getNode();
        $second = $this->creator()->create(Actor::system(), $this->input($parent, pushToTop: true))->getNode();
        $last = $this->creator()->create(Actor::system(), $this->input($parent))->getNode();

        $positions = [];
        foreach ($this->reload($parent)->getChildren() as $child) {
            $positions[$child->getId()] = $child->getPosition();
        }
        self::assertSame([$second->getId(), $first->getId(), $last->getId()], array_keys($positions));
        self::assertEquals([1.0, 2.0, 3.0], array_values($positions));
    }

    /**
     * A placement puts the new node first, last, or before or after a sibling, and renumbers the siblings.
     */
    public function testPlacementPositionsTheNewNode(): void
    {
        $parent = $this->createParent('placement');
        $a = $this->creator()->create(Actor::system(), $this->input($parent))->getNode();
        $b = $this->creator()->create(Actor::system(), $this->input($parent))->getNode();
        $afterA = $this->creator()->create(Actor::system(), $this->input($parent, placement: PositionPlacement::after($a)))->getNode();
        $beforeA = $this->creator()->create(Actor::system(), $this->input($parent, placement: PositionPlacement::before($a)))->getNode();
        $first = $this->creator()->create(Actor::system(), $this->input($parent, placement: PositionPlacement::first()))->getNode();
        $last = $this->creator()->create(Actor::system(), $this->input($parent, placement: PositionPlacement::last()))->getNode();

        $positions = [];
        foreach ($this->reload($parent)->getChildren() as $child) {
            $positions[$child->getId()] = $child->getPosition();
        }
        self::assertSame(array_map(fn (Node $node) => $node->getId(), [$first, $beforeA, $a, $afterA, $b, $last]), array_keys($positions));
        self::assertEquals([1.0, 2.0, 3.0, 4.0, 5.0, 6.0], array_values($positions));
    }

    public function testSiblingMustBeAChildOfTheParent(): void
    {
        $parent = $this->createParent('sibling');
        $other = $this->createParent('sibling-other');
        $stranger = $this->creator()->create(Actor::system(), $this->input($other))->getNode();

        foreach ([$stranger, $parent] as $sibling) {
            $result = $this->creator()->check(Actor::system(), $this->input($parent, placement: PositionPlacement::before($sibling)));
            self::assertSame(['placement.sibling'], array_map(fn ($violation) => $violation->getPropertyPath(), iterator_to_array($result->violations)));
        }
        try {
            $this->creator()->create(Actor::system(), $this->input($parent, placement: PositionPlacement::after($stranger)));
            self::fail('A sibling outside the parent must be refused.');
        } catch (ValidationFailedException) {
        }
        self::assertCount(0, $this->reload($parent)->getChildren());
    }

    public function testTitleMustNameTheNode(): void
    {
        $parent = $this->createParent('blank-title');

        $result = $this->creator()->check(Actor::system(), $this->input($parent, title: '!!!'));
        self::assertSame(['title'], array_map(fn ($violation) => $violation->getPropertyPath(), iterator_to_array($result->violations)));
        try {
            $this->creator()->create(Actor::system(), $this->input($parent, title: '!!!'));
            self::fail('A title without letters or digits must be refused.');
        } catch (ValidationFailedException) {
        }

        self::assertStringStartsWith('0', $this->creator()->create(Actor::system(), $this->input($parent, title: '0'))->getNode()->getNodeName());
    }

    public function testBackofficeAddKeepsNodeTypeAndTtl(): void
    {
        $nodesSourcesCreated = self::collectEvents(NodesSourcesCreatedEvent::class);
        $this->login([...self::ROLES, 'ROLE_SUPERADMIN']);
        $translation = $this->translation();

        $crawler = $this->client->request('GET', '/rz-admin/nodes/add/'.$translation->getId());
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form#add-node-form')->form();
        $form['childnode[title]'] = $this->prefix.' added';
        $form['childnode[nodeTypeName]'] = 'Page';
        $this->client->submit($form);

        self::assertResponseRedirects();
        self::assertCount(1, $nodesSourcesCreated);
        $node = $this->reload($nodesSourcesCreated[0]->getNodeSource()->getNode());
        $this->created[] = [Node::class, (int) $node->getId()];
        $nodeType = static::getContainer()->get(NodeTypes::class)->get('Page');
        self::assertInstanceOf(NodeType::class, $nodeType);
        self::assertSame('Page', $node->getNodeTypeName());
        self::assertSame($nodeType->getDefaultTtl(), $node->getTtl());
    }

    public function testBackofficeAddNeverOffersTrashAndDefaultsToDraft(): void
    {
        $nodesSourcesCreated = self::collectEvents(NodesSourcesCreatedEvent::class);
        $this->login([...self::ROLES, 'ROLE_SUPERADMIN']);

        $crawler = $this->client->request('GET', '/rz-admin/nodes/add/'.$this->translation()->getId());
        self::assertResponseIsSuccessful();
        $options = $crawler->filter('select[name="childnode[status]"] option')->each(fn ($option) => $option->attr('value'));
        self::assertSame(array_map(fn (NodeStatus $status) => (string) $status->value, [NodeStatus::DRAFT, NodeStatus::PENDING, NodeStatus::PUBLISHED, NodeStatus::ARCHIVED]), $options);

        // An empty status (no browser validation) creates a draft instead of failing.
        $form = $crawler->filter('form#add-node-form')->form();
        $values = $form->getPhpValues();
        $values['childnode']['title'] = $this->prefix.' no status';
        $values['childnode']['nodeTypeName'] = 'Page';
        $values['childnode']['status'] = '';
        $this->client->request('POST', $form->getUri(), $values);

        self::assertResponseRedirects();
        self::assertCount(1, $nodesSourcesCreated);
        $node = $this->reload($nodesSourcesCreated[0]->getNodeSource()->getNode());
        $this->created[] = [Node::class, (int) $node->getId()];
        self::assertSame(NodeStatus::DRAFT, $node->getStatus());
    }

    public function testBackofficeGenerateCreatesUnderParent(): void
    {
        $parent = $this->createParent('generate');
        $nodeCreated = self::collectEvents(NodeCreatedEvent::class);
        $this->login(self::ROLES);

        $this->client->jsonRequest('POST', '/rz-admin/nodes/create', [
            'csrfToken' => $this->ajaxToken(),
            'nodeTypeName' => 'Page',
            'parentNodeId' => $parent->getId(),
            'translationId' => $this->translation()->getId(),
            'tagId' => null,
        ]);

        self::assertResponseStatusCodeSame(201);
        self::assertCount(1, $nodeCreated);
        self::assertCount(1, $this->reload($parent)->getChildren());
    }

    public function testArticleAddCreatesUnderShadowContainerAfterVote(): void
    {
        $chroot = $this->createParent('article-chroot');
        $this->login(self::ROLES, $chroot);
        $this->client->request('GET', '/rz-admin/articles/add');
        self::assertResponseStatusCodeSame(403);

        $nodeCreated = self::collectEvents(NodeCreatedEvent::class);
        $this->login(self::ROLES);
        $crawler = $this->client->request('GET', '/rz-admin/articles/add');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form')->reduce(fn ($form) => $form->filter('input[name$="[title]"]')->count() > 0)->form();
        $titleField = $crawler->filter('input[name$="[title]"]')->attr('name');
        self::assertNotNull($titleField);
        $form[$titleField] = $this->prefix.' article';
        $this->client->submit($form);

        self::assertResponseRedirects();
        self::assertCount(1, $nodeCreated);
        $node = $nodeCreated[0]->getNode();
        self::assertNotNull($node->getId(), 'Creation events are dispatched once the node is flushed.');
        self::assertSame('articles', $this->reload($node)->getParent()?->getNodeName());
        $this->em()->remove($this->reload($node));
        $this->em()->flush();
    }

    /**
     * nodesVisibleByDefault (Neutral: false in its YAML, Page: key absent, true) applies to new nodes without an
     * explicit visibility; an explicit one wins and needs the status role only when it differs from that default.
     */
    public function testNewNodesTakeTheirTypeVisibilityByDefault(): void
    {
        self::assertFalse($this->nodeType('Neutral')->isNodesVisibleByDefault());
        self::assertTrue($this->nodeType('Page')->isNodesVisibleByDefault());

        $parent = $this->createParent('visibility');
        $editor = $this->actor(self::ROLES);

        // An editor without the status role creates hidden nodes of a hidden-by-default type.
        $hidden = $this->creator()->create($editor, $this->input($parent, nodeType: 'Neutral'))->getNode();
        $hiddenExplicit = $this->creator()->create($editor, $this->input($parent, nodeType: 'Neutral', visible: false))->getNode();
        $pageShown = $this->creator()->create($editor, $this->input($parent, visible: true))->getNode();

        foreach (['Neutral' => true, 'Page' => false] as $nodeType => $visible) {
            try {
                $this->creator()->check($editor, $this->input($parent, nodeType: $nodeType, visible: $visible));
                self::fail($nodeType.': a visibility other than the type default needs the status role.');
            } catch (AccessDeniedException) {
            }
        }
        $statusEditor = $this->actor([...self::ROLES, 'ROLE_ACCESS_NODES_STATUS']);
        $shown = $this->creator()->create($statusEditor, $this->input($parent, nodeType: 'Neutral', visible: true))->getNode();
        // Other creation paths apply the default too.
        $generated = static::getContainer()->get(UniqueNodeGenerator::class)->generate($this->nodeType('Neutral'), $this->translation(), $parent)->getNode();
        $page = $this->creator()->create(Actor::system(), $this->input($parent))->getNode();

        self::assertFalse($this->reload($hidden)->isVisible());
        self::assertFalse($this->reload($hiddenExplicit)->isVisible());
        self::assertTrue($this->reload($pageShown)->isVisible());
        self::assertTrue($this->reload($shown)->isVisible());
        self::assertFalse($this->reload($generated)->isVisible());

        // Duplication and transtyping keep the current value, whatever the type default.
        $duplicate = static::getContainer()->get(NodeDuplicatorService::class)->duplicate(Actor::system(), $this->reload($shown));
        self::assertTrue($this->reload($duplicate)->isVisible());
        static::getContainer()->get(NodeTranstyperService::class)->transtype(Actor::system(), $this->reload($page), $this->nodeType('Neutral'));
        $transtyped = $this->reload($page);
        self::assertSame('Neutral', $transtyped->getNodeTypeName());
        self::assertTrue($transtyped->isVisible());
    }

    public function testBackofficeAddHasNoVisibilityAndAppliesTypeDefault(): void
    {
        $nodesSourcesCreated = self::collectEvents(NodesSourcesCreatedEvent::class);
        $this->login([...self::ROLES, 'ROLE_SUPERADMIN']);

        $crawler = $this->client->request('GET', '/rz-admin/nodes/add/'.$this->translation()->getId());
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[name="childnode[visible]"]'));
        $form = $crawler->filter('form#add-node-form')->form();
        $form['childnode[title]'] = $this->prefix.' hidden';
        $form['childnode[nodeTypeName]'] = 'Neutral';
        $this->client->submit($form);

        self::assertResponseRedirects();
        self::assertCount(1, $nodesSourcesCreated);
        $node = $this->reload($nodesSourcesCreated[0]->getNodeSource()->getNode());
        $this->created[] = [Node::class, (int) $node->getId()];
        self::assertFalse($node->isVisible());
    }

    private function input(
        ?Node $parent,
        ?Tag $tag = null,
        bool $pushToTop = false,
        ?Node $node = null,
        string $nodeType = 'Page',
        ?bool $visible = null,
        ?PositionPlacement $placement = null,
        ?string $title = null,
    ): NodeCreationInput {
        return new NodeCreationInput($this->nodeType($nodeType), $this->translation(), $parent, $title, $tag, $pushToTop, $node, $visible, $placement);
    }

    private function nodeType(string $name): NodeType
    {
        $nodeType = static::getContainer()->get(NodeTypes::class)->get($name);
        self::assertInstanceOf(NodeType::class, $nodeType);

        return $nodeType;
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
        if (null !== $chroot) {
            $user->setChroot($this->em()->find(Node::class, $chroot->getId()));
        }
        $this->em()->persist($user);
        $this->em()->flush();
        // Removed before the nodes it may be chrooted on.
        $this->created[] = [User::class, (int) $user->getId()];

        $this->client->loginUser($user, 'main');
    }

    private function ajaxToken(): string
    {
        $this->client->request('GET', '/rz-admin');
        self::assertResponseIsSuccessful();
        preg_match("/ajaxToken['\"]?\s*:\s*'([^']+)'/", (string) $this->client->getResponse()->getContent(), $matches);
        self::assertArrayHasKey(1, $matches);

        return $matches[1];
    }

    private function createParent(string $suffix): Node
    {
        $source = $this->creator()->create(Actor::system(), $this->input(null));
        $node = $source->getNode();
        $node->setNodeName($this->prefix.'-'.$suffix);
        $this->em()->flush();
        $this->created[] = [Node::class, (int) $node->getId()];

        return $node;
    }

    private function createTag(): Tag
    {
        $tag = new Tag();
        $tag->setTagName($this->prefix.'-'.uniqid());
        $this->em()->persist($tag);
        $this->em()->flush();
        array_unshift($this->created, [Tag::class, (int) $tag->getId()]);

        return $tag;
    }

    private function translation(): Translation
    {
        $translation = static::getContainer()->get(TranslationRepository::class)->findDefault();
        self::assertInstanceOf(Translation::class, $translation);

        return $translation;
    }

    private function reload(Node $node): Node
    {
        $this->em()->clear();
        $reloaded = $this->em()->find(Node::class, $node->getId());
        self::assertInstanceOf(Node::class, $reloaded);

        return $reloaded;
    }

    private function creator(): NodeCreator
    {
        return static::getContainer()->get(NodeCreator::class);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
