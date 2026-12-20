<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Helper\EffectsCollectorTrait;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use League\Flysystem\FilesystemOperator;
use Psr\Log\NullLogger;
use RZ\Roadiz\CoreBundle\Document\DocumentDeleter;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Attribute;
use RZ\Roadiz\CoreBundle\Entity\AttributeDocuments;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodesSourcesDocuments;
use RZ\Roadiz\CoreBundle\Entity\Setting;
use RZ\Roadiz\CoreBundle\Entity\TagTranslation;
use RZ\Roadiz\CoreBundle\Entity\TagTranslationDocuments;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\CoreBundle\Reference\CoreEntityReferenceProvider;
use RZ\Roadiz\CoreBundle\Reference\EntityReferenceProviderInterface;
use RZ\Roadiz\CoreBundle\Reference\EntityReferenceQueries;
use RZ\Roadiz\CoreBundle\Reference\EntityReferences;
use RZ\Roadiz\CoreBundle\Repository\DocumentRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use RZ\Roadiz\Documents\DocumentFolderGenerator;
use RZ\Roadiz\Documents\Events\DocumentDeletedEvent;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * DocumentDeleter votes DELETE on each document and its raw document for an explicit actor, warns about documents
 * still used, dispatches DocumentDeletedEvent for each document before the flush, bulk included, and deletes files
 * only once the deletion is committed.
 */
final class DocumentDeleterTest extends WebTestCase
{
    use EffectsCollectorTrait;

    private const array ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_DOCUMENTS', 'ROLE_ACCESS_DOCUMENTS_DELETE'];

