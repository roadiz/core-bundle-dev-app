<?php

declare(strict_types=1);

namespace App\Tests;

use App\GeneratedEntity\NSArticle;
use App\GeneratedEntity\NSNeutral;
use App\GeneratedEntity\NSPage;
use App\Tests\Helper\EffectsCollectorTrait;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodesSourcesDocuments;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use RZ\Roadiz\CoreBundle\Entity\Redirection;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Entity\UserLogEntry;
use RZ\Roadiz\CoreBundle\Event\Node\NodeUpdatedEvent;
use RZ\Roadiz\CoreBundle\Event\NodesSources\NodesSourcesDeletedEvent;
use RZ\Roadiz\CoreBundle\Event\NodesSources\NodesSourcesUpdatedEvent;
use RZ\Roadiz\CoreBundle\Node\NodeTranstyperService;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use RZ\Roadiz\SolrBundle\Message\SolrDeleteMessage;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * NodeTranstyperService votes TRANSTYPE for an explicit actor, checks without writing anything (no test node or
 * translation), warns about lost values, keeps document usages with their context, and dispatches its events in the
 * transaction: deletion events for the old node-sources before their removal, update events after the flush.
 */
final class NodeTranstyperServiceTest extends WebTestCase
{
    use EffectsCollectorTrait;

    private const array TRANSTYPE_ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES', 'ROLE_ACCESS_NODES_SETTING'];

