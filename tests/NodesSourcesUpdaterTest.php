<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Helper\EffectsCollectorTrait;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Exception\EntityManagerClosed;
use Monolog\Handler\TestHandler;
use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Entity\UserLogEntry;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Event\NodesSources\NodesSourcesDeletedEvent;
use RZ\Roadiz\CoreBundle\Event\NodesSources\NodesSourcesPreUpdatedEvent;
use RZ\Roadiz\CoreBundle\Event\NodesSources\NodesSourcesUpdatedEvent;
use RZ\Roadiz\CoreBundle\Model\DocumentDto;
use RZ\Roadiz\CoreBundle\Node\NodeFieldRelationWriter;
use RZ\Roadiz\CoreBundle\Node\NodeTranslator;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\NodeSource\NodesSourcesInput;
use RZ\Roadiz\CoreBundle\NodeSource\NodesSourcesUpdater;
use RZ\Roadiz\CoreBundle\Repository\AllStatusesNodeRepository;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * NodesSourcesUpdater votes and validates each changed value for an explicit actor, checks `required` on the
 * final state, checks without any effect, and dispatches its events around the flush, inside the transaction.
 */
final class NodesSourcesUpdaterTest extends KernelTestCase
{
    use EffectsCollectorTrait;

    private const array ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES'];

    private string $prefix;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->prefix = 'nsu-'.substr(md5(uniqid('', true)), 0, 10);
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
        $source = $this->createSource('Article');
        $source->setTitle('Before');
        $this->em()->flush();
        $events = self::collectEvents(NodesSourcesPreUpdatedEvent::class);
        $versions = $this->versionCount();
        $messages = \count(self::sentMessages());
        $actor = $this->actor(self::ROLES, readOnly: true);
        $input = new NodesSourcesInput(['title' => 'After', 'content' => 'Content', 'realm_a_secret' => null]);

        $check = $this->updater()->check($actor, $source, $input);
        $prefix = sprintf('nodes/%s/sources/%s/', $source->getNode()->getId(), $source->getTranslation()->getLocale());
        self::assertTrue($check->isValid());
        self::assertSame([
            $prefix.'title' => ['from' => 'Before', 'to' => 'After'],
            $prefix.'content' => ['from' => null, 'to' => 'Content'],
        ], $check->changes, 'Unchanged values are left out.');
        try {
            $this->updater()->update($actor, $source, $input);
            self::fail('A read-only actor must not update a node-source.');
        } catch (ReadOnlyActorException) {
        }

