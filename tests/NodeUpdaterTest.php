<?php

declare(strict_types=1);

namespace App\Tests;

use App\GeneratedEntity\NSPage;
use App\Tests\Helper\EffectsCollectorTrait;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\TestHandler;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Event\Node\NodePathChangedEvent;
use RZ\Roadiz\CoreBundle\Event\Node\NodeUpdatedEvent;
use RZ\Roadiz\CoreBundle\Event\Node\NodeVisibilityChangedEvent;
use RZ\Roadiz\CoreBundle\Node\NodeCreationInput;
use RZ\Roadiz\CoreBundle\Node\NodeCreator;
use RZ\Roadiz\CoreBundle\Node\NodeSettingsInput;
use RZ\Roadiz\CoreBundle\Node\NodeUpdater;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * NodeUpdater votes each changed setting (EDIT_SETTING, EDIT_STATUS or EDIT_HOME) for an explicit actor, checks
 * without any effect, refuses a node name used elsewhere, and dispatches its events after the flush, inside the
 * transaction. The back-office settings form, stack types and ajax flags go through it.
 */
final class NodeUpdaterTest extends WebTestCase
{
    use EffectsCollectorTrait;

    private const array ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES', 'ROLE_ACCESS_NODES_SETTING', 'ROLE_ACCESS_NODES_STATUS'];

    private KernelBrowser $client;
    private string $prefix;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->prefix = 'nup-'.substr(md5(uniqid('', true)), 0, 10);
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
        $node = $this->createNode('check');
        $events = self::collectEvents(NodeUpdatedEvent::class);
        $actor = $this->actor(self::ROLES, readOnly: true);
        $input = NodeSettingsInput::fromNode($node);
        $input->ttl = 60;

        $check = $this->updater()->check($actor, $node, $input);
        self::assertTrue($check->isValid());
        self::assertSame([sprintf('nodes/%s/ttl', $node->getId()) => ['from' => $node->getTtl(), 'to' => 60]], $check->changes);
        try {
            $this->updater()->update($actor, $node, $input);
            self::fail('A read-only actor must not update a node.');
        } catch (ReadOnlyActorException) {
        }

