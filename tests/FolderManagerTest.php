<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Helper\ActorTrait;
use App\Tests\Helper\DoctrineTrait;
use App\Tests\Helper\EffectsCollectorTrait;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Event\Folder\FolderCreatedEvent;
use RZ\Roadiz\CoreBundle\Event\Folder\FolderDeletedEvent;
use RZ\Roadiz\CoreBundle\Event\Folder\FolderUpdatedEvent;
use RZ\Roadiz\CoreBundle\Folder\FolderInput;
use RZ\Roadiz\CoreBundle\Folder\FolderManager;
use RZ\Roadiz\CoreBundle\Folder\FolderTranslationInput;
use RZ\Roadiz\CoreBundle\Model\LeafMoveInput;
use RZ\Roadiz\CoreBundle\Repository\FolderTranslationRepository;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * FolderManager votes FolderVoter for an explicit actor, checks without any effect, refuses duplicate names,
 * cycles and locked descendants, and dispatches its events inside the transaction.
 */
final class FolderManagerTest extends WebTestCase
{
    use ActorTrait;
    use DoctrineTrait;
    use EffectsCollectorTrait;

    private const array ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_DOCUMENTS'];
    private const array DELETE_ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_DOCUMENTS', 'ROLE_ACCESS_DOCUMENTS_DELETE'];