        self::assertCount(0, $events);
        self::assertSame($versions, $this->versionCount());
        self::assertCount($messages, self::sentMessages());
        self::assertSame('Before', $this->reload($source)->getTitle());
    }

    public function testUpdateDispatchesEventsAroundFlushInsideTransaction(): void
    {
        $source = $this->createSource('Article');
        $source->setTitle('Before');
        $this->em()->flush();
        $connection = $this->em()->getConnection();
        $seen = [];
        $dispatcher = static::getContainer()->get('event_dispatcher');
        foreach ([NodesSourcesPreUpdatedEvent::class, NodesSourcesUpdatedEvent::class] as $class) {
            $dispatcher->addListener($class, function () use ($class, $connection, $source, &$seen): void {
                $seen[] = [$class, $connection->isTransactionActive(), $connection->fetchOne('SELECT title FROM nodes_sources WHERE id = ?', [$source->getId()])];
            });
        }
        $versions = $this->versionCount();

        $this->updater()->update(Actor::system(), $source, new NodesSourcesInput(['title' => 'After', 'content' => 'Content']));

        self::assertSame([
            [NodesSourcesPreUpdatedEvent::class, true, 'Before'],
            [NodesSourcesUpdatedEvent::class, true, 'After'],
        ], $seen);
        self::assertGreaterThan($versions, $this->versionCount());
        $handler = static::getContainer()->get('monolog.handler.test');
        self::assertInstanceOf(TestHandler::class, $handler);
        self::assertTrue($handler->hasInfoThatContains($source->getNode()->getNodeName()));
        $reloaded = $this->reload($source);
        self::assertSame('After', $reloaded->getTitle());
        self::assertSame('Content', $reloaded->getContent());
    }

    public function testFailingListenerRollsBack(): void
    {
        $source = $this->createSource('Article');
        $source->setTitle('Before');
        $this->em()->flush();
        $messages = \count(self::sentMessages());
        static::getContainer()->get('event_dispatcher')->addListener(
            NodesSourcesUpdatedEvent::class,
            fn () => throw new \RuntimeException('Listener failure.')
        );

        try {
            $this->updater()->update(Actor::system(), $source, new NodesSourcesInput(['title' => 'After']));
            self::fail('The listener failure must be thrown.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Listener failure.', $exception->getMessage());
        }

        self::assertCount($messages, self::sentMessages());
        static::getContainer()->get('doctrine')->resetManager();
        self::assertSame('Before', $this->reload($source)->getTitle());
    }

    public function testEachChangeIsVoted(): void
    {
        $chroot = $this->createSource('Article');
        $chroot->setTitle('Chroot');
        $this->em()->flush();
        $chrooted = $this->actor(self::ROLES, chroot: $chroot->getNode());

        try {
            $this->updater()->check($this->actor(['ROLE_BACKEND_USER']), $chroot, new NodesSourcesInput());
            self::fail('EDIT_CONTENT is required.');
        } catch (AccessDeniedException) {
        }
        self::assertTrue($this->updater()->check($chrooted, $chroot, new NodesSourcesInput(['title' => 'Chroot', 'content' => 'Content']))->isValid(), 'Unchanged base fields are not voted.');
        try {
            $this->updater()->check($chrooted, $chroot, new NodesSourcesInput(['title' => 'Renamed']));
            self::fail('A chrooted user must not change its chroot title (EDIT_BASE_CONTENT).');
        } catch (AccessDeniedException) {
        }
        try {
            $this->updater()->check($this->actor(self::ROLES), $chroot, new NodesSourcesInput(['images' => [$this->createDocument()->getId()]]));
            self::fail('Documents fields require ROLE_ACCESS_DOCUMENTS.');
        } catch (AccessDeniedException) {
        }
    }

    /**
     * Without VIEW on a field, any value sent is refused alike: unknown, existing or identical to the stored one.
     */
    public function testFieldViewIsVotedBeforeReadingValues(): void
    {
        $page = $this->createSource('Page');
        $document = $this->createDocument();

        foreach ([[0], [$document->getId()], []] as $images) {
            try {
                $this->updater()->check($this->actor(self::ROLES), $page, new NodesSourcesInput(['images' => $images]));
                self::fail('Documents fields require ROLE_ACCESS_DOCUMENTS, whatever the value.');
            } catch (AccessDeniedException) {
            }
        }
    }

    public function testInvalidAndUnexpectedValuesAreViolations(): void
    {
        $page = $this->createSource('Page');

        $check = $this->updater()->check(Actor::system(), $page, new NodesSourcesInput([
            'unknown' => 'x',
            'publishedAt' => '2024-05-01T10:00:00+00:00',
            'over_title' => 12,
            'metaDescription' => 'Too short',
            'email_test' => 'not an email',
        ]));

        self::assertSame(['unknown', 'publishedAt', 'over_title', 'metaDescription', 'email_test'], array_slice($this->paths($check->violations), 0, 5));
        try {
            $this->updater()->update(Actor::system(), $page, new NodesSourcesInput(['over_title' => 12]));
            self::fail('An invalid value must be refused.');
        } catch (ValidationFailedException) {
        }
    }

    /**
     * `required` is checked on the final state of the fields the actor may view; other rules only on changes.
     */
    public function testRequiredOnFinalStateAndRulesOnChanges(): void
    {
        $page = $this->createSource('Page');
        $field = $this->field('Page', 'custom_form');
        [$formA, $formB] = [$this->createCustomForm(), $this->createCustomForm()];
        static::getContainer()->get(NodeFieldRelationWriter::class)->replaceCustomForms($page->getNode(), $field, [$formA, $formB]);
        $this->em()->flush();

        $check = $this->updater()->check($this->actor(self::ROLES), $page, new NodesSourcesInput(['over_title' => 'Over']));
        self::assertEqualsCanonicalizing(
            ['sub_title', 'node_references', 'users', 'folder_references', 'main_user'],
            $this->paths($check->violations),
            'Images are not reported to an actor who cannot view documents fields; custom forms are unchanged.',
        );

        $check = $this->updater()->check(Actor::system(), $page, new NodesSourcesInput(['over_title' => 'Over'], requiredOnSentFieldsOnly: true));
        self::assertTrue($check->isValid(), 'Only the fields sent can be required.');
        $check = $this->updater()->check(Actor::system(), $page, new NodesSourcesInput(['sub_title' => ''], requiredOnSentFieldsOnly: true));
        self::assertSame(['sub_title'], $this->paths($check->violations));

        $check = $this->updater()->check(Actor::system(), $page, new NodesSourcesInput(['custom_form' => [$formB->getId(), $formA->getId()]]));
        self::assertContains('custom_form', $this->paths($check->violations), 'A changed relation is counted.');
        self::assertContains('images', $this->paths($check->violations));
    }

    public function testHiddenFieldsAreIgnoredWithWarning(): void
    {
        $source = $this->createSource('Article');
        $field = $this->field('Article', 'content');
        $field->setVisible(false);
        try {
            foreach (['Changed', 12, null] as $value) {
                $check = $this->updater()->check(Actor::system(), $source, new NodesSourcesInput(['content' => $value]));
                self::assertTrue($check->isValid());
                self::assertSame([], $check->changes);
                self::assertCount(1, $check->warnings);
                self::assertStringContainsString('content', $check->warnings[0]);
            }
        } finally {
            $field->setVisible(true);
        }
    }

    public function testUniversalFieldsAreEditedOnDefaultTranslationOnly(): void
    {
        $other = $this->createTranslation();
        $default = $this->createSource('Article');
        static::getContainer()->get(NodeTranslator::class)->translateNode(null, $other, $default->getNode());
        $this->em()->flush();
        $translated = $default->getNode()->getNodeSourcesByTranslation($other)->first();
        self::assertInstanceOf(NodesSources::class, $translated);
        $document = $this->createDocument();
        $related = $this->createSource('Article')->getNode();

        $check = $this->updater()->check(Actor::system(), $translated, new NodesSourcesInput([
            'images' => [$document->getId()],
            'related_article' => [$related->getId()],
        ]));
        self::assertSame(['images'], $this->paths($check->violations));
        self::assertCount(1, $check->warnings, 'Nodes references are shared by all translations.');
        self::assertTrue($this->updater()->check(Actor::system(), $translated, new NodesSourcesInput(['images' => []]))->isValid(), 'Unchanged universal values are accepted.');

        $this->updater()->update(Actor::system(), $default, new NodesSourcesInput(['images' => [$document->getId()]]));
        $this->em()->clear();
        $translated = $this->em()->find(NodesSources::class, $translated->getId());
        self::assertInstanceOf(NodesSources::class, $translated);
        self::assertSame([$document->getId()], array_map(fn (DocumentDto $image) => $image->getId(), $translated->getImages()), 'Universal values are copied to the other translations.');
    }

    public function testDateTimesAreSavedInDefaultTimeZone(): void
    {
        $source = $this->createSource('Article');
        $timeZone = date_default_timezone_get();
        date_default_timezone_set('Europe/Paris');
        try {
            $check = $this->updater()->check(Actor::system(), $source, new NodesSourcesInput(['publishedAt' => '2024-06-01T11:00:00+00:00']));
            self::assertSame(
                '2024-06-01T13:00:00+02:00',
                $check->changes[sprintf('nodes/%s/sources/%s/publishedAt', $source->getNode()->getId(), $source->getTranslation()->getLocale())]['to'],
            );
            $this->updater()->update(Actor::system(), $source, new NodesSourcesInput(['publishedAt' => '2024-06-01T11:00:00+00:00']));
            self::assertSame(
                '13:00:00',
                $this->em()->getConnection()->fetchOne('SELECT TIME(published_at) FROM nodes_sources WHERE id = ?', [$source->getId()]),
            );
            self::assertSame(
                (new \DateTime('2024-06-01T11:00:00+00:00'))->getTimestamp(),
                $this->reload($source)->getPublishedAt()?->getTimestamp(),
            );
        } finally {
            date_default_timezone_set($timeZone);
        }
    }

    /**
     * When a publication date changes, unpublishedAt must be later than publishedAt, on the final state.
     */
    public function testUnpublishedAtMustBeAfterPublishedAt(): void
    {
        $source = $this->createSource('Article');
        $source->setPublishedAt(new \DateTime('2026-01-02T10:00:00'));
        $this->em()->flush();
        $check = fn (array $values) => $this->paths($this->updater()->check(Actor::system(), $source, new NodesSourcesInput($values))->violations);

        self::assertSame([], $check(['unpublishedAt' => '2026-01-03T10:00:00']));
        self::assertSame(['unpublishedAt'], $check(['unpublishedAt' => '2026-01-01T10:00:00']), 'Compared with the stored publishedAt.');
        self::assertSame(['unpublishedAt'], $check(['unpublishedAt' => '2026-01-02T10:00:00']), 'Equal dates are refused.');
        self::assertSame([], $check(['publishedAt' => '2025-12-31T10:00:00', 'unpublishedAt' => '2026-01-01T10:00:00']));
        self::assertSame([], $check(['publishedAt' => null, 'unpublishedAt' => '2026-01-01T10:00:00']), 'Not published yet.');

        $source->setUnpublishedAt(new \DateTime('2026-01-01T10:00:00'));
        $this->em()->flush();
        self::assertSame([], $check(['title' => 'Edited']), 'Dates left unchanged are not checked.');
        self::assertSame(['unpublishedAt'], $check(['publishedAt' => '2026-01-05T10:00:00']), 'Compared with the stored unpublishedAt.');
        self::assertSame([], $check(['unpublishedAt' => null]), 'Never unpublished.');
    }

    /**
     * Base text fields are compared and validated as their setters save them: trimmed, meta fields not nullable.
     */
    public function testBaseTextIsNormalizedLikeSetters(): void
    {
        $source = $this->createSource('Article');
        $source->setTitle('Title');
        $this->em()->flush();
        $prefix = sprintf('nodes/%s/sources/%s/', $source->getNode()->getId(), $source->getTranslation()->getLocale());

        $check = $this->updater()->check(Actor::system(), $source, new NodesSourcesInput([
            'title' => '  Title  ',
            'metaTitle' => null,
            'metaDescription' => null,
        ]));
        self::assertTrue($check->isValid());
        self::assertSame([], $check->changes);

        $check = $this->updater()->check(Actor::system(), $source, new NodesSourcesInput([
            'title' => '  Renamed ',
            'metaDescription' => 'abc'.str_repeat(' ', 30),
        ]));
        self::assertSame(['metaDescription'], $this->paths($check->violations));
        self::assertSame(['from' => 'Title', 'to' => 'Renamed'], $check->changes[$prefix.'title']);
    }

    /**
     * New references are voted (unpublished nodes READ, entities READ when a voter supports them, documents
     * ATTACH and READ); references already there are kept without vote. A refused reference is the same
     * violation as an unknown one.
     */
    public function testNewReferencesAreVoted(): void
    {
        $chroot = $this->createSource('Article');
        $source = $this->createSource('Article', $chroot->getNode());
        $outside = $this->createSource('Article')->getNode();
        $published = $this->createSource('Article')->getNode();
        $published->setStatus(NodeStatus::PUBLISHED);
        $trashed = $this->createSource('Article')->getNode();
        $trashed->setStatus(NodeStatus::DELETED);
        $this->em()->flush();
        static::getContainer()->get(NodeFieldRelationWriter::class)->replaceNodes($source->getNode(), $this->field('Article', 'related_article'), [$trashed]);
        $this->em()->flush();
        $chrooted = $this->actor(self::ROLES, chroot: $chroot->getNode());

        self::assertTrue($this->updater()->check($chrooted, $source, new NodesSourcesInput(['related_article' => [$trashed->getId(), $published->getId()]]))->isValid());
        $refused = $this->updater()->check($chrooted, $source, new NodesSourcesInput(['related_article' => [$outside->getId()]]))->violations;
        $unknown = $this->updater()->check($chrooted, $source, new NodesSourcesInput(['related_article' => [0]]))->violations;
        self::assertSame(['related_article'], $this->paths($refused), 'An unpublished node the actor cannot read must not be referenced.');
        self::assertSame(['related_article'], $this->paths($unknown));
        self::assertSame($unknown->get(0)->getMessage(), $refused->get(0)->getMessage());

        $documentsActor = $this->actor([...self::ROLES, 'ROLE_ACCESS_DOCUMENTS']);
        $document = $this->createDocument();
        $this->updater()->update($documentsActor, $source, new NodesSourcesInput(['images' => [$document->getId()]]));
        self::assertCount(1, $this->reload($source)->getImages());

        $user = $this->createUser();
        $page = $this->createSource('Page');
        $folder = $this->createFolder();
        $check = $this->updater()->check($this->actor(self::ROLES), $page, new NodesSourcesInput(['main_user' => $user->getId()]));
        self::assertContains('main_user', $this->paths($check->violations), 'Users require UserVoter::VIEW.');
        $check = $this->updater()->check($this->actor([...self::ROLES, 'ROLE_ACCESS_USERS']), $page, new NodesSourcesInput(['main_user' => $user->getId()]));
        self::assertNotContains('main_user', $this->paths($check->violations));
        self::assertArrayHasKey(sprintf('nodes/%s/sources/%s/main_user', $page->getNode()->getId(), $page->getTranslation()->getLocale()), $check->changes);
        $page->{$this->field('Page', 'main_user')->getSetterName()}($user);
        $this->em()->flush();
        $check = $this->updater()->check($this->actor(self::ROLES), $page, new NodesSourcesInput(['main_user' => $user->getId(), 'over_title' => 'Over']));
        self::assertNotContains('main_user', $this->paths($check->violations), 'An existing user reference is not voted again.');
        $check = $this->updater()->check($this->actor(self::ROLES), $page, new NodesSourcesInput(['folder_references' => [$folder->getId()]]));
        self::assertContains('folder_references', $this->paths($check->violations), 'Folders require ROLE_ACCESS_DOCUMENTS.');
        $check = $this->updater()->check($documentsActor, $page, new NodesSourcesInput(['folder_references' => [$folder->getId()]]));
        self::assertNotContains('folder_references', $this->paths($check->violations));
    }

    /**
     * The node-types allowed in a nodes field are checked on the added nodes only: existing references stay valid.
     */
    public function testAddedNodesOnlyMustMatchAllowedNodeTypes(): void
    {
        $source = $this->createSource('Article');
        $page = $this->createSource('Page')->getNode();
        $otherPage = $this->createSource('Page')->getNode();
        $article = $this->createSource('Article')->getNode();
        static::getContainer()->get(NodeFieldRelationWriter::class)->replaceNodes($source->getNode(), $this->field('Article', 'related_article'), [$page]);
        $this->em()->flush();

        $refused = $this->updater()->check(Actor::system(), $source, new NodesSourcesInput(['related_article' => [$page->getId(), $otherPage->getId()]]));
        self::assertSame(['related_article'], $this->paths($refused->violations), 'An added node of another node-type is refused.');

        $this->updater()->update(Actor::system(), $source, new NodesSourcesInput(['related_article' => [$article->getId(), $page->getId()]]));
        self::assertSame(
            [$article->getId(), $page->getId()],
            array_map(fn (Node $related) => $related->getId(), static::getContainer()->get(AllStatusesNodeRepository::class)->findByNodeAndField($this->reload($source)->getNode(), $this->field('Article', 'related_article'))),
            'The existing reference is kept while another one is added and the list reordered.',
        );
    }

    /**
     * A failing update with a new document reference leaves no link behind: the rolled-back
     * NodesSourcesDocuments, persisted by cascade, cannot be flushed later in the request.
     */
    public function testFailingDocumentsUpdateLeavesNoLink(): void
    {
        $source = $this->createSource('Article');
        $document = $this->createDocument();
        static::getContainer()->get('event_dispatcher')->addListener(
            NodesSourcesPreUpdatedEvent::class,
            fn () => throw new \RuntimeException('Listener failure.'),
        );

        try {
            $this->updater()->update(Actor::system(), $source, new NodesSourcesInput(['images' => [$document->getId()]]));
            self::fail('The listener failure must be thrown.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Listener failure.', $exception->getMessage());
        }

        $connection = $this->em()->getConnection();
        $links = fn (): int => (int) $connection->fetchOne('SELECT COUNT(*) FROM nodes_sources_documents WHERE ns_id = ?', [$source->getId()]);
        self::assertSame(0, $links());
        self::assertFalse($this->em()->isOpen(), 'No later flush can save the rolled-back link.');
        try {
            $this->em()->flush();
            self::fail('A closed entity manager must not flush.');
        } catch (EntityManagerClosed) {
        }
        self::assertSame(0, $links());
    }

    /**
     * The node-sources are counted again under lock inside the transaction, from the latest committed rows: a
     * translation removed concurrently, after the check and unseen by the transaction snapshot, is counted.
     */
    public function testRemovalRecountsUnderLock(): void
    {
        $translated = $this->createTranslatedSource();
        $node = $translated->getNode();
        $sibling = $node->getNodeSources()->filter(fn (NodesSources $source) => $source !== $translated)->first();
        self::assertInstanceOf(NodesSources::class, $sibling);
        $connection = $this->em()->getConnection();
        $concurrent = DriverManager::getConnection($connection->getParams(), $connection->getConfiguration());

        try {
            static::getContainer()->get(TransactionRunner::class)->run(function () use ($connection, $concurrent, $node, $sibling, $translated): void {
                // The first read takes the snapshot of this transaction.
                self::assertSame(2, (int) $connection->fetchOne('SELECT COUNT(*) FROM nodes_sources WHERE node_id = ?', [$node->getId()]));
                $concurrent->executeStatement('DELETE FROM nodes_sources WHERE id = ?', [$sibling->getId()]);
                $this->updater()->remove(Actor::system(), $translated);
            });
            self::fail('The last node-source must not be removed.');
        } catch (ValidationFailedException) {
        } finally {
            $concurrent->close();
        }

        static::getContainer()->get('doctrine')->resetManager();
        self::assertNotNull($this->em()->find(NodesSources::class, $translated->getId()));
    }

    public function testLastNodeSourceCannotBeRemoved(): void
    {
        $source = $this->createSource('Article');

        $check = $this->updater()->checkRemoval(Actor::system(), $source);
        self::assertCount(1, $check->violations);
        try {
            $this->updater()->remove(Actor::system(), $source);
            self::fail('The last node-source must not be removed.');
        } catch (ValidationFailedException) {
        }
        self::assertNotNull($this->em()->find(NodesSources::class, $source->getId()));
    }

    public function testRemovalIsVotedAndReadOnlyActorCanOnlyCheck(): void
    {
        $translated = $this->createTranslatedSource();
        $messages = \count(self::sentMessages());

        try {
            $this->updater()->checkRemoval($this->actor(self::ROLES), $translated);
            self::fail('NodeVoter::DELETE is required.');
        } catch (AccessDeniedException) {
        }
        $readOnly = $this->actor([...self::ROLES, 'ROLE_ACCESS_NODES_DELETE'], readOnly: true);
        $check = $this->updater()->checkRemoval($readOnly, $translated);
        self::assertTrue($check->isValid());
        self::assertSame([
            sprintf('nodes/%s/sources/%s', $translated->getNode()->getId(), $translated->getTranslation()->getLocale()) => ['from' => $translated->getId(), 'to' => null],
        ], $check->changes);
        try {
            $this->updater()->remove($readOnly, $translated);
            self::fail('A read-only actor must not remove a node-source.');
        } catch (ReadOnlyActorException) {
        }

        self::assertCount($messages, self::sentMessages());
        self::assertNotNull($this->reload($translated));
    }

    /**
     * NodesSourcesDeletedEvent is dispatched inside the transaction, before the removal is flushed.
     */
    public function testRemoveDispatchesEventBeforeFlushInsideTransaction(): void
    {
        $translated = $this->createTranslatedSource();
        $id = $translated->getId();
        $node = $translated->getNode();
        $connection = $this->em()->getConnection();
        $seen = [];
        static::getContainer()->get('event_dispatcher')->addListener(
            NodesSourcesDeletedEvent::class,
            function (NodesSourcesDeletedEvent $event) use ($connection, $id, &$seen): void {
                $seen[] = [
                    $event->getNodeSource()->getId(),
                    $connection->isTransactionActive(),
                    (int) $connection->fetchOne('SELECT COUNT(*) FROM nodes_sources WHERE id = ?', [$id]),
                ];
            },
        );

        $this->updater()->remove($this->actor([...self::ROLES, 'ROLE_ACCESS_NODES_DELETE']), $translated);

        self::assertSame([[$id, true, 1]], $seen);
        self::assertCount(1, $node->getNodeSources(), 'The node no longer holds the removed node-source.');
        $this->em()->clear();
        self::assertNull($this->em()->find(NodesSources::class, $id));
        $handler = static::getContainer()->get('monolog.handler.test');
        self::assertInstanceOf(TestHandler::class, $handler);
        self::assertTrue($handler->hasInfoThatContains($node->getNodeName()));
    }

    public function testFailingRemovalListenerRollsBack(): void
    {
        $translated = $this->createTranslatedSource();
        $messages = \count(self::sentMessages());
        static::getContainer()->get('event_dispatcher')->addListener(
            NodesSourcesDeletedEvent::class,
            fn () => throw new \RuntimeException('Listener failure.'),
        );

        try {
            $this->updater()->remove(Actor::system(), $translated);
            self::fail('The listener failure must be thrown.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Listener failure.', $exception->getMessage());
        }

        self::assertCount($messages, self::sentMessages());
        static::getContainer()->get('doctrine')->resetManager();
        self::assertNotNull($this->em()->find(NodesSources::class, $translated->getId()));
    }

    private function createTranslatedSource(): NodesSources
    {
        $other = $this->createTranslation();
        $default = $this->createSource('Article');
        static::getContainer()->get(NodeTranslator::class)->translateNode(null, $other, $default->getNode());
        $this->em()->flush();
        $translated = $default->getNode()->getNodeSourcesByTranslation($other)->first();
        self::assertInstanceOf(NodesSources::class, $translated);

        return $translated;
    }

    /**
     * @return list<string>
     */
    private function paths(ConstraintViolationListInterface $violations): array
    {
        $paths = [];
        foreach ($violations as $violation) {
            $paths[] = $violation->getPropertyPath();
        }

        return $paths;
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

    private function field(string $nodeTypeName, string $name): NodeTypeField
    {
        $field = static::getContainer()->get(DecoratedNodeTypes::class)->get($nodeTypeName)?->getFieldByName($name);
        self::assertInstanceOf(NodeTypeField::class, $field);

        return $field;
    }

    private function createSource(string $nodeTypeName, ?Node $parent = null): NodesSources
    {
        $container = static::getContainer();
        $nodeType = $container->get(DecoratedNodeTypes::class)->get($nodeTypeName);
        $translation = $container->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($nodeType);
        self::assertNotNull($translation);

        $source = $container->get(UniqueNodeGenerator::class)->generate(nodeType: $nodeType, translation: $translation, parent: $parent);
        if (null === $parent) {
            $this->created[] = [Node::class, (int) $source->getNode()->getId()];
        }

        return $source;
    }

    private function createTranslation(): Translation
    {
        $used = array_map(
            static fn (Translation $translation): string => $translation->getLocale(),
            $this->em()->getRepository(Translation::class)->findAll(),
        );
        $locale = array_values(array_diff(array_keys(Translation::$availableLocales), $used))[0] ?? null;
        self::assertNotNull($locale);
        $translation = (new Translation())->setName($this->prefix.'-'.uniqid())->setLocale($locale)->setAvailable(true);
        $this->em()->persist($translation);
        $this->em()->flush();
        $this->created[] = [Translation::class, (int) $translation->getId()];

        return $translation;
    }

    private function createDocument(): Document
    {
        $document = (new Document())
            ->setFilename($this->prefix.'-'.uniqid().'.jpg')
            ->setMimeType('image/jpeg')
            ->setFolder('nsu');
        $this->em()->persist($document);
        $this->em()->flush();
        $this->created[] = [Document::class, (int) $document->getId()];

        return $document;
    }

    private function createCustomForm(): CustomForm
    {
        $customForm = (new CustomForm())->setName($this->prefix.'-'.uniqid());
        $customForm->setDisplayName($customForm->getName());
        $this->em()->persist($customForm);
        $this->em()->flush();
        $this->created[] = [CustomForm::class, (int) $customForm->getId()];

        return $customForm;
    }

    private function createFolder(): Folder
    {
        $folder = (new Folder())->setFolderName($this->prefix.'-'.uniqid());
        $this->em()->persist($folder);
        $this->em()->flush();
        $this->created[] = [Folder::class, (int) $folder->getId()];

        return $folder;
    }

    private function createUser(): User
    {
        $user = new User();
        $user->setUsername($this->prefix.'-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = [User::class, (int) $user->getId()];

        return $user;
    }

    private function versionCount(): int
    {
        return $this->em()->getRepository(UserLogEntry::class)->count([]);
    }

    private function reload(NodesSources $source): NodesSources
    {
        $this->em()->clear();
        $reloaded = $this->em()->find(NodesSources::class, $source->getId());
        self::assertInstanceOf(NodesSources::class, $reloaded);

        return $reloaded;
    }

    private function updater(): NodesSourcesUpdater
    {
        return static::getContainer()->get(NodesSourcesUpdater::class);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
