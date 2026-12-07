<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Helper\EffectsCollectorTrait;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Document\DocumentFolderLinker;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Folder\FolderManager;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use RZ\Roadiz\Documents\DocumentFolderGenerator;
use RZ\Roadiz\Documents\Events\DocumentInFolderEvent;
use RZ\Roadiz\Documents\Events\DocumentOutFolderEvent;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * DocumentFolderLinker votes ATTACH on folders and EDIT on documents for an explicit actor, checks without any
 * effect, and dispatches folder events inside the transaction for changed documents only. FolderManager creates
 * the missing folders of a path only for an actor allowed to create them.
 */
final class DocumentFolderLinkerTest extends WebTestCase
{
    use EffectsCollectorTrait;

    private const array ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_DOCUMENTS'];

    private KernelBrowser $client;
    private string $prefix;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->prefix = 'dfl-'.substr(md5(uniqid('', true)), 0, 10);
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

        parent::tearDown();
    }

    public function testCheckHasNoEffect(): void
    {
        $document = $this->createDocument();
        $folder = $this->createFolder('check');
        $in = self::collectEvents(DocumentInFolderEvent::class);

        $result = $this->linker()->checkLink($this->actor(self::ROLES, readOnly: true), [$document], [$folder]);

        self::assertSame([
            sprintf('documents/%s/folders', $document->getId()) => ['from' => [], 'to' => [$folder->getId()]],
        ], $result->changes);
        self::assertCount(0, $in);
        self::assertCount(0, $this->reload($document)->getFolders());
    }

    public function testReadOnlyAndUngrantedActorsAreRefused(): void
    {
        $document = $this->createDocument();
        $folder = $this->createFolder('refused');
        try {
            $this->linker()->link($this->actor(self::ROLES, readOnly: true), [$document], [$folder]);
            self::fail('A read-only actor must not link documents.');
        } catch (ReadOnlyActorException) {
        }
        try {
            $this->linker()->checkLink($this->actor(['ROLE_BACKEND_USER']), [$document], [$folder]);
            self::fail('The link must be denied.');
        } catch (AccessDeniedException) {
        }
        self::assertCount(0, $this->reload($document)->getFolders());
    }

    public function testEventsAreDispatchedInsideTransactionForChangedDocumentsOnly(): void
    {
        $linked = $this->createDocument();
        $unchanged = $this->createDocument();
        $folder = $this->createFolder('events');
        $this->linker()->link(Actor::system(), [$unchanged], [$folder]);
        $connection = $this->em()->getConnection();
        $seen = [];
        static::getContainer()->get('event_dispatcher')->addListener(
            DocumentInFolderEvent::class,
            function (DocumentInFolderEvent $event) use ($connection, &$seen): void {
                $seen[] = [
                    $connection->isTransactionActive(),
                    (int) $connection->fetchOne('SELECT COUNT(*) FROM documents_folders WHERE document_id = ?', [$event->getDocument()->getId()]),
                ];
            }
        );

        $this->linker()->link($this->actor(self::ROLES), [$linked, $unchanged], [$folder]);
        self::assertSame([[true, 1]], $seen);

        $out = self::collectEvents(DocumentOutFolderEvent::class);
        $this->linker()->unlink($this->actor(self::ROLES), [$linked, $unchanged], [$folder]);
        self::assertCount(2, $out);
        self::assertCount(0, $this->reload($linked)->getFolders());
    }

    public function testSetFoldersAddsAndRemoves(): void
    {
        $document = $this->createDocument();
        $kept = $this->createFolder('kept');
        $removed = $this->createFolder('removed');
        $added = $this->createFolder('added');
        $this->linker()->link(Actor::system(), [$document], [$kept, $removed]);
        $in = self::collectEvents(DocumentInFolderEvent::class);
        $out = self::collectEvents(DocumentOutFolderEvent::class);

        $this->linker()->setFolders($this->actor(self::ROLES), $document, [$kept, $added]);

        self::assertCount(1, $in);
        self::assertCount(1, $out);
        $ids = array_map(fn (Folder $folder) => $folder->getId(), $this->reload($document)->getFolders()->toArray());
        sort($ids);
        self::assertSame([$kept->getId(), $added->getId()], $ids);
    }

    public function testFindOrCreateByPathCreatesMissingFoldersForGrantedActorsOnly(): void
    {
        $parent = $this->createFolder('path');
        $path = $parent->getFolderName().'/'.$this->prefix.'-sub/'.$this->prefix.'-leaf';

        try {
            $this->folders()->checkFindOrCreateByPath($this->actor(['ROLE_BACKEND_USER']), $path);
            self::fail('Creating folders must be denied.');
        } catch (AccessDeniedException) {
        }
        $check = $this->folders()->checkFindOrCreateByPath($this->actor(self::ROLES, readOnly: true), $path);
        self::assertSame([$this->prefix.'-sub', $this->prefix.'-leaf'], array_column($check->changes, 'to'));
        self::assertNull($this->em()->getRepository(Folder::class)->findOneBy(['folderName' => $this->prefix.'-sub']));

        $leaf = $this->folders()->findOrCreateByPath($this->actor(self::ROLES), $path);
        self::assertNotNull($leaf);
        self::assertSame($this->prefix.'-leaf', $leaf->getFolderName());
        self::assertSame($parent->getId(), $leaf->getParent()?->getParent()?->getId());
        self::assertSame($leaf, $this->folders()->findOrCreateByPath($this->actor(['ROLE_BACKEND_USER'], readOnly: true), $path), 'Finding needs no right.');
    }

    public function testBackofficeLinksAndUnlinksSelectedDocuments(): void
    {
        $document = $this->createDocument();
        $folder = $this->createFolder('bo');
        $this->login(self::ROLES);

        $this->submitFolderForm('submitFolder', $document, $folder->getFolderName().','.$this->prefix.'-bo-new');
        $names = array_map(fn (Folder $f) => $f->getFolderName(), $this->reload($document)->getFolders()->toArray());
        sort($names);
        self::assertSame([$folder->getFolderName(), $this->prefix.'-bo-new'], $names);
        $new = $this->em()->getRepository(Folder::class)->findOneBy(['folderName' => $this->prefix.'-bo-new']);
        self::assertInstanceOf(Folder::class, $new);
        $this->created[] = [Folder::class, (int) $new->getId()];

        $this->submitFolderForm('submitUnfolder', $document, $folder->getFolderName());
        $names = array_map(fn (Folder $f) => $f->getFolderName(), $this->reload($document)->getFolders()->toArray());
        self::assertSame([$this->prefix.'-bo-new'], $names);
    }

    private function submitFolderForm(string $button, Document $document, string $folderPaths): void
    {
        $crawler = $this->client->request('GET', '/rz-admin/documents');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter(sprintf('form[name="folderForm"] [name="folderForm[%s]"]', $button))->form();
        $form['folderForm[documentsId]'] = (string) json_encode([(string) $document->getId()]);
        $form['folderForm[folderPaths]'] = $folderPaths;
        $this->client->submit($form);
        self::assertResponseRedirects();
    }

    private function createDocument(): Document
    {
        $document = new Document();
        $document->setFolder(DocumentFolderGenerator::generateFolderName());
        $document->setFilename($this->prefix.'.txt');
        $document->setMimeType('text/plain');
        $this->em()->persist($document);
        $this->em()->flush();
        $this->created[] = [Document::class, (int) $document->getId()];

        return $document;
    }

    private function createFolder(string $name): Folder
    {
        $folder = new Folder();
        $folder->setFolderName($this->prefix.'-'.$name);
        $this->em()->persist($folder);
        $this->em()->flush();
        $this->created[] = [Folder::class, (int) $folder->getId()];

        return $folder;
    }

    /**
     * @param list<string> $roles
     */
    private function actor(array $roles, bool $readOnly = false): Actor
    {
        $user = new User();
        $user->setUsername($this->prefix.'-'.uniqid().'@test.test');
        $user->setUserRoles($roles);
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
        $this->created[] = [User::class, (int) $user->getId()];
        $this->client->loginUser($user, 'main');
    }

    private function reload(Document $document): Document
    {
        $this->em()->clear();
        $reloaded = $this->em()->find(Document::class, $document->getId());
        self::assertInstanceOf(Document::class, $reloaded);

        return $reloaded;
    }

    private function linker(): DocumentFolderLinker
    {
        return static::getContainer()->get(DocumentFolderLinker::class);
    }

    private function folders(): FolderManager
    {
        return static::getContainer()->get(FolderManager::class);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