    private KernelBrowser $client;
    private string $prefix;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->prefix = 'nts-'.substr(md5(uniqid('', true)), 0, 10);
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
            if ($entity instanceof Node) {
                $entity->setParent(null);
            }
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }

        parent::tearDown();
    }

    public function testCheckWritesNothing(): void
    {
        $source = $this->createSource('Page', 'check');
        $counts = $this->counts();
        $deleted = self::collectEvents(NodesSourcesDeletedEvent::class);

        $result = $this->service()->check($this->actor(readOnly: true), $source->getNode(), $this->nodeType('Neutral'));
        $this->em()->flush();

        self::assertTrue($result->isValid());
        self::assertSame([
            sprintf('nodes/%s/nodeType', $source->getNode()->getId()) => ['from' => 'Page', 'to' => 'Neutral'],
        ], $result->changes);
        self::assertSame($counts, $this->counts());
        self::assertCount(0, $deleted);
        self::assertSame('Page', $this->reload($source->getNode())->getNodeTypeName());
    }

    public function testReadOnlyActorCanOnlyCheck(): void
    {
        $node = $this->createSource('Page', 'read-only')->getNode();
        try {
            $this->service()->transtype($this->actor(readOnly: true), $node, $this->nodeType('Neutral'));
            self::fail('A read-only actor must not transtype a node.');
        } catch (ReadOnlyActorException) {
        }
        self::assertSame('Page', $this->reload($node)->getNodeTypeName());
    }

    public function testActorMustBeGranted(): void
    {
        $chroot = $this->createSource('Page', 'chroot')->getNode();
        $inside = $this->createSource('Page', 'inside', $chroot)->getNode();

        foreach ([
            'no setting role' => [$this->actor(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES']), $inside],
            'chroot itself' => [$this->actor(chroot: $chroot), $chroot],
        ] as $label => [$actor, $node]) {
            try {
                $this->service()->check($actor, $node, $this->nodeType('Neutral'));
                self::fail($label.': the transtype must be denied.');
            } catch (AccessDeniedException) {
            }
        }

        self::assertTrue($this->service()->check($this->actor(chroot: $chroot), $inside, $this->nodeType('Neutral'))->isValid());
    }

    public function testRefusedTranstypesWriteNothing(): void
    {
        $node = $this->createSource('Page', 'refused')->getNode();
        $missing = (new NodeType())->setName('Missingtype'.ucfirst(substr($this->prefix, 4)));
        $counts = $this->counts();

        foreach ([
            'same type' => $this->nodeType('Page'),
            'missing source class' => $missing,
        ] as $label => $nodeType) {
            self::assertFalse($this->service()->check($this->actor(), $node, $nodeType)->isValid(), $label);
            try {
                $this->service()->transtype($this->actor(), $node, $nodeType);
                self::fail($label.': the transtype must be refused.');
            } catch (ValidationFailedException) {
            }
        }

        self::assertSame($counts, $this->counts());
        self::assertSame('Page', $this->reload($node)->getNodeTypeName());
    }

    public function testWarnsAboutLostValuesAndParent(): void
    {
        $parent = $this->createSource('Page', 'parent')->getNode();
        $source = $this->createSource('Page', 'child', $parent);
        self::assertInstanceOf(NSPage::class, $source);
        $source->setContent('Will be lost');
        $this->em()->flush();
        $locale = $source->getTranslation()->getLocale();
        $translator = static::getContainer()->get(TranslatorInterface::class);

        $warnings = $this->service()->check($this->actor(), $source->getNode(), $this->nodeType('Neutral'))->warnings;

        self::assertContains($translator->trans('node_source.field.%field%.in.%locale%.will.be.lost', ['%field%' => 'content', '%locale%' => $locale]), $warnings);
        self::assertContains($translator->trans('node_type.%type%.is.not.proposed.under.parent', ['%type%' => 'Neutral']), $warnings);
        self::assertNotContains($translator->trans('node_source.field.%field%.in.%locale%.will.be.lost', ['%field%' => 'sub_title', '%locale%' => $locale]), $warnings);

        $article = $this->createSource('Article', 'article');
        $article->setUnpublishedAt(new \DateTime('+1 month'));
        $this->em()->flush();
        $warnings = $this->service()->check($this->actor(), $article->getNode(), $this->nodeType('Page'))->warnings;
        self::assertContains($translator->trans('node_source.unpublished_at.in.%locale%.will.be.lost', ['%locale%' => $locale]), $warnings);
    }

    /**
     * A parent proposes its stack types too: a Neutral parent (no children-nodes field) stacking BasicBlock does not
     * propose Page, a Neutral parent proposing nothing proposes everything.
     */
    public function testParentStackTypesAreProposed(): void
    {
        $translator = static::getContainer()->get(TranslatorInterface::class);
        $notProposed = $translator->trans('node_type.%type%.is.not.proposed.under.parent', ['%type%' => 'Page']);

        $stacking = $this->createSource('Neutral', 'stacking')->getNode();
        $stacking->addStackType($this->nodeType('BasicBlock'));
        $this->em()->flush();
        $block = $this->createSource('BasicBlock', 'block', $stacking)->getNode();
        self::assertContains($notProposed, $this->service()->check($this->actor(), $block, $this->nodeType('Page'))->warnings);

        $plain = $this->createSource('Neutral', 'plain')->getNode();
        $other = $this->createSource('BasicBlock', 'other', $plain)->getNode();
        self::assertNotContains($notProposed, $this->service()->check($this->actor(), $other, $this->nodeType('Page'))->warnings);
    }

    /**
     * Documents fields need ROLE_ACCESS_DOCUMENTS to be viewed (NodeTypeFieldVoter::VIEW).
     */
    public function testLostValuesOfUnviewableFieldsAreNotNamed(): void
    {
        $document = (new Document())->setFilename($this->prefix.'.jpg')->setMimeType('image/jpeg')->setFolder('nts');
        $this->em()->persist($document);
        $this->em()->flush();
        $this->created[] = [Document::class, (int) $document->getId()];
        $source = $this->createSource('Page', 'unviewable');
        $this->em()->persist(new NodesSourcesDocuments($source, $document, $this->nodeType('Page')->getFieldByName('images')));
        $this->em()->flush();
        $node = $this->reload($source->getNode());
        $lost = static::getContainer()->get(TranslatorInterface::class)->trans('node_source.field.%field%.in.%locale%.will.be.lost', [
            '%field%' => 'images',
            '%locale%' => $source->getTranslation()->getLocale(),
        ]);

        $hidden = static::getContainer()->get(TranslatorInterface::class)->trans('node_source.hidden_fields.in.%locale%.will.be.lost', [
            '%locale%' => $source->getTranslation()->getLocale(),
        ]);

        // Without the field name, the actor is still told that hidden values will be lost.
        $warnings = $this->service()->check($this->actor(), $node, $this->nodeType('Neutral'))->warnings;
        self::assertNotContains($lost, $warnings);
        self::assertContains($hidden, $warnings);
        $warnings = $this->service()->check($this->actor([...self::TRANSTYPE_ROLES, 'ROLE_ACCESS_DOCUMENTS']), $node, $this->nodeType('Neutral'))->warnings;
        self::assertContains($lost, $warnings);
        self::assertNotContains($hidden, $warnings);
    }

    public function testTranstypeDispatchesEventsInTransaction(): void
    {
        $source = $this->createSource('Page', 'events');
        $node = $source->getNode();
        $oldId = (int) $source->getId();
        $connection = $this->em()->getConnection();
        $seen = [];
        $dispatcher = static::getContainer()->get('event_dispatcher');
        $dispatcher->addListener(NodesSourcesDeletedEvent::class, function (NodesSourcesDeletedEvent $event) use ($connection, &$seen): void {
            $seen[] = ['deleted', $event->getNodeSource()->getId(), $connection->isTransactionActive(), (int) $connection->fetchOne('SELECT COUNT(*) FROM nodes_sources WHERE id = ?', [$event->getNodeSource()->getId()])];
        });
        $dispatcher->addListener(NodeUpdatedEvent::class, function (NodeUpdatedEvent $event) use ($connection, &$seen): void {
            $seen[] = ['node', $connection->isTransactionActive(), $connection->fetchOne('SELECT discr FROM nodes_sources WHERE node_id = ?', [$event->getNode()->getId()])];
        });
        $updated = self::collectEvents(NodesSourcesUpdatedEvent::class);

        $this->service()->transtype(Actor::system(), $node, $this->nodeType('Neutral'));

        self::assertSame([['deleted', $oldId, true, 1], ['node', true, 'neutral']], $seen);
        self::assertCount(1, $updated);
        self::assertInstanceOf(NSNeutral::class, $updated[0]->getNodeSource());
        self::assertContains(
            $oldId,
            array_map(
                fn (SolrDeleteMessage $message) => $message->getIdentifier(),
                array_filter(self::sentMessages(), fn (object $message) => $message instanceof SolrDeleteMessage && NodesSources::class === $message->getClassname()),
            ),
        );
        $reloaded = $this->reload($node);
        self::assertSame('Neutral', $reloaded->getNodeTypeName());
        self::assertCount(1, $reloaded->getNodeSources());
    }

    public function testTranstypeKeepsDocumentUsageContextAndCreatesNoTestEntities(): void
    {
        $document = (new Document())
            ->setFilename($this->prefix.'.jpg')
            ->setMimeType('image/jpeg')
            ->setFolder('nts');
        $this->em()->persist($document);
        $this->em()->flush();
        $this->created[] = [Document::class, (int) $document->getId()];
        $article = $this->createSource('Article', 'documents');
        self::assertInstanceOf(NSArticle::class, $article);
        $article->setContent('Kept content');
        $usage = new NodesSourcesDocuments($article, $document, $this->nodeType('Article')->getFieldByName('images'));
        $usage->setHotspot(['x' => 0.25, 'y' => 0.75]);
        $usage->setImageCropAlignment('top-left');
        $usage->setPosition(3);
        $this->em()->persist($usage);
        $this->em()->flush();
        $node = $this->reload($article->getNode());
        $counts = $this->counts();

        $this->service()->transtype($this->actor(), $node, $this->nodeType('Page'));

        // Same nodes, node-sources and translations: no test node nor translation is written.
        self::assertSame(\array_slice($counts, 0, 3), \array_slice($this->counts(), 0, 3));
        $source = $this->reload($node)->getNodeSources()->first();
        self::assertInstanceOf(NSPage::class, $source);
        self::assertSame('Kept content', $source->getContent());
        $usages = array_values($source->getDocumentsByFields()->filter(fn (NodesSourcesDocuments $usage) => 'images' === $usage->getFieldName())->toArray());
        self::assertCount(1, $usages);
        self::assertSame($document->getId(), $usages[0]->getDocument()->getId());
        self::assertSame(['x' => 0.25, 'y' => 0.75], $usages[0]->getHotspot());
        self::assertSame('top-left', $usages[0]->getImageCropAlignment());
        self::assertEquals(3, $usages[0]->getPosition());
    }

    /**
     * Reading the redirections of the old node-source loads them: they must not re-insert it after its removal.
     */
    public function testTranstypeKeepsRedirectionsWithoutReinsertingTheOldSource(): void
    {
        $source = $this->createSource('Page', 'redirections');
        $redirection = (new Redirection())->setQuery('/'.$this->prefix)->setType(301);
        $redirection->setRedirectNodeSource($source);
        $this->em()->persist($redirection);
        $this->em()->flush();
        $oldId = (int) $source->getId();
        $node = $this->reload($source->getNode());

        $this->service()->transtype(Actor::system(), $node, $this->nodeType('Neutral'));

        $connection = $this->em()->getConnection();
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM nodes_sources WHERE id = ?', [$oldId]));
        self::assertSame(['neutral'], $connection->fetchFirstColumn('SELECT discr FROM nodes_sources WHERE node_id = ?', [$node->getId()]));
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM redirections WHERE query = ?', ['/'.$this->prefix]));
    }

    public function testCopiedSourceKeepsUnpublicationDate(): void
    {
        $article = $this->createSource('Article', 'unpublished');
        $date = new \DateTime('2030-01-02 03:04:05');
        $article->setUnpublishedAt($date);

        $copy = (new NSArticle($article->getNode(), $article->getTranslation()))->withNodesSources($article);

        self::assertEquals($date, $copy->getUnpublishedAt());
    }

    public function testBackofficeTranstypesThroughService(): void
    {
        $node = $this->createSource('Page', 'backoffice')->getNode();
        $deleted = self::collectEvents(NodesSourcesDeletedEvent::class);
        $this->login();

        $crawler = $this->client->request('GET', '/rz-admin/nodes/edit/'.$node->getId().'/transtype');
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form[name=transtype]')->form(['transtype[nodeTypeName]' => 'Neutral']));

        self::assertResponseRedirects();
        self::assertCount(1, $deleted);
        self::assertSame('Neutral', $this->reload($node)->getNodeTypeName());
    }

    /**
     * @param list<string> $roles
     */
    private function actor(array $roles = self::TRANSTYPE_ROLES, bool $readOnly = false, ?Node $chroot = null): Actor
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

    private function login(): void
    {
        $user = new User();
        $user->setUsername($this->prefix.'-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(self::TRANSTYPE_ROLES);
        $user->setEnabled(true);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = [User::class, (int) $user->getId()];

        $this->client->loginUser($user, 'main');
    }

    private function createSource(string $nodeTypeName, string $suffix, ?Node $parent = null): NodesSources
    {
        $container = static::getContainer();
        $translation = $container->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($translation);

        if (null !== $parent) {
            $parent = $this->em()->find(Node::class, $parent->getId());
        }
        $source = $container->get(UniqueNodeGenerator::class)->generate(
            nodeType: $this->nodeType($nodeTypeName),
            translation: $translation,
            parent: $parent,
        );
        $source->getNode()->setNodeName($this->prefix.'-'.$suffix);
        $this->em()->flush();
        $this->created[] = [Node::class, (int) $source->getNode()->getId()];

        return $source;
    }

    /**
     * @return array{int, int, int, int}
     */
    private function counts(): array
    {
        return [
            $this->em()->getRepository(Node::class)->count([]),
            $this->em()->getRepository(NodesSources::class)->count([]),
            $this->em()->getRepository(Translation::class)->count([]),
            $this->em()->getRepository(UserLogEntry::class)->count([]),
        ];
    }

    private function nodeType(string $name): NodeType
    {
        $nodeType = static::getContainer()->get(NodeTypes::class)->get($name);
        self::assertInstanceOf(NodeType::class, $nodeType);

        return $nodeType;
    }

    private function reload(Node $node): Node
    {
        $this->em()->clear();
        $reloaded = $this->em()->find(Node::class, $node->getId());
        self::assertInstanceOf(Node::class, $reloaded);

        return $reloaded;
    }

    private function service(): NodeTranstyperService
    {
        return static::getContainer()->get(NodeTranstyperService::class);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