        self::assertCount(0, $events);
        self::assertNotSame(60, $this->reload($node)->getTtl());
    }

    public function testEachChangedFieldIsVoted(): void
    {
        $chroot = $this->createNode('chroot');
        $node = $this->createNode('child', $chroot);
        $settingOnly = $this->actor(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES', 'ROLE_ACCESS_NODES_SETTING']);
        $statusOnly = $this->actor(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES', 'ROLE_ACCESS_NODES_STATUS']);
        $chrooted = $this->actor(self::ROLES, chroot: $chroot);

        foreach ([
            'status flag without status role' => [$settingOnly, 'visible', false],
            'setting without setting role' => [$statusOnly, 'ttl', 60],
            'home from a chroot' => [$chrooted, 'home', true],
        ] as $label => [$actor, $field, $value]) {
            $input = NodeSettingsInput::fromNode($node);
            $input->{$field} = $value;
            try {
                $this->updater()->check($actor, $node, $input);
                self::fail($label.': the change must be denied.');
            } catch (AccessDeniedException) {
            }
        }

        // Unchanged fields are not voted.
        foreach ([[$settingOnly, 'ttl', 60], [$statusOnly, 'visible', false], [$chrooted, 'locked', true]] as [$actor, $field, $value]) {
            $input = NodeSettingsInput::fromNode($node);
            $input->{$field} = $value;
            self::assertTrue($this->updater()->check($actor, $node, $input)->isValid());
        }
    }

    public function testNodeNameMustNotBeUsedElsewhere(): void
    {
        $node = $this->createNode('own');
        $other = $this->createNode('other');

        $input = NodeSettingsInput::fromNode($node);
        $input->nodeName = strtoupper($node->getNodeName());
        $check = $this->updater()->check(Actor::system(), $node, $input);
        self::assertTrue($check->isValid());
        self::assertSame([], $check->changes);

        $input->nodeName = $other->getNodeName();
        $check = $this->updater()->check(Actor::system(), $node, $input);
        self::assertCount(1, $check->violations);
        self::assertSame('nodeName', $check->violations->get(0)->getPropertyPath());
        try {
            $this->updater()->update(Actor::system(), $node, $input);
            self::fail('A node name used elsewhere must be refused.');
        } catch (ValidationFailedException) {
        }
        self::assertSame($this->prefix.'-own', $this->reload($node)->getNodeName());
    }

    /**
     * The saved name is the slug: it must not be blank nor longer than the column.
     */
    public function testSavedNodeNameIsValidated(): void
    {
        $node = $this->createNode('slug');

        foreach (['!!!', str_repeat('ß', 200)] as $nodeName) {
            $input = NodeSettingsInput::fromNode($node);
            $input->nodeName = $nodeName;
            $check = $this->updater()->check(Actor::system(), $node, $input);
            self::assertCount(1, $check->violations, $nodeName);
            self::assertSame('nodeName', $check->violations->get(0)->getPropertyPath());
            try {
                $this->updater()->update(Actor::system(), $node, $input);
                self::fail('An invalid saved name must be refused.');
            } catch (ValidationFailedException) {
            }
            $node = $this->reload($node);
            self::assertSame($this->prefix.'-slug', $node->getNodeName());
        }
    }

    /**
     * A stored name with capitals (older data) is kept when another field changes.
     */
    public function testStatusToggleKeepsLegacyNodeName(): void
    {
        $node = $this->createNode('legacy');
        $legacyName = ucfirst($this->prefix).'-Legacy';
        $this->em()->getConnection()->executeStatement('UPDATE nodes SET node_name = ? WHERE id = ?', [$legacyName, $node->getId()]);
        $node = $this->reload($node);
        $statusOnly = $this->actor(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES', 'ROLE_ACCESS_NODES_STATUS']);

        $input = NodeSettingsInput::fromNode($node);
        $input->visible = false;
        self::assertSame([sprintf('nodes/%s/visible', $node->getId()) => ['from' => true, 'to' => false]], $this->updater()->check($statusOnly, $node, $input)->changes);
        $this->updater()->update($statusOnly, $node, $input);

        $node = $this->reload($node);
        self::assertSame($legacyName, $node->getNodeName());
        self::assertFalse($node->isVisible());

        // Only lowering its case is not a name used elsewhere.
        $input = NodeSettingsInput::fromNode($node);
        $input->nodeName = mb_strtolower($legacyName);
        self::assertTrue($this->updater()->check(Actor::system(), $node, $input)->isValid());
    }

    public function testUpdateDispatchesEventsAfterFlushInsideTransaction(): void
    {
        $node = $this->createNode('events');
        $connection = $this->em()->getConnection();
        $seen = [];
        $dispatcher = static::getContainer()->get('event_dispatcher');
        foreach ([NodePathChangedEvent::class, NodeVisibilityChangedEvent::class, NodeUpdatedEvent::class] as $class) {
            $dispatcher->addListener($class, function (object $event) use ($class, $connection, $node, &$seen): void {
                $row = $connection->fetchAssociative('SELECT node_name, visible FROM nodes WHERE id = ?', [$node->getId()]);
                $seen[] = [$class, $connection->isTransactionActive(), $row['node_name'] ?? null, (bool) ($row['visible'] ?? true)];
            });
        }
        $input = NodeSettingsInput::fromNode($node);
        $input->nodeName = $this->prefix.' Renamed';
        $input->visible = false;

        $this->updater()->update(Actor::system(), $node, $input);

        $renamed = $this->prefix.'-renamed';
        self::assertSame([
            [NodePathChangedEvent::class, true, $renamed, false],
            [NodeVisibilityChangedEvent::class, true, $renamed, false],
            [NodeUpdatedEvent::class, true, $renamed, false],
        ], $seen);
        $handler = static::getContainer()->get('monolog.handler.test');
        self::assertInstanceOf(TestHandler::class, $handler);
        self::assertTrue($handler->hasInfoThatContains($renamed));
    }

    public function testApplyManyDispatchesWhatUpdateDispatchesForVisibility(): void
    {
        $parent = $this->createNode('bulk-parent');
        $this->createNode('bulk-child', $parent);
        $hidden = $this->createNode('bulk-hidden');
        $hidden->setVisible(false);
        $this->em()->flush();
        $paths = self::collectEvents(NodePathChangedEvent::class);
        $visibility = self::collectEvents(NodeVisibilityChangedEvent::class);
        $updated = self::collectEvents(NodeUpdatedEvent::class);

        $changed = $this->updater()->applyMany(Actor::system(), [$parent, $hidden], false);

        self::assertSame(1, $changed);
        foreach ([$paths, $visibility, $updated] as $events) {
            self::assertSame([$parent], array_map(fn ($event) => $event->getNode(), $events->getArrayCopy()));
        }
        self::assertFalse($this->reload($parent)->isVisible());
    }

    public function testLockAndShadowKeepTheNodeName(): void
    {
        $node = $this->createNode('lock');
        $node->setDynamicNodeName(true);
        $this->em()->flush();

        $input = NodeSettingsInput::fromNode($node);
        $input->locked = true;
        $this->updater()->update(Actor::system(), $node, $input);
        $node = $this->reload($node);
        self::assertTrue($node->isLocked());
        self::assertFalse($node->isDynamicNodeName());

        $input = NodeSettingsInput::fromNode($node);
        $input->locked = false;
        $input->shadow = true;
        $this->updater()->update(Actor::system(), $node, $input);
        $node = $this->reload($node);
        self::assertTrue($node->isShadow());
        self::assertTrue($node->isLocked());
    }

    public function testBackofficeFormUpdatesThroughUpdater(): void
    {
        $node = $this->createNode('form');
        $other = $this->createNode('taken');
        $visibility = self::collectEvents(NodeVisibilityChangedEvent::class);
        $this->login(self::ROLES);

        $crawler = $this->client->request('GET', '/rz-admin/nodes/edit/'.$node->getId());
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form#edit-node-form')->form();
        $form['node[nodeName]'] = $other->getNodeName();
        $this->client->submit($form);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#edit-node-form', 'This node name is already used');
        self::assertSame($this->prefix.'-form', $this->reload($node)->getNodeName());

        $crawler = $this->client->request('GET', '/rz-admin/nodes/edit/'.$node->getId());
        $form = $crawler->filter('form#edit-node-form')->form();
        $form['node[nodeName]'] = $this->prefix.'-edited';
        $form['node[visible]']->untick();
        $this->client->submit($form);
        self::assertResponseRedirects();

        $node = $this->reload($node);
        self::assertSame($this->prefix.'-edited', $node->getNodeName());
        self::assertFalse($node->isVisible());
        self::assertCount(1, $visibility);
    }

    public function testBackofficeStackTypeAndAjaxFlagGoThroughUpdater(): void
    {
        $node = $this->createNode('stack');
        $node->setHidingChildren(true);
        $this->em()->flush();
        $updated = self::collectEvents(NodeUpdatedEvent::class);
        $this->login(self::ROLES);

        $crawler = $this->client->request('GET', '/rz-admin/nodes/edit/'.$node->getId());
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="add_stack_type"]')->form();
        $form['add_stack_type[nodeTypeName]'] = 'Page';
        $this->client->submit($form);
        self::assertResponseRedirects();
        self::assertSame(['Page'], $this->reload($node)->getStackTypes()->map(fn ($type) => $type->getNodeTypeName())->getValues());
        self::assertCount(1, $updated);

        $this->client->jsonRequest('POST', '/rz-admin/ajax/nodes/statuses', [
            'csrfToken' => $this->ajaxToken(),
            'nodeId' => $node->getId(),
            'statusName' => 'locked',
            'statusValue' => true,
        ]);
        self::assertResponseStatusCodeSame(206);
        self::assertTrue($this->reload($node)->isLocked());
        self::assertCount(2, $updated);
    }

    public function testSetStackTypesReplacesThemInOneTransaction(): void
    {
        $node = $this->createNode('stacks');
        $node->addStackType(static::getContainer()->get(NodeTypes::class)->get('Page') ?? throw new \LogicException());
        $this->em()->flush();
        $updated = self::collectEvents(NodeUpdatedEvent::class);
        $actor = $this->actor(self::ROLES);

        $check = $this->updater()->checkStackTypes($actor, $node, ['Unknown', 'Article']);
        self::assertSame(['stackTypes[0]'], array_map(fn ($violation) => $violation->getPropertyPath(), iterator_to_array($check->violations)));
        try {
            $this->updater()->setStackTypes($actor, $node, ['Unknown', 'Article']);
            self::fail('An unknown node-type must be refused.');
        } catch (ValidationFailedException) {
        }
        try {
            $this->updater()->checkStackTypes($this->actor(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES']), $node, ['Article']);
            self::fail('Stack types need the settings right.');
        } catch (AccessDeniedException) {
        }

        $check = $this->updater()->checkStackTypes($actor, $node, ['Neutral', 'Article', 'Article']);
        self::assertSame([sprintf('nodes/%s/stackTypes', $node->getId()) => ['from' => ['Page'], 'to' => ['Article', 'Neutral']]], $check->changes);
        $this->updater()->setStackTypes($actor, $node, ['Neutral', 'Article', 'Article']);
        self::assertSame(['Article', 'Neutral'], NodeUpdater::stackTypeNames($this->reload($node)));
        self::assertCount(1, $updated);

        // The same list again changes nothing, and is not voted: the status right alone may send it back.
        $statusOnly = $this->actor(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES', 'ROLE_ACCESS_NODES_STATUS']);
        self::assertSame([], $this->updater()->checkStackTypes($statusOnly, $node, ['Neutral', 'Article'])->changes);
        $this->updater()->setStackTypes($actor, $this->reload($node), ['Article', 'Neutral']);
        self::assertCount(1, $updated);
    }

    /**
     * The node-types bag also resolves node-source classes: a stack type is only a canonical node-type name.
     */
    public function testStackTypesRefuseNodeSourceClassNames(): void
    {
        $node = $this->createNode('stack-class');
        $node->addStackType(static::getContainer()->get(NodeTypes::class)->get('Page') ?? throw new \LogicException());
        $this->em()->flush();
        $actor = $this->actor(self::ROLES);

        $check = $this->updater()->checkStackTypes($actor, $node, ['Page', NSPage::class]);
        self::assertSame(['stackTypes[1]'], array_map(fn ($violation) => $violation->getPropertyPath(), iterator_to_array($check->violations)));
        try {
            $this->updater()->setStackTypes($actor, $node, [NSPage::class]);
            self::fail('A node-source class must be refused.');
        } catch (ValidationFailedException) {
        }
        self::assertSame(['Page'], NodeUpdater::stackTypeNames($this->reload($node)));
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
    private function login(array $roles): void
    {
        $user = new User();
        $user->setUsername($this->prefix.'-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles($roles);
        $user->setEnabled(true);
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
        $node->setDynamicNodeName(false);
        $this->em()->flush();
        if (null === $parent) {
            $this->created[] = [Node::class, (int) $node->getId()];
        }

        return $node;
    }

    private function reload(Node $node): Node
    {
        $this->em()->clear();
        $reloaded = $this->em()->find(Node::class, $node->getId());
        self::assertInstanceOf(Node::class, $reloaded);

        return $reloaded;
    }

    private function updater(): NodeUpdater
    {
        return static::getContainer()->get(NodeUpdater::class);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