    private KernelBrowser $client;
    private string $prefix;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->prefix = 'fm-'.substr(md5(uniqid('', true)), 0, 10);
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
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }

        parent::tearDown();
    }

    public function testCreateAddsDefaultTranslationAndDispatchesAfterFlush(): void
    {
        $parent = $this->createFolder('parent');
        $connection = $this->em()->getConnection();
        $seen = [];
        static::getContainer()->get('event_dispatcher')->addListener(
            FolderCreatedEvent::class,
            function (FolderCreatedEvent $event) use ($connection, &$seen): void {
                $seen[] = [$connection->isTransactionActive(), null !== $event->getFolder()->getId()];
            }
        );

        $folder = $this->manager()->create($this->actor(self::ROLES), new FolderInput($this->prefix.' New'), $parent);
        $this->created[] = [Folder::class, (int) $folder->getId()];

        self::assertSame([[true, true]], $seen);
        self::assertSame($this->prefix.'-new', $folder->getFolderName());
        self::assertSame($parent->getId(), $folder->getParent()?->getId());
        $default = static::getContainer()->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($default);
        self::assertNotNull(static::getContainer()->get(FolderTranslationRepository::class)->findOneByFolderAndTranslation($folder, $default));
    }

    public function testCheckHasNoEffectAndRefusesDuplicateNames(): void
    {
        $existing = $this->createFolder('existing');
        $actor = $this->actor(self::ROLES, readOnly: true);

        $result = $this->manager()->checkCreate($actor, new FolderInput($existing->getFolderName()));
        self::assertFalse($result->isValid());
        self::assertSame('folderName', $result->violations->get(0)->getPropertyPath());

        $result = $this->manager()->checkUpdate($actor, $existing, new FolderInput($existing->getFolderName(), visible: false));
        self::assertTrue($result->isValid(), 'A folder keeps its own name.');
        self::assertSame([
            sprintf('folders/%s/visible', $existing->getId()) => ['from' => true, 'to' => false],
        ], $result->changes);
        self::assertTrue($this->reload($existing)->isVisible());
    }

    public function testValidatesTheStoredSlugNotTheRawName(): void
    {
        $existing = $this->createFolder('Existing Folder');
        $actor = $this->actor(self::ROLES, readOnly: true);

        foreach (['   ', '!!!', str_repeat('œ', 200)] as $name) {
            $result = $this->manager()->checkCreate($actor, new FolderInput($name));
            self::assertFalse($result->isValid(), sprintf('"%s" must be refused.', $name));
            self::assertSame('folderName', $result->violations->get(0)->getPropertyPath());
        }

        // Same slug, different raw input.
        $result = $this->manager()->checkCreate($actor, new FolderInput(strtoupper(str_replace('-', ' ', $existing->getFolderName()))));
        self::assertFalse($result->isValid(), 'A name with the same slug is a duplicate.');
    }

    public function testReadOnlyAndUngrantedActorsAreRefused(): void
    {
        $folder = $this->createFolder('refused');
        try {
            $this->manager()->update($this->actor(self::ROLES, readOnly: true), $folder, new FolderInput($folder->getFolderName(), visible: false));
            self::fail('A read-only actor must not edit a folder.');
        } catch (ReadOnlyActorException) {
        }
        foreach ([
            'create at root' => fn (Actor $actor) => $this->manager()->checkCreate($actor, new FolderInput($this->prefix.'-root')),
            'edit' => fn (Actor $actor) => $this->manager()->checkUpdate($actor, $folder, new FolderInput($this->prefix.'-x')),
            'delete' => fn (Actor $actor) => $this->manager()->checkDelete($actor, $folder),
        ] as $label => $check) {
            try {
                $check($this->actor(['ROLE_BACKEND_USER']));
                self::fail($label.': must be denied.');
            } catch (AccessDeniedException) {
            }
        }
        self::assertTrue($this->reload($folder)->isVisible());
    }

    public function testDefaultTranslationLabelRenamesUnlockedFolder(): void
    {
        $folder = $this->createFolder('label');
        $default = static::getContainer()->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($default);
        $updated = self::collectEvents(FolderUpdatedEvent::class);

        $this->manager()->updateTranslation($this->actor(self::ROLES), $folder, $default, new FolderTranslationInput($this->prefix.' Renamed'));

        self::assertCount(1, $updated);
        self::assertSame($this->prefix.'-renamed', $this->reload($folder)->getFolderName());

        // Saved again unchanged: nothing is written nor dispatched.
        $this->manager()->updateTranslation($this->actor(self::ROLES), $folder, $default, new FolderTranslationInput($this->prefix.' Renamed'));
        self::assertCount(1, $updated);
    }

    public function testCheckMoveListsParentAndPositionChanges(): void
    {
        $target = $this->createFolder('target');
        $folder = $this->createFolder('moved');
        $actor = $this->actor(self::ROLES);

        self::assertSame([
            sprintf('folders/%s/parent', $folder->getId()) => ['from' => null, 'to' => $target->getId()],
            sprintf('folders/%s/position', $folder->getId()) => ['from' => $folder->getPosition(), 'to' => 42.0],
        ], $this->manager()->checkMove($actor, $folder, new LeafMoveInput($target, 42.0))->changes);
        self::assertSame([], $this->manager()->checkMove($actor, $folder, new LeafMoveInput())->changes);
    }

    public function testMoveRefusesCyclesAndRenumbersPositions(): void
    {
        $top = $this->createFolder('top');
        $child = $this->createFolder('child', $top);
        $first = $this->createFolder('first', $top);
        $foreign = $this->createFolder('foreign');
        $actor = $this->actor(self::ROLES);

        foreach ([
            'cycle' => [$top, new LeafMoveInput($child)],
            'itself' => [$top, new LeafMoveInput($top)],
            'foreign sibling' => [$child, new LeafMoveInput($top, after: $foreign)],
            'tag as root sibling' => [$foreign, new LeafMoveInput(after: new Tag())],
        ] as $label => [$folder, $input]) {
            self::assertFalse($this->manager()->checkMove($actor, $folder, $input)->isValid(), $label);
            try {
                $this->manager()->move($actor, $folder, $input);
                self::fail($label.': the move must be refused.');
            } catch (ValidationFailedException) {
            }
        }

        $updated = self::collectEvents(FolderUpdatedEvent::class);
        $this->manager()->move($actor, $first, new LeafMoveInput($top, before: $child));
        self::assertCount(1, $updated);
        $children = $this->reload($top)->getChildren()->toArray();
        self::assertSame([$first->getId(), $child->getId()], array_map(fn (Folder $f) => $f->getId(), $children));
        self::assertSame([1.0, 2.0], array_map(fn (Folder $f) => $f->getPosition(), $children));
    }

    public function testDeleteRefusesLockedDescendantsThenDeletesTree(): void
    {
        $top = $this->createFolder('delete');
        $child = $this->createFolder('delete-child', $top);
        $child->setLocked(true);
        $this->em()->flush();
        $actor = $this->actor(self::DELETE_ROLES);

        $result = $this->manager()->checkDelete($actor, $top);
        self::assertFalse($result->isValid());
        self::assertSame('children', $result->violations->get(0)->getPropertyPath());

        $child->setLocked(false);
        $this->em()->flush();
        $ids = [$top->getId(), $child->getId()];
        $deleted = self::collectEvents(FolderDeletedEvent::class);
        $this->manager()->delete($actor, $top);

        self::assertCount(1, $deleted);
        $this->em()->clear();
        foreach ($ids as $id) {
            self::assertNull($this->em()->find(Folder::class, $id));
        }
    }

    public function testBackofficeMovesBeforeNextSiblingAndRefusesCycles(): void
    {
        $top = $this->createFolder('bo-top');
        $child = $this->createFolder('bo-child', $top);
        $moved = $this->createFolder('bo-moved');
        $this->login(self::ROLES);
        $token = $this->ajaxToken();

        $this->client->jsonRequest('POST', '/rz-admin/ajax/folder/position', [
            'csrfToken' => $token,
            'id' => $moved->getId(),
            'newParentId' => $top->getId(),
            'nextId' => $child->getId(),
        ]);
        self::assertResponseStatusCodeSame(206);
        self::assertSame(
            [$moved->getId(), $child->getId()],
            array_map(fn (Folder $f) => $f->getId(), $this->reload($top)->getChildren()->toArray()),
        );

        $this->client->jsonRequest('POST', '/rz-admin/ajax/folder/position', [
            'csrfToken' => $token,
            'id' => $top->getId(),
            'newParentId' => $child->getId(),
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertNull($this->reload($top)->getParent());
    }

    public function testBackofficeFormsCreateAndReportDuplicateNames(): void
    {
        $existing = $this->createFolder('bo-existing');
        $this->login(self::ROLES);

        $crawler = $this->client->request('GET', '/rz-admin/folders/add');
        $this->client->submit($crawler->filter('#add-folder-form')->form(['folder[folderName]' => $existing->getFolderName()]));
        self::assertResponseStatusCodeSame(200);
        self::assertSelectorTextContains('#add-folder-form', 'This value is already used.');

        $crawler = $this->client->request('GET', '/rz-admin/folders/add');
        $this->client->submit($crawler->filter('#add-folder-form')->form(['folder[folderName]' => $this->prefix.'-bo-new']));
        self::assertResponseRedirects();
        $folder = $this->em()->getRepository(Folder::class)->findOneBy(['folderName' => $this->prefix.'-bo-new']);
        self::assertInstanceOf(Folder::class, $folder);
        $this->created[] = [Folder::class, (int) $folder->getId()];
    }

    private function createFolder(string $name, ?Folder $parent = null): Folder
    {
        $folder = new Folder();
        $folder->setFolderName($this->prefix.'-'.$name);
        $folder->setParent($parent);
        $this->em()->persist($folder);
        $this->em()->flush();
        if (null === $parent) {
            $this->created[] = [Folder::class, (int) $folder->getId()];
        }

        return $folder;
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

    private function reload(Folder $folder): Folder
    {
        $this->em()->clear();
        $reloaded = $this->em()->find(Folder::class, $folder->getId());
        self::assertInstanceOf(Folder::class, $reloaded);

        return $reloaded;
    }

    private function manager(): FolderManager
    {
        return static::getContainer()->get(FolderManager::class);
    }
}
