<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Helper\ActorTrait;
use App\Tests\Helper\DoctrineTrait;
use App\Tests\Helper\EffectsCollectorTrait;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\TagTranslation;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Event\Tag\TagCreatedEvent;
use RZ\Roadiz\CoreBundle\Event\Tag\TagDeletedEvent;
use RZ\Roadiz\CoreBundle\Event\Tag\TagUpdatedEvent;
use RZ\Roadiz\CoreBundle\Model\LeafMoveInput;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TagTranslationRepository;
use RZ\Roadiz\CoreBundle\Repository\UserLogEntryRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use RZ\Roadiz\CoreBundle\Tag\TagInput;
use RZ\Roadiz\CoreBundle\Tag\TagManager;
use RZ\Roadiz\CoreBundle\Tag\TagTranslationInput;
use RZ\Roadiz\CoreBundle\Tag\TagTranslationVersionReverter;
use RZ\Roadiz\Documents\DocumentFolderGenerator;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * TagManager votes TagVoter for an explicit actor, checks without any effect, refuses duplicate names, cycles and
 * locked descendants, and dispatches its events inside the transaction.
 */
final class TagManagerTest extends WebTestCase
{
    use ActorTrait;
    use DoctrineTrait;
    use EffectsCollectorTrait;

    private const array ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_TAGS'];
    private const array DELETE_ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_TAGS', 'ROLE_ACCESS_TAGS_DELETE'];
    private const array DOCUMENT_ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_TAGS', 'ROLE_ACCESS_DOCUMENTS'];