    private KernelBrowser $client;
    private string $prefix;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->prefix = 'dd-'.substr(md5(uniqid('', true)), 0, 10);
    }

    #[\Override]
    protected function tearDown(): void
    {
        if (!$this->em()->isOpen()) {
            static::getContainer()->get('doctrine')->resetManager();
        }
        $em = $this->em();
        $em->clear();
        // A failed deletion may leave a re-inserted copy behind (stored filenames are slugified).
        $em->getConnection()->executeStatement('DELETE FROM documents WHERE filename LIKE ?', [str_replace('-', '_', $this->prefix).'%']);
        foreach (array_reverse($this->created) as [$class, $id]) {
            $entity = $em->find($class, $id);
            if ($entity instanceof Document) {
                $entity->setRawDocument(null);
            }
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }

        parent::tearDown();
    }

    public function testDeleteRemovesTheRawDocumentAndDispatchesBeforeFlush(): void
    {
        $raw = $this->createDocument('raw');
        $document = $this->createDocument();
        $document->setRawDocument($raw);
        $this->em()->flush();
        $paths = [(string) $document->getMountPath(), (string) $raw->getMountPath()];
        $ids = [$document->getId(), $raw->getId()];
        $connection = $this->em()->getConnection();
        $seen = [];
        static::getContainer()->get('event_dispatcher')->addListener(
            DocumentDeletedEvent::class,
            function (DocumentDeletedEvent $event) use ($connection, &$seen): void {
                $seen[] = [$connection->isTransactionActive(), $event->getDocument()->getId()];
            }
        );

        $this->deleter()->delete($this->actor(self::ROLES), $document);

        self::assertSame([[true, $ids[0]], [true, $ids[1]]], $seen);
        $this->em()->clear();
        foreach ($ids as $id) {
            self::assertNull($this->em()->find(Document::class, $id));
        }
        foreach ($paths as $path) {
            self::assertFalse($this->storage()->fileExists($path));
        }
    }

    public function testCheckHasNoEffectAndWarnsAboutUsedDocuments(): void
    {
        $document = $this->createDocument();
        $setting = new Setting();
        $setting->setName($this->prefix);
        $setting->setType(FieldType::DOCUMENTS_T);
        $setting->setValue((string) $document->getId());
        $this->em()->persist($setting);
        $this->em()->flush();
        $this->created[] = [Setting::class, (int) $setting->getId()];
        $deleted = self::collectEvents(DocumentDeletedEvent::class);

        $result = $this->deleter()->check($this->actor(self::ROLES, readOnly: true), $document);

        self::assertCount(1, $result->warnings);
        self::assertSame([sprintf('documents/%s', $document->getId()) => ['from' => $document->getId(), 'to' => null]], $result->changes);
        self::assertCount(0, $deleted);
        self::assertNotNull($this->em()->find(Document::class, $document->getId()));
    }

    public function testCheckManyWarnsOnlyAboutUsedDocuments(): void
    {
        $unused = $this->createDocument('-unused');
        [$id, $filename] = $this->createUsedDocument();
        $used = $this->em()->find(Document::class, $id);
        $unused = $this->em()->find(Document::class, $unused->getId());
        self::assertInstanceOf(Document::class, $used);
        self::assertInstanceOf(Document::class, $unused);

        $result = $this->deleter()->checkMany(Actor::system(), [$unused, $used]);

        self::assertCount(1, $result->warnings);
        self::assertStringContainsString($filename, $result->warnings[0]);
    }

    /**
     * References declared by bundles and projects (EntityReferenceProviderInterface) make a document used.
     */
    public function testDeclaredReferenceIsAWarning(): void
    {
        $document = $this->createDocument();
        // A third-party declaration: here, filing in a folder uses the document.
        $folder = (new Folder())->setFolderName($this->prefix);
        $folder->addDocument($document);
        $this->em()->persist($folder);
        $this->em()->flush();
        $container = static::getContainer();
        $registry = $container->get(ManagerRegistry::class);
        $references = new EntityReferences([new CoreEntityReferenceProvider(), new class implements EntityReferenceProviderInterface {
            #[\Override]
            public function getEntityReferences(): iterable
            {
                return [Folder::class => 'documents'];
            }
        }], $registry);
        $deleter = new DocumentDeleter(
            new DocumentRepository($registry, $container->get(EventDispatcherInterface::class), new EntityReferenceQueries($references, $registry)),
            $registry,
            $container->get(ActorAuthorizationChecker::class),
            $this->runner(),
            $container->get(EventDispatcherInterface::class),
            $container->get(TranslatorInterface::class),
            new NullLogger(),
        );

        try {
            self::assertCount(0, $this->deleter()->check(Actor::system(), $document)->warnings);
            self::assertCount(1, $deleter->check(Actor::system(), $document)->warnings);
        } finally {
            // Before tearDown() deletes the documents with SQL: the folder link would block it.
            $this->em()->remove($folder);
            $this->em()->flush();
        }
    }

    public function testReadOnlyAndUngrantedActorsAreRefused(): void
    {
        $document = $this->createDocument();
        try {
            $this->deleter()->delete($this->actor(self::ROLES, readOnly: true), $document);
            self::fail('A read-only actor must not delete a document.');
        } catch (ReadOnlyActorException) {
            $this->addToAssertionCount(1);
        }
        try {
            $this->deleter()->check($this->actor(['ROLE_BACKEND_USER', 'ROLE_ACCESS_DOCUMENTS']), $document);
            self::fail('The deletion must be denied.');
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
        }
    }

    public function testBulkDeletionDispatchesOneEventPerDocument(): void
    {
        $documents = [$this->createDocument('a'), $this->createDocument('b')];
        $deleted = self::collectEvents(DocumentDeletedEvent::class);

        $this->deleter()->deleteMany(Actor::system(), $documents);

        self::assertCount(2, $deleted);
    }

    public function testRolledBackDeletionKeepsDocumentsAndFiles(): void
    {
        $document = $this->createDocument();
        $path = (string) $document->getMountPath();
        try {
            $this->runner()->run(function () use ($document): void {
                $this->deleter()->delete(Actor::system(), $document);
                throw new \RuntimeException('Operation failed after the deletion');
            });
            self::fail('The run must fail.');
        } catch (\RuntimeException) {
        }
        static::getContainer()->get('doctrine')->resetManager();

        self::assertTrue($this->storage()->fileExists($path));
        self::assertNotNull($this->em()->find(Document::class, $this->created[0][1]));
    }

    public function testBackofficeBulkDeletion(): void
    {
        $documents = [$this->createDocument('bo-a'), $this->createDocument('bo-b')];
        $ids = array_map(fn (Document $document) => (int) $document->getId(), $documents);
        $this->login(self::ROLES);

        $crawler = $this->client->request('GET', '/rz-admin/documents/bulk-delete?'.http_build_query(['documents' => json_encode($ids)]));
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form[name="form"]')->form());

        self::assertResponseRedirects();
        $this->em()->clear();
        foreach ($ids as $id) {
            self::assertNull($this->em()->find(Document::class, $id));
        }
    }

    /**
     * A document used by a node-source, a tag and an attribute: checking its usage loads the links, which must not
     * re-insert the document when a later flush runs in the same request.
     */
    public function testDeletingAUsedDocumentDoesNotReinsertIt(): void
    {
        [$id, $filename] = $this->createUsedDocument();
        $document = $this->em()->find(Document::class, $id);
        self::assertInstanceOf(Document::class, $document);

        $this->deleter()->delete(Actor::system(), $document);

        $this->assertNoDocumentLeft($id, $filename);
    }

    public function testBackofficeDeletionOfAUsedDocumentDoesNotReinsertIt(): void
    {
        [$id, $filename] = $this->createUsedDocument();
        $this->login(self::ROLES);

        $crawler = $this->client->request('GET', '/rz-admin/documents/delete/'.$id);
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('#main-content form')->form());

        self::assertResponseRedirects();
        $this->assertNoDocumentLeft($id, $filename);
    }

    /**
     * A loaded thumbnail of a deleted document must lose its original, as the foreign key does, so that a later flush
     * in the same request does not find the deleted document through it.
     */
    public function testDeletingADocumentKeepsItsLoadedThumbnailsWithoutOriginal(): void
    {
        $document = $this->createDocument('-original');
        $thumbnail = $this->createDocument('-thumbnail');
        $thumbnail->setOriginal($document);
        $this->em()->flush();
        [$id, $filename, $thumbnailId] = [(int) $document->getId(), (string) $document->getFilename(), (int) $thumbnail->getId()];
        $this->em()->clear();
        $document = $this->em()->find(Document::class, $id);
        self::assertInstanceOf(Document::class, $document);
        $loadedThumbnail = $document->getThumbnails()->first();
        self::assertInstanceOf(Document::class, $loadedThumbnail);

        // A later change in the same transaction makes the flush check every association.
        $this->runner()->run(function () use ($document, $loadedThumbnail): void {
            $this->deleter()->delete(Actor::system(), $document);
            $loadedThumbnail->setEmbedId($this->prefix);
        });

        $this->assertNoDocumentLeft($id, $filename);
        $this->em()->clear();
        $thumbnail = $this->em()->find(Document::class, $thumbnailId);
        self::assertInstanceOf(Document::class, $thumbnail);
        self::assertNull($thumbnail->getOriginal());
    }

    /**
     * @return array{int, string} the document id and stored filename
     */
    private function createUsedDocument(): array
    {
        $document = $this->createDocument('-used');
        $sourceId = $this->em()->getConnection()->fetchOne('SELECT id FROM nodes_sources ORDER BY id LIMIT 1');
        self::assertNotFalse($sourceId, 'Load fixtures first.');
        $source = $this->em()->find(NodesSources::class, (int) $sourceId);
        self::assertInstanceOf(NodesSources::class, $source);
        $this->em()->persist((new NodesSourcesDocuments($source, $document))->setFieldName('images')->setPosition(99));
        $tagTranslation = $this->em()->find(TagTranslation::class, (int) $this->em()->getConnection()->fetchOne('SELECT id FROM tags_translations ORDER BY id LIMIT 1'));
        self::assertInstanceOf(TagTranslation::class, $tagTranslation, 'Load fixtures first.');
        $this->em()->persist((new TagTranslationDocuments($tagTranslation, $document))->setPosition(99));
        $attribute = (new Attribute())->setCode($this->prefix);
        $this->em()->persist($attribute);
        $this->em()->persist((new AttributeDocuments($attribute, $document))->setPosition(1));
        $this->em()->flush();
        $this->created[] = [Attribute::class, (int) $attribute->getId()];
        $used = [(int) $document->getId(), (string) $document->getFilename()];
        $this->em()->clear();

        return $used;
    }

    private function assertNoDocumentLeft(int $id, string $filename): void
    {
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM documents WHERE id = ? OR filename = ?',
            [$id, $filename]
        ));
        foreach (self::sentMessages() as $message) {
            if (method_exists($message, 'getDocumentId')) {
                self::fail(sprintf('%s was sent for a deleted document.', $message::class));
            }
        }
    }

    private function createDocument(string $suffix = ''): Document
    {
        $document = new Document();
        $document->setFolder(DocumentFolderGenerator::generateFolderName());
        $document->setFilename($this->prefix.$suffix.'.txt');
        $document->setMimeType('text/plain');
        $this->storage()->write((string) $document->getMountPath(), 'content');
        $this->em()->persist($document);
        $this->em()->flush();
        $this->created[] = [Document::class, (int) $document->getId()];

        return $document;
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

    private function deleter(): DocumentDeleter
    {
        return static::getContainer()->get(DocumentDeleter::class);
    }

    private function runner(): TransactionRunner
    {
        return static::getContainer()->get(TransactionRunner::class);
    }

    private function storage(): FilesystemOperator
    {
        return static::getContainer()->get('documents.storage');
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