    private KernelBrowser $client;
    private string $prefix;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->prefix = 'tm-'.substr(md5(uniqid('', true)), 0, 10);
    }

    #[\Override]
    protected function tearDown(): void
    {
        if (!$this->em()->isOpen()) {
            static::getContainer()->get('doctrine')->resetManager();
        }
        $em = $this->em();
        $em->clear();
        // Tags created by the manager or the back-office are found by their name.
        $created = [];
        foreach ($em->getRepository(Tag::class)->findAll() as $tag) {
            if (str_starts_with($tag->getTagName(), $this->prefix) && null === $tag->getParent()) {
                $created[] = [Tag::class, (int) $tag->getId()];
            }
        }
        foreach ([...array_reverse($this->created), ...$created] as [$class, $id]) {
            $entity = $em->find($class, $id);
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }

        parent::tearDown();
    }

    public function testCreateAddsDefaultTranslationAtLastPositionAndDispatchesAfterFlush(): void
    {
        $parent = $this->createTag('parent');
        $sibling = $this->createTag('sibling', $parent, position: 5);
        $connection = $this->em()->getConnection();
        $seen = [];
        static::getContainer()->get('event_dispatcher')->addListener(
            TagCreatedEvent::class,
            function (TagCreatedEvent $event) use ($connection, &$seen): void {
                $seen[] = [$connection->isTransactionActive(), null !== $event->getTag()->getId()];
            }
        );

        $tag = $this->manager()->create($this->actor(self::ROLES), new TagInput($this->prefix.' New Tag', color: null), $parent);

        self::assertSame([[true, true]], $seen);
        $tag = $this->reload($tag);
        self::assertSame($this->prefix.'-new-tag', $tag->getTagName());
        self::assertSame($parent->getId(), $tag->getParent()?->getId());
        self::assertSame($sibling->getPosition() + 1, $tag->getPosition());
        self::assertSame('#000000', $tag->getColor());
        $translation = $tag->getTranslatedTagsByTranslation($this->defaultTranslation())->first();
        self::assertInstanceOf(TagTranslation::class, $translation);
        self::assertSame($this->prefix.' New Tag', $translation->getName());
    }

    public function testCheckHasNoEffectAndRefusesDuplicateNames(): void
    {
        $existing = $this->createTag('existing');
        $actor = $this->actor(self::DELETE_ROLES, readOnly: true);
        $sent = \count(self::sentMessages());

        $result = $this->manager()->checkCreate($actor, new TagInput(strtoupper(str_replace('-', ' ', $existing->getTagName()))));
        self::assertFalse($result->isValid(), 'A name with the same slug is a duplicate.');
        self::assertSame('tagName', $result->violations->get(0)->getPropertyPath());

        $result = $this->manager()->checkUpdate($actor, $existing, new TagInput($existing->getTagName(), visible: false, childrenOrder: 'createdAt'));
        self::assertTrue($result->isValid(), 'A tag keeps its own name.');
        self::assertSame([
            sprintf('tags/%s/visible', $existing->getId()) => ['from' => true, 'to' => false],
            sprintf('tags/%s/childrenOrder', $existing->getId()) => ['from' => 'position', 'to' => 'createdAt'],
        ], $result->changes);

        self::assertTrue($this->manager()->checkMove($actor, $existing, new LeafMoveInput(position: 42.0))->isValid());
        self::assertTrue($this->manager()->checkDelete($actor, $existing)->isValid());
        self::assertTrue($this->manager()->checkCreateMany($actor, [$this->prefix.'-a', $this->prefix.'-b'], $existing)->isValid());

        $reloaded = $this->reload($existing);
        self::assertTrue($reloaded->isVisible());
        self::assertSame(1.0, $reloaded->getPosition());
        self::assertCount(0, $reloaded->getChildren());
        self::assertCount($sent, self::sentMessages());
    }

    public function testValidatesTheStoredSlugNotTheRawName(): void
    {
        $actor = $this->actor(self::ROLES, readOnly: true);

        foreach (['   ', '!!!', str_repeat('œ', 200)] as $name) {
            $result = $this->manager()->checkCreate($actor, new TagInput($name));
            self::assertFalse($result->isValid(), sprintf('"%s" must be refused.', $name));
            self::assertSame('tagName', $result->violations->get(0)->getPropertyPath());
        }
        $result = $this->manager()->checkCreate($actor, new TagInput($this->prefix.'-x', childrenOrder: 'unknown', childrenOrderDirection: 'UP'));
        self::assertCount(2, $result->violations);
        // A raw name longer than TagInput allows is refused even when its slug is short.
        self::assertFalse($this->manager()->checkCreateMany($actor, ['a'.str_repeat('!', 251)], null)->isValid());
    }

    public function testReadOnlyAndUngrantedActorsAreRefused(): void
    {
        $tag = $this->createTag('refused');
        try {
            $this->manager()->update($this->actor(self::ROLES, readOnly: true), $tag, new TagInput($tag->getTagName(), visible: false));
            self::fail('A read-only actor must not edit a tag.');
        } catch (ReadOnlyActorException) {
        }
        foreach ([
            'create at root' => [['ROLE_BACKEND_USER'], fn (Actor $actor) => $this->manager()->checkCreate($actor, new TagInput($this->prefix.'-root'))],
            'create under a tag' => [['ROLE_BACKEND_USER'], fn (Actor $actor) => $this->manager()->checkCreate($actor, new TagInput($this->prefix.'-child'), $tag)],
            'create many' => [['ROLE_BACKEND_USER'], fn (Actor $actor) => $this->manager()->checkCreateMany($actor, [$this->prefix.'-child'], $tag)],
            'edit' => [['ROLE_BACKEND_USER'], fn (Actor $actor) => $this->manager()->checkUpdate($actor, $tag, new TagInput($this->prefix.'-x'))],
            'move' => [['ROLE_BACKEND_USER'], fn (Actor $actor) => $this->manager()->checkMove($actor, $tag, new LeafMoveInput())],
            'delete without the delete role' => [self::ROLES, fn (Actor $actor) => $this->manager()->checkDelete($actor, $tag)],
        ] as $label => [$roles, $check]) {
            try {
                $check($this->actor($roles));
                self::fail($label.': must be denied.');
            } catch (AccessDeniedException) {
            }
        }
        $tag->setLocked(true);
        $this->em()->flush();
        try {
            $this->manager()->checkDelete($this->actor(self::DELETE_ROLES), $tag);
            self::fail('A locked tag must not be deleted.');
        } catch (AccessDeniedException) {
        }
        self::assertTrue($this->reload($tag)->isVisible());
    }

    public function testCreateManyIsAllOrNothingAndKeepsTheGivenOrder(): void
    {
        $parent = $this->createTag('many');
        $existing = $this->createTag('many-existing', $parent, position: 3);
        $actor = $this->actor(self::ROLES);

        foreach ([
            'existing name' => [$this->prefix.'-one', $existing->getTagName()],
            'same tag name twice' => [$this->prefix.'-two', strtoupper($this->prefix).' TWO'],
            'blank' => [' ', '<b></b>'],
        ] as $label => $names) {
            $result = $this->manager()->checkCreateMany($actor, $names, $parent);
            self::assertFalse($result->isValid(), $label);
            self::assertSame('names', $result->violations->get(0)->getPropertyPath(), $label);
            try {
                $this->manager()->createMany($actor, $names, $parent);
                self::fail($label.': must be refused.');
            } catch (ValidationFailedException) {
            }
        }
        $parent = $this->reload($parent);
        self::assertCount(1, $parent->getChildren());

        $created = self::collectEvents(TagCreatedEvent::class);
        $tags = $this->manager()->createMany($actor, [$this->prefix.' Zeta', ' '.$this->prefix.' Alpha '], $parent);

        self::assertCount(2, $created);
        $children = $this->reload($parent)->getChildren()->toArray();
        self::assertSame(
            [$existing->getId(), $tags[0]->getId(), $tags[1]->getId()],
            array_map(fn (Tag $tag) => $tag->getId(), $children),
        );
        self::assertSame([3.0, 4.0, 5.0], array_map(fn (Tag $tag) => $tag->getPosition(), $children));
        self::assertSame($this->prefix.'-alpha', $children[2]->getTagName());
    }

    public function testUpdateRenamesAndDispatchesInsideTransaction(): void
    {
        $tag = $this->createTag('update');
        $other = $this->createTag('update-other');
        $actor = $this->actor(self::ROLES);

        try {
            $this->manager()->update($actor, $tag, new TagInput($other->getTagName()));
            self::fail('A used tag name must be refused.');
        } catch (ValidationFailedException) {
        }

        $connection = $this->em()->getConnection();
        $seen = [];
        static::getContainer()->get('event_dispatcher')->addListener(
            TagUpdatedEvent::class,
            function () use ($connection, &$seen): void {
                $seen[] = $connection->isTransactionActive();
            }
        );
        $this->manager()->update($actor, $tag, new TagInput($this->prefix.' Renamed', locked: true, color: '#ff0000', childrenOrderDirection: 'DESC'));

        self::assertSame([true], $seen);
        $reloaded = $this->reload($tag);
        self::assertSame($this->prefix.'-renamed', $reloaded->getTagName());
        self::assertTrue($reloaded->isLocked());
        self::assertSame('#ff0000', $reloaded->getColor());
        self::assertSame('DESC', $reloaded->getChildrenOrderDirection());
    }

    public function testColorIsCheckedWhenItChangesOnly(): void
    {
        $actor = $this->actor(self::ROLES);
        $paths = fn (ConstraintViolationListInterface $violations): array => array_map(
            fn (ConstraintViolationInterface $violation): string => $violation->getPropertyPath(),
            iterator_to_array($violations, false),
        );
        self::assertSame(['color'], $paths($this->manager()->checkCreate($actor, new TagInput($this->prefix.' New', color: 'red'))->violations));

        // A color stored before the check (e.g. imported) never blocks other edits.
        $tag = $this->createTag('legacy-color');
        $tag->setColor('red');
        $this->em()->flush();
        $input = TagInput::fromTag($tag);
        $input->visible = false;
        $this->manager()->update($actor, $tag, $input);
        self::assertFalse($this->reload($tag)->isVisible());

        $tag = $this->reload($tag);
        $input = TagInput::fromTag($tag);
        $input->color = 'blue';
        self::assertSame(['color'], $paths($this->manager()->checkUpdate($actor, $tag, $input)->violations));
    }

    public function testCycleCheckStopsOnCorruptedParentLoops(): void
    {
        $first = new Tag();
        $second = new Tag();
        $first->setParent($second);
        $second->setParent($first);

        self::assertTrue((new LeafMoveInput($first))->createsCycle(new Tag()));
    }

    public function testForeignLeavesAcceptsReferencesAndRefusesOtherTrees(): void
    {
        $id = $this->createTag('referenced')->getId();
        $this->em()->clear();
        $reference = $this->em()->getReference(Tag::class, $id);
        self::assertTrue($this->em()->isUninitializedObject($reference));

        self::assertSame([], (new LeafMoveInput($reference, before: new Tag()))->foreignLeaves(Tag::class));
        self::assertSame(['parent', 'after'], (new LeafMoveInput(new Folder(), after: new Node()))->foreignLeaves(Tag::class));
    }

    public function testCheckMoveListsParentAndPositionChanges(): void
    {
        $target = $this->createTag('target');
        $tag = $this->createTag('moved');
        $actor = $this->actor(self::ROLES);

        self::assertSame([
            sprintf('tags/%s/parent', $tag->getId()) => ['from' => null, 'to' => $target->getId()],
            sprintf('tags/%s/position', $tag->getId()) => ['from' => $tag->getPosition(), 'to' => 42.0],
        ], $this->manager()->checkMove($actor, $tag, new LeafMoveInput($target, 42.0))->changes);
        self::assertSame([], $this->manager()->checkMove($actor, $tag, new LeafMoveInput())->changes);
    }

    public function testMoveRefusesCyclesAndRenumbersPositions(): void
    {
        $top = $this->createTag('top');
        $child = $this->createTag('child', $top, position: 1);
        $first = $this->createTag('first', $top, position: 2);
        $foreign = $this->createTag('foreign');
        $actor = $this->actor(self::ROLES);

        foreach ([
            'cycle' => [$top, new LeafMoveInput($child)],
            'itself' => [$top, new LeafMoveInput($top)],
            'foreign sibling' => [$child, new LeafMoveInput($top, after: $foreign)],
            'itself as sibling' => [$child, new LeafMoveInput($top, before: $child)],
            // Both root items: the sibling parent check alone would accept the folder.
            'folder as root sibling' => [$foreign, new LeafMoveInput(after: new Folder())],
        ] as $label => [$tag, $input]) {
            self::assertFalse($this->manager()->checkMove($actor, $tag, $input)->isValid(), $label);
            try {
                $this->manager()->move($actor, $tag, $input);
                self::fail($label.': the move must be refused.');
            } catch (ValidationFailedException) {
            }
        }

        $updated = self::collectEvents(TagUpdatedEvent::class);
        $this->manager()->move($actor, $first, new LeafMoveInput($top, before: $child));
        self::assertCount(1, $updated);
        $children = $this->reload($top)->getChildren()->toArray();
        self::assertSame([$first->getId(), $child->getId()], array_map(fn (Tag $t) => $t->getId(), $children));
        self::assertSame([1.0, 2.0], array_map(fn (Tag $t) => $t->getPosition(), $children));

        $this->em()->clear();
        $foreign = $this->em()->find(Tag::class, $foreign->getId());
        $child = $this->em()->find(Tag::class, $child->getId());
        self::assertInstanceOf(Tag::class, $foreign);
        self::assertInstanceOf(Tag::class, $child);
        $this->manager()->move($actor, $foreign, new LeafMoveInput($child, position: 1.0));
        self::assertSame($child->getId(), $this->reload($foreign)->getParent()?->getId());
    }

    public function testDeleteRefusesLockedDescendantsThenDeletesTreeAndKeepsTaggedNodes(): void
    {
        $top = $this->createTag('delete');
        $child = $this->createTag('delete-child', $top);
        $child->setLocked(true);
        $node = $this->createNode();
        $node->addTag($child);
        $this->em()->flush();
        $actor = $this->actor(self::DELETE_ROLES);

        $result = $this->manager()->checkDelete($actor, $top);
        self::assertFalse($result->isValid());
        self::assertSame('children', $result->violations->get(0)->getPropertyPath());
        self::assertSame(['1 tagged node will lose the deleted tags.'], $result->warnings);

        $child->setLocked(false);
        $this->em()->flush();
        $ids = [$top->getId(), $child->getId()];
        $connection = $this->em()->getConnection();
        $seen = [];
        static::getContainer()->get('event_dispatcher')->addListener(
            TagDeletedEvent::class,
            function (TagDeletedEvent $event) use ($connection, &$seen): void {
                $seen[] = [$connection->isTransactionActive(), $event->getTag()->getId()];
            }
        );
        $this->manager()->delete($actor, $top);

        self::assertSame([[true, $ids[0]]], $seen);
        $this->em()->clear();
        foreach ($ids as $id) {
            self::assertNull($this->em()->find(Tag::class, $id));
        }
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM tags_translations WHERE tag_id IN (?, ?)', $ids));
        $reloadedNode = $this->em()->find(Node::class, $node->getId());
        self::assertInstanceOf(Node::class, $reloadedNode);
        self::assertCount(0, $reloadedNode->getTags());
    }

    public function testBackofficeMovesBeforeNextSiblingAndRefusesCycles(): void
    {
        $top = $this->createTag('bo-top');
        $child = $this->createTag('bo-child', $top);
        $moved = $this->createTag('bo-moved');
        $this->login(self::ROLES);
        $token = $this->ajaxToken();

        $this->client->jsonRequest('POST', '/rz-admin/ajax/tag/position', [
            'csrfToken' => $token,
            'id' => $moved->getId(),
            'newParentId' => $top->getId(),
            'nextId' => $child->getId(),
        ]);
        self::assertResponseStatusCodeSame(206);
        self::assertSame(
            [$moved->getId(), $child->getId()],
            array_map(fn (Tag $t) => $t->getId(), $this->reload($top)->getChildren()->toArray()),
        );

        $this->client->jsonRequest('POST', '/rz-admin/ajax/tag/position', [
            'csrfToken' => $token,
            'id' => $top->getId(),
            'newParentId' => $child->getId(),
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertNull($this->reload($top)->getParent());
    }

    public function testBackofficeFormsCreateEditAndReportDuplicateNames(): void
    {
        $existing = $this->createTag('bo-existing');
        $this->login(self::ROLES);

        $crawler = $this->client->request('GET', '/rz-admin/tags/add');
        $this->client->submit($crawler->filter('#add-tag-form')->form(['tag[tagName]' => $existing->getTagName()]));
        self::assertResponseStatusCodeSame(200);
        self::assertSelectorTextContains('#add-tag-form', 'This value is already used.');

        $crawler = $this->client->request('GET', '/rz-admin/tags/add-child/'.$existing->getId());
        $this->client->submit($crawler->filter('#add-tag-form')->form(['tag[tagName]' => $this->prefix.' Bo Child']));
        self::assertResponseRedirects();
        $child = $this->reload($existing)->getChildren()->first();
        self::assertInstanceOf(Tag::class, $child);
        self::assertSame($this->prefix.'-bo-child', $child->getTagName());

        $crawler = $this->client->request('GET', '/rz-admin/tags/edit/'.$child->getId().'/settings');
        $this->client->submit($crawler->filter('#edit-tag-form')->form(['tag[tagName]' => $existing->getTagName()]));
        self::assertResponseStatusCodeSame(200);
        self::assertSelectorTextContains('#edit-tag-form', 'This value is already used.');

        $crawler = $this->client->request('GET', '/rz-admin/tags/edit/'.$child->getId().'/settings');
        $this->client->submit($crawler->filter('#edit-tag-form')->form(['tag[tagName]' => $this->prefix.'-bo-renamed']));
        self::assertResponseRedirects('/rz-admin/tags/edit/'.$child->getId().'/settings');
        self::assertSame($this->prefix.'-bo-renamed', $this->reload($child)->getTagName());

        $crawler = $this->client->request('GET', '/rz-admin/tags/add-multiple-child/'.$existing->getId());
        $this->client->submit($crawler->filter('#add-tag-form')->form(['multitags[names]' => $this->prefix.' Same, '.strtoupper($this->prefix).' SAME']));
        self::assertResponseStatusCodeSame(200);
        self::assertSelectorTextContains('#add-tag-form', 'is given twice');

        $crawler = $this->client->request('GET', '/rz-admin/tags/add-multiple-child/'.$existing->getId());
        $this->client->submit($crawler->filter('#add-tag-form')->form(['multitags[names]' => $this->prefix.' One, '.$this->prefix.' Two']));
        self::assertResponseRedirects('/rz-admin/tags/tree/'.$existing->getId());
        self::assertCount(3, $this->reload($existing)->getChildren());
    }

    public function testBackofficeDeletionsSkipTagsWithLockedDescendants(): void
    {
        $blocked = $this->createTag('bo-blocked');
        $locked = $this->createTag('bo-blocked-child', $blocked);
        $locked->setLocked(true);
        $blockedChild = $this->createTag('bo-blocked-other-child', $blocked, position: 2);
        $deleted = $this->createTag('bo-deleted');
        $deletedChild = $this->createTag('bo-deleted-child', $deleted);
        $this->em()->flush();
        $this->login(self::DELETE_ROLES);

        $crawler = $this->client->request('GET', '/rz-admin/tags/delete/'.$blocked->getId());
        $this->client->submit($crawler->filter('input[name="form[tagId]"]')->closest('form')?->form() ?? throw new \LogicException('No delete form.'));
        self::assertResponseStatusCodeSame(200);
        self::assertSelectorTextContains('body', sprintf('Tag "%s" cannot be deleted.', $locked->getTagName()));

        $deletions = self::collectEvents(TagDeletedEvent::class);
        // A selected descendant is deleted with its selected ancestor, or alone when that ancestor is refused.
        $ids = json_encode([$blocked->getId(), $blockedChild->getId(), $deleted->getId(), $deletedChild->getId()], flags: JSON_THROW_ON_ERROR);
        $crawler = $this->client->request('GET', '/rz-admin/tags/bulk-delete', ['deleteForm' => ['tagsIds' => $ids, 'referer' => '/rz-admin/tags']]);
        $csrf = $crawler->filter('input[name="deleteForm[_token]"]')->attr('value');
        $this->client->request('POST', '/rz-admin/tags/bulk-delete', [
            'deleteForm' => ['tagsIds' => $ids, 'referer' => '/rz-admin/tags', '_token' => $csrf],
        ]);
        self::assertResponseRedirects('/rz-admin/tags');

        self::assertCount(2, $deletions);
        $this->em()->clear();
        self::assertNotNull($this->em()->find(Tag::class, $blocked->getId()));
        self::assertNull($this->em()->find(Tag::class, $blockedChild->getId()));
        self::assertNotNull($this->em()->find(Tag::class, $locked->getId()));
        self::assertNull($this->em()->find(Tag::class, $deleted->getId()));
        self::assertNull($this->em()->find(Tag::class, $deletedChild->getId()));
    }

    public function testFindOrCreateByPathFindsWithoutVoteAndCreatesMissingTagsAtTheEndOfTheirParent(): void
    {
        $parent = $this->createTag('path');
        $this->createTag('path-child', $parent, position: 3);
        $created = self::collectEvents(TagCreatedEvent::class);
        $nobody = $this->actor(['ROLE_BACKEND_USER'], readOnly: true);

        self::assertSame($parent->getId(), $this->manager()->findOrCreateByPath($nobody, 'unknown/'.$parent->getTagName().'/')?->getId(), 'Finding needs no right.');
        self::assertTrue($this->manager()->checkFindOrCreateByPath($nobody, $parent->getTagName())->isValid());
        self::assertNull($this->manager()->findOrCreateByPath($nobody, ' / '));

        $path = $parent->getTagName().'/'.$this->prefix.' Path A/'.$this->prefix.' Path B';
        foreach ([
            'create under a tag' => [$this->actor(['ROLE_BACKEND_USER']), $path, AccessDeniedException::class],
            'create at root' => [$this->actor(['ROLE_BACKEND_USER']), $this->prefix.' Root/'.$this->prefix.' Leaf', AccessDeniedException::class],
            'read-only' => [$this->actor(self::ROLES, readOnly: true), $path, ReadOnlyActorException::class],
        ] as $label => [$actor, $deniedPath, $exception]) {
            try {
                $this->manager()->findOrCreateByPath($actor, $deniedPath);
                self::fail($label.': must be refused.');
            } catch (AccessDeniedException|ReadOnlyActorException $e) {
                self::assertInstanceOf($exception, $e, $label);
            }
        }

        $actor = $this->actor(self::ROLES);
        foreach ([
            'same tag name twice' => $parent->getTagName().'/'.$this->prefix.' Twice/'.strtoupper($this->prefix).' TWICE',
            'blank tag name' => $parent->getTagName().'/!!!',
        ] as $label => $invalidPath) {
            self::assertFalse($this->manager()->checkFindOrCreateByPath($actor, $invalidPath)->isValid(), $label);
            try {
                $this->manager()->findOrCreateByPath($actor, $invalidPath);
                self::fail($label.': must be refused.');
            } catch (ValidationFailedException) {
            }
        }
        self::assertSame([
            'tags/new/'.$this->prefix.'-path-a' => ['from' => null, 'to' => $this->prefix.'-path-a'],
            'tags/new/'.$this->prefix.'-path-b' => ['from' => null, 'to' => $this->prefix.'-path-b'],
        ], $this->manager()->checkFindOrCreateByPath($actor, $path)->changes);
        self::assertCount(1, $this->reload($parent)->getChildren(), 'Checks and refusals create nothing.');
        self::assertCount(0, $created);

        $leaf = $this->manager()->findOrCreateByPath($actor, $path);

        self::assertCount(2, $created);
        self::assertInstanceOf(Tag::class, $leaf);
        $leaf = $this->reload($leaf);
        $middle = $leaf->getParent();
        self::assertInstanceOf(Tag::class, $middle);
        self::assertSame($this->prefix.'-path-b', $leaf->getTagName());
        self::assertSame(1.0, $leaf->getPosition());
        self::assertSame($this->prefix.'-path-a', $middle->getTagName());
        self::assertSame(4.0, $middle->getPosition(), 'Created after the last child.');
        self::assertSame($parent->getId(), $middle->getParent()?->getId());
        $translation = $leaf->getTranslatedTagsByTranslation($this->defaultTranslation())->first();
        self::assertInstanceOf(TagTranslation::class, $translation);
        self::assertSame($this->prefix.' Path B', $translation->getName());
    }

    public function testBackofficeCreatesTagPathAndRefusesInvalidOnes(): void
    {
        $parent = $this->createTag('bo-path');
        $this->login(self::ROLES);
        $token = $this->ajaxToken();

        $this->client->jsonRequest('POST', '/rz-admin/ajax/tag/create', [
            'csrfToken' => $token,
            'tagName' => $parent->getTagName().'/'.$this->prefix.' Same/'.$this->prefix.'-same',
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertCount(0, $this->reload($parent)->getChildren());

        $this->client->jsonRequest('POST', '/rz-admin/ajax/tag/create', [
            'csrfToken' => $token,
            'tagName' => $parent->getTagName().'/'.$this->prefix.' Bo Leaf',
        ]);
        self::assertResponseStatusCodeSame(201);
        $children = $this->reload($parent)->getChildren()->toArray();
        self::assertCount(1, $children);
        self::assertSame($this->prefix.'-bo-leaf', $children[0]->getTagName());
    }

    public function testTranslationIsCreatedOnSaveOnlyAndTagNameFollowsTheDefaultOne(): void
    {
        $tag = $this->createTag('translated');
        $other = $this->createTag('translated-other');
        $french = $this->french();
        $actor = $this->actor(self::ROLES);
        $updated = self::collectEvents(TagUpdatedEvent::class);

        $result = $this->manager()->checkTranslation($actor, $tag, $french, new TagTranslationInput('Étiquette'));
        self::assertTrue($result->isValid());
        self::assertArrayHasKey(sprintf('tags/%s/translations/fr/name', $tag->getId()), $result->changes);
        self::assertNull($this->translations()->findOneByTagAndTranslation($tag, $french), 'check() creates nothing.');

        $this->manager()->updateTranslation($actor, $tag, $french, new TagTranslationInput('Étiquette', 'Une description'));
        self::assertCount(1, $updated);
        $created = $this->translations()->findOneByTagAndTranslation($tag, $french);
        self::assertInstanceOf(TagTranslation::class, $created);
        self::assertSame('Une description', $created->getDescription());
        self::assertSame($this->prefix.'-translated', $this->reload($tag)->getTagName(), 'Only the default translation renames the tag.');

        $default = $this->defaultTranslation();
        $tag = $this->reload($tag);
        $this->manager()->updateTranslation($actor, $tag, $default, new TagTranslationInput($other->getTagName()));
        self::assertSame($this->prefix.'-translated', $this->reload($tag)->getTagName(), 'A used tag name is not followed.');

        $tag = $this->reload($tag);
        $result = $this->manager()->checkTranslation($actor, $tag, $default, new TagTranslationInput($this->prefix.' Followed'));
        self::assertSame(['from' => $this->prefix.'-translated', 'to' => $this->prefix.'-followed'], $result->changes[sprintf('tags/%s/tagName', $tag->getId())]);
        $this->manager()->updateTranslation($actor, $tag, $default, new TagTranslationInput($this->prefix.' Followed'));
        self::assertSame($this->prefix.'-followed', $this->reload($tag)->getTagName());

        $tag = $this->reload($tag);
        $tag->setLocked(true);
        $this->em()->flush();
        $this->manager()->updateTranslation($actor, $tag, $default, new TagTranslationInput($this->prefix.' Locked'));
        self::assertSame($this->prefix.'-followed', $this->reload($tag)->getTagName(), 'A locked tag keeps its name.');

        foreach (['', str_repeat('a', 251)] as $name) {
            self::assertFalse($this->manager()->checkTranslation($actor, $this->reload($tag), $default, new TagTranslationInput($name))->isValid());
        }
        try {
            $this->manager()->updateTranslation($this->actor(self::ROLES, readOnly: true), $this->reload($tag), $default, new TagTranslationInput('Read only'));
            self::fail('A read-only actor must not translate a tag.');
        } catch (ReadOnlyActorException) {
        }
        try {
            $this->manager()->checkTranslation($this->actor(['ROLE_BACKEND_USER']), $this->reload($tag), $default, new TagTranslationInput('Denied'));
            self::fail('An actor without the tags role must not translate a tag.');
        } catch (AccessDeniedException) {
        }
    }

    public function testAddedDocumentsMustBeAttachableAndKeepTheirOrder(): void
    {
        $tag = $this->createTag('documents');
        $kept = $this->createDocument('kept');
        $added = $this->createDocument('added');
        $default = $this->defaultTranslation();
        $this->manager()->updateTranslation($this->actor(self::DOCUMENT_ROLES), $tag, $default, new TagTranslationInput('Documents', documents: [$kept]));

        $tag = $this->reload($tag);
        [$kept, $added] = [$this->em()->find(Document::class, $kept->getId()), $this->em()->find(Document::class, $added->getId())];
        self::assertInstanceOf(Document::class, $kept);
        self::assertInstanceOf(Document::class, $added);
        $tagsOnly = $this->actor(self::ROLES);
        // A document already linked is kept without any vote, but a new one must be attachable.
        self::assertTrue($this->manager()->checkTranslation($tagsOnly, $tag, $default, new TagTranslationInput('Kept', documents: [$kept]))->isValid());
        try {
            $this->manager()->checkTranslation($tagsOnly, $tag, $default, new TagTranslationInput('Added', documents: [$added, $kept]));
            self::fail('A document that cannot be attached must be refused.');
        } catch (AccessDeniedException) {
        }

        $result = $this->manager()->checkTranslation($this->actor(self::DOCUMENT_ROLES), $tag, $default, new TagTranslationInput('Documents', documents: [$added, $kept]));
        self::assertSame(
            ['from' => [$kept->getId()], 'to' => [$added->getId(), $kept->getId()]],
            $result->changes[sprintf('tags/%s/translations/%s/documents', $tag->getId(), $default->getLocale())],
        );
        $this->manager()->updateTranslation($this->actor(self::DOCUMENT_ROLES), $tag, $default, new TagTranslationInput('Documents', documents: [$added, $kept]));
        $translation = $this->translations()->findOneByTagAndTranslation($this->reload($tag), $default);
        self::assertSame([$added->getId(), $kept->getId()], array_map(fn (Document $d) => $d->getId(), $translation?->getDocuments() ?? []));

        $tag = $this->reload($tag);
        $this->manager()->updateTranslation($tagsOnly, $tag, $default, new TagTranslationInput('Documents', documents: []));
        self::assertSame([], $this->translations()->findOneByTagAndTranslation($this->reload($tag), $default)?->getDocuments());
    }

    public function testVersionsArePreviewedWithoutChangeAndRestoredAsANewVersion(): void
    {
        $tag = $this->createTag('versions');
        $default = $this->defaultTranslation();
        $actor = $this->actor([...self::ROLES, 'ROLE_ACCESS_VERSIONS']);
        foreach (['First name', 'Second name'] as $name) {
            $this->manager()->updateTranslation($actor, $this->reload($tag), $default, new TagTranslationInput($name, 'Description of '.$name));
        }
        $translation = $this->translations()->findOneByTagAndTranslation($this->reload($tag), $default);
        self::assertInstanceOf(TagTranslation::class, $translation);
        $versions = \count(static::getContainer()->get(UserLogEntryRepository::class)->getLogEntries($translation));

        $input = $this->reverter()->versionInput($actor, $translation, $versions - 1);
        self::assertSame('First name', $input?->name);
        self::assertSame('Description of First name', $input?->description);
        self::assertSame('Second name', $translation->getName());
        self::assertNull($this->reverter()->versionInput($actor, $translation, 999));
        self::assertFalse($this->reverter()->check($actor, $translation, 999)->isValid());
        try {
            $this->reverter()->check($this->actor(self::ROLES), $translation, 1);
            self::fail('Reverting must require ROLE_ACCESS_VERSIONS.');
        } catch (AccessDeniedException) {
        }

        $this->reverter()->revert($actor, $translation, $versions - 1);
        $translation = $this->translations()->findOneByTagAndTranslation($this->reload($tag), $default);
        self::assertInstanceOf(TagTranslation::class, $translation);
        self::assertSame('First name', $translation->getName());
        self::assertCount($versions + 1, static::getContainer()->get(UserLogEntryRepository::class)->getLogEntries($translation));
    }

    public function testBackofficeSavesTranslationAnswersJsonAndRevertsVersion(): void
    {
        $tag = $this->createTag('bo-translation');
        $document = $this->createDocument('bo');
        $this->manager()->updateTranslation($this->actor(self::DOCUMENT_ROLES), $tag, $this->defaultTranslation(), new TagTranslationInput('Initial', documents: [$document]));
        $french = $this->french();
        $this->login([...self::ROLES, 'ROLE_ACCESS_VERSIONS']);
        // Requests share the test entity manager: start from fresh entities.
        $tag = $this->reload($tag);

        $frenchUri = sprintf('/rz-admin/tags/edit/%d/translation/%d', $tag->getId(), $french->getId());
        $crawler = $this->client->request('GET', $frenchUri);
        self::assertResponseIsSuccessful();
        self::assertNull($this->translations()->findOneByTagAndTranslation($this->reload($tag), $french), 'Displaying a missing translation creates nothing.');
        $this->client->submit($crawler->filter('#edit-tag-form')->form(['tag_translation[name]' => 'Initiale']));
        self::assertResponseRedirects($frenchUri);
        self::assertSame('Initiale', $this->translations()->findOneByTagAndTranslation($this->reload($tag), $french)?->getName());

        $uri = sprintf('/rz-admin/tags/edit/%d/translation/%d', $tag->getId(), $this->defaultTranslation()->getId());
        $crawler = $this->client->request('GET', $uri);
        $token = $crawler->filter('input[name="tag_translation[_token]"]')->attr('value');
        $this->client->request('POST', $uri, ['tag_translation' => ['name' => '', '_token' => $token]], server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(422);

        $crawler = $this->client->request('GET', $uri);
        // The documents drawer is rendered by the browser from its initial items, which it posts back.
        self::assertSame([$document->getId()], json_decode((string) $crawler->filter('[data-initial-items]')->attr('data-initial-items'), true));
        $form = $crawler->filter('#edit-tag-form')->form(['tag_translation[name]' => 'Renamed']);
        $values = $form->getPhpValues();
        $values['tag_translation']['tagTranslationDocuments'] = [(string) $document->getId()];
        $this->client->request('POST', $form->getUri(), $values);
        self::assertResponseRedirects($uri);
        $translation = $this->translations()->findOneByTagAndTranslation($this->reload($tag), $this->defaultTranslation());
        self::assertInstanceOf(TagTranslation::class, $translation);
        self::assertSame('Renamed', $translation->getName());
        self::assertSame([$document->getId()], array_map(fn (Document $d) => $d->getId(), $translation->getDocuments()), 'Saving the form keeps the documents.');

        $versions = static::getContainer()->get(UserLogEntryRepository::class)->getLogEntries($translation);
        $previous = $versions[1]->getVersion();
        $crawler = $this->client->request('GET', $uri.'?version='.$previous);
        self::assertResponseIsSuccessful();
        self::assertSame('Renamed', $this->translations()->findOneByTagAndTranslation($this->reload($tag), $this->defaultTranslation())?->getName(), 'Previewing a version changes nothing.');
        $this->client->submit($crawler->filter('#revert-node-source-form')->form());
        self::assertResponseRedirects($uri);
        self::assertSame('Initial', $this->translations()->findOneByTagAndTranslation($this->reload($tag), $this->defaultTranslation())?->getName());
    }

    private function createTag(string $name, ?Tag $parent = null, float $position = 1.0): Tag
    {
        $tag = new Tag();
        $tag->setTagName($this->prefix.'-'.$name);
        $tag->setParent($parent);
        $tag->setPosition($position);
        $this->em()->persist($tag);
        $translation = new TagTranslation($tag, $this->defaultTranslation());
        $translation->setName($tag->getTagName());
        $this->em()->persist($translation);
        $this->em()->flush();

        return $tag;
    }

    private function createDocument(string $suffix): Document
    {
        $document = new Document();
        $document->setFolder(DocumentFolderGenerator::generateFolderName());
        $document->setFilename($this->prefix.'-'.$suffix.'.txt');
        $document->setMimeType('text/plain');
        $this->em()->persist($document);
        $this->em()->flush();
        $this->created[] = [Document::class, (int) $document->getId()];

        return $document;
    }

    private function french(): Translation
    {
        $french = $this->em()->getRepository(Translation::class)->findOneByLocale('fr');
        self::assertInstanceOf(Translation::class, $french);

        return $french;
    }

    private function translations(): TagTranslationRepository
    {
        return static::getContainer()->get(TagTranslationRepository::class);
    }

    private function reverter(): TagTranslationVersionReverter
    {
        return static::getContainer()->get(TagTranslationVersionReverter::class);
    }

    private function createNode(): Node
    {
        $container = static::getContainer();
        $nodeType = $container->get(NodeTypes::class)->get('Page');
        self::assertNotNull($nodeType);
        $source = $container->get(UniqueNodeGenerator::class)->generate(nodeType: $nodeType, translation: $this->defaultTranslation());
        $source->getNode()->setNodeName($this->prefix.'-'.uniqid());
        $this->em()->flush();
        $this->created[] = [Node::class, (int) $source->getNode()->getId()];

        return $source->getNode();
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

    private function defaultTranslation(): Translation
    {
        $translation = $this->em()->getRepository(Translation::class)->findDefault();
        self::assertInstanceOf(Translation::class, $translation);

        return $translation;
    }

    private function reload(Tag $tag): Tag
    {
        $this->em()->clear();
        $reloaded = $this->em()->find(Tag::class, $tag->getId());
        self::assertInstanceOf(Tag::class, $reloaded);

        return $reloaded;
    }

    private function manager(): TagManager
    {
        return static::getContainer()->get(TagManager::class);
    }
}
