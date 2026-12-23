<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Helper\ActorTrait;
use App\Tests\Helper\DoctrineTrait;
use App\Tests\Helper\EffectsCollectorTrait;
use League\Flysystem\FilesystemOperator;
use RZ\Roadiz\CoreBundle\Document\DocumentFileReplacer;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use RZ\Roadiz\Documents\DocumentFolderGenerator;
use RZ\Roadiz\Documents\Events\DocumentCreatedEvent;
use RZ\Roadiz\Documents\Events\DocumentFileUpdatedEvent;
use RZ\Roadiz\Documents\Events\DocumentUpdatedEvent;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * DocumentFileReplacer votes EDIT and READ for an explicit actor, checks without any effect, stores the new file in
 * a new folder with a detected MIME type, keeps the previous file as an "original_" document on demand, and never
 * loses a file when the transaction rolls back.
 */
final class DocumentFileReplacerTest extends WebTestCase
{
    use ActorTrait;
    use DoctrineTrait;
    use EffectsCollectorTrait;

    private const array ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_DOCUMENTS'];
    // 1x1 transparent PNG
    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    // The sanitizer refuses it.
    private const string UNSAFE_SVG = '<s:svg xmlns:s="http://www.w3.org/2000/svg"><s:script>alert(1)</s:script></s:svg>';

    private KernelBrowser $client;
    private string $prefix;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->prefix = 'dfr-'.substr(md5(uniqid('', true)), 0, 10);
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

    public function testReplaceStoresTheFileInANewFolderAndDispatchesInsideTransaction(): void
    {
        $document = $this->createDocument();
        $oldPath = (string) $document->getMountPath();
        $connection = $this->em()->getConnection();
        $seen = [];
        foreach ([DocumentFileUpdatedEvent::class, DocumentUpdatedEvent::class] as $event) {
            static::getContainer()->get('event_dispatcher')->addListener($event, function () use ($connection, &$seen, $event): void {
                $seen[] = [$event, $connection->isTransactionActive()];
            });
        }

        $this->replacer()->replace($this->actor(self::ROLES), $document, $this->file($this->prefix.'.png', base64_decode(self::PNG), 'text/plain'));

        self::assertSame([[DocumentFileUpdatedEvent::class, true], [DocumentUpdatedEvent::class, true]], $seen);
        self::assertSame('image/png', $document->getMimeType());
        self::assertSame(base64_decode(self::PNG), $this->storage()->read((string) $document->getMountPath()));
        self::assertFalse($this->storage()->fileExists($oldPath), 'Deleted after the commit.');
    }

    public function testReplaceDropsMetadataOfThePreviousFile(): void
    {
        $document = $this->createDocument();
        $document->setImageWidth(800)->setImageHeight(600)->setMediaDuration(12)->setImageAverageColor('#ff0000');
        $this->em()->flush();

        $this->replacer()->replace(Actor::system(), $document, $this->file($this->prefix.'.png', base64_decode(self::PNG)));

        // The raster size is read from the new file: handlers skip a document which already has one.
        self::assertSame([1, 1, 0, null], [$document->getImageWidth(), $document->getImageHeight(), $document->getMediaDuration(), $document->getImageAverageColor()]);

        $this->replacer()->replace(Actor::system(), $document, $this->file($this->prefix.'.csv', 'a,b'));

        self::assertSame([0, 0], [$document->getImageWidth(), $document->getImageHeight()]);
    }

    public function testReplaceHashesTheUploadedSvgBeforeSanitization(): void
    {
        $document = $this->createDocument();
        $svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script><rect width="1" height="1"/></svg>';

        $this->replacer()->replace(Actor::system(), $document, $this->file($this->prefix.'.svg', $svg));

        // As on creation: uploading the same file again finds this document.
        self::assertStringNotContainsString('<script', $this->storage()->read((string) $document->getMountPath()));
        self::assertSame(hash('sha256', $svg), $document->getFileHash());
    }

    public function testCheckHasNoEffectAndActorsAreChecked(): void
    {
        $document = $this->createDocument();
        $file = $this->file($this->prefix.'.png', base64_decode(self::PNG));
        $updated = self::collectEvents(DocumentFileUpdatedEvent::class);

        $result = $this->replacer()->check($this->actor(self::ROLES, readOnly: true), $document, $file);
        self::assertTrue($result->isValid());
        self::assertFileExists($file->getPathname());
        self::assertCount(0, $updated);
        self::assertSame('document.type_not_allowed', $this->replacer()->check(Actor::system(), $document, $this->file('x.php.png', 'x'))->violations->get(0)->getMessageTemplate());

        try {
            $this->replacer()->replace($this->actor(self::ROLES, readOnly: true), $document, $file);
            self::fail('A read-only actor must not replace a file.');
        } catch (ReadOnlyActorException) {
            $this->addToAssertionCount(1);
        }
        try {
            $this->replacer()->check($this->actor(['ROLE_BACKEND_USER']), $document, $file);
            self::fail('The replacement must be denied.');
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
        }
    }

    public function testKeepPreviousMovesTheRawDocumentToTheOriginal(): void
    {
        $raw = $this->createDocument('raw');
        $document = $this->createDocument();
        $document->setRawDocument($raw);
        $this->em()->flush();
        $oldPath = (string) $document->getMountPath();
        $created = self::collectEvents(DocumentCreatedEvent::class);

        $this->replacer()->replace(Actor::system(), $document, $this->file($this->prefix.'.png', base64_decode(self::PNG)), true);

        // The original is a clone with its metadata and raw: no creation event (it would reprocess the raw).
        self::assertCount(0, $created);
        $previous = $this->em()->getRepository(Document::class)->findOneBy(['rawDocument' => $raw]);
        self::assertInstanceOf(Document::class, $previous);
        self::assertSame(hash('sha256', base64_decode(self::PNG)), $document->getFileHash());
        $this->created[] = [Document::class, (int) $previous->getId()];
        self::assertStringStartsWith('original_', $previous->getFilename());
        self::assertSame('old content', $this->storage()->read((string) $previous->getMountPath()));
        self::assertSame($raw->getId(), $previous->getRawDocument()?->getId());
        self::assertNull($document->getRawDocument());
        self::assertFalse($this->storage()->fileExists($oldPath));
    }

    public function testReplaceWithoutKeepingPreviousDeletesTheRawDocument(): void
    {
        $raw = $this->createDocument('raw');
        [$rawId, $rawPath] = [$raw->getId(), (string) $raw->getMountPath()];
        $document = $this->createDocument();
        $document->setRawDocument($raw);
        $this->em()->flush();

        $this->replacer()->replace(Actor::system(), $document, $this->file($this->prefix.'.png', base64_decode(self::PNG)));

        // The raw handler would otherwise downscale the previous original over the new file.
        self::assertNull($document->getRawDocument());
        $this->em()->clear();
        self::assertNull($this->em()->find(Document::class, $rawId));
        self::assertFalse($this->storage()->fileExists($rawPath));
    }

    public function testNewFileNamedLikeTheDeletedRawIsKept(): void
    {
        $document = $this->createDocument();
        // A raw document shares the folder of its document.
        $raw = (new Document())->setFolder($document->getFolder())->setFilename($this->prefix.'.raw.png')->setMimeType('image/png');
        $this->storage()->write((string) $raw->getMountPath(), 'raw content');
        $this->em()->persist($raw);
        $document->setRawDocument($raw);
        $this->em()->flush();
        $rawPath = (string) $raw->getMountPath();

        $this->replacer()->replace(Actor::system(), $document, $this->file($this->prefix.'.raw.png', base64_decode(self::PNG)));

        // The new file is always stored in a new folder: deleting the raw file never deletes it.
        self::assertNotSame($rawPath, $document->getMountPath());
        self::assertSame(base64_decode(self::PNG), $this->storage()->read((string) $document->getMountPath()));
        self::assertFalse($this->storage()->fileExists($rawPath));
    }

    public function testRolledBackReplacementKeepsEverything(): void
    {
        $raw = $this->createDocument('raw');
        $document = $this->createDocument();
        $document->setRawDocument($raw);
        $this->em()->flush();
        $oldPath = (string) $document->getMountPath();
        $newPath = null;
        try {
            $this->runner()->run(function () use ($document, &$newPath): void {
                $this->replacer()->replace(Actor::system(), $document, $this->file($this->prefix.'.png', base64_decode(self::PNG)), true);
                $newPath = $document->getMountPath();
                throw new \RuntimeException('Operation failed after the replacement');
            });
            self::fail('The run must fail.');
        } catch (\RuntimeException) {
        }
        static::getContainer()->get('doctrine')->resetManager();

        self::assertSame('old content', $this->storage()->read($oldPath));
        self::assertNotNull($newPath);
        self::assertFalse($this->storage()->fileExists($newPath));
        self::assertSame(['old content'], array_values(array_map(
            fn (\League\Flysystem\StorageAttributes $item) => $this->storage()->read($item->path()),
            array_filter($this->storage()->listContents('public://'.\dirname(substr($oldPath, \strlen('public://'))))->toArray(), fn ($item) => $item->isFile()),
        )), 'No original copy left.');
        $reloaded = $this->em()->find(Document::class, $document->getId());
        self::assertSame($raw->getId(), $reloaded?->getRawDocument()?->getId());
    }

    public function testBackofficeAdjustAnswersJson(): void
    {
        $document = $this->createDocument();
        // The adjust form is rendered for images only.
        $document->setMimeType('image/png')->setImageWidth(800)->setImageHeight(600);
        $this->em()->flush();
        $this->login(self::ROLES);

        $crawler = $this->client->request('GET', '/rz-admin/documents/adjust/'.$document->getId());
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="form"]')->form();
        $form['form[editDocument]']->upload($this->file($this->prefix.'.png', base64_decode(self::PNG))->getPathname());
        $this->client->submit($form);

        self::assertResponseIsSuccessful();
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($data);
        self::assertArrayHasKey('path', $data);
        // The editor is sized with the new file.
        self::assertSame([1, 1], [$data['imageWidth'] ?? null, $data['imageHeight'] ?? null]);
    }

    /**
     * Refused before any change: neither the metadata submitted with the file nor the raw document are changed.
     */
    public function testSvgThatCannotBeSanitizedChangesNothing(): void
    {
        $raw = $this->createDocument('raw');
        $document = $this->createDocument();
        $document->setMimeType('image/png')->setImageWidth(800)->setImageHeight(600)->setRawDocument($raw);
        $this->em()->flush();
        [$id, $path] = [(int) $document->getId(), (string) $document->getMountPath()];
        try {
            $this->replacer()->replace(Actor::system(), $document, $this->file($this->prefix.'.svg', self::UNSAFE_SVG));
            self::fail('The file cannot be sanitized.');
        } catch (ValidationFailedException $exception) {
            self::assertSame('file', $exception->getViolations()->get(0)->getPropertyPath());
        }
        $this->login(self::ROLES);

        $form = $this->client->request('GET', '/rz-admin/documents/edit/'.$id)->filter('#edit-document-form')->form();
        $form['document_edit[imageAverageColor]'] = '#00ff00';
        $form['document_edit[newDocument]']->upload($this->file($this->prefix.'.svg', self::UNSAFE_SVG)->getPathname());
        $this->client->submit($form);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('File type &quot;.svg&quot; is not allowed', (string) $this->client->getResponse()->getContent());

        $form = $this->client->request('GET', '/rz-admin/documents/adjust/'.$id)->filter('form[name="form"]')->form();
        $form['form[editDocument]']->upload($this->file($this->prefix.'.svg', self::UNSAFE_SVG)->getPathname());
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(422);

        $this->em()->clear();
        $stored = $this->em()->find(Document::class, $id);
        self::assertSame([$path, 'image/png', 800, null, $raw->getId()], [$stored?->getMountPath(), $stored?->getMimeType(), $stored?->getImageWidth(), $stored?->getImageAverageColor(), $stored?->getRawDocument()?->getId()]);
        self::assertSame('old content', $this->storage()->read($path));
    }

    private function createDocument(string $suffix = ''): Document
    {
        $document = new Document();
        $document->setFolder(DocumentFolderGenerator::generateFolderName());
        $document->setFilename($this->prefix.$suffix.'.txt');
        $document->setMimeType('text/plain');
        $this->storage()->write((string) $document->getMountPath(), 'old content');
        $this->em()->persist($document);
        $this->em()->flush();
        $this->created[] = [Document::class, (int) $document->getId()];

        return $document;
    }

    private function file(string $name, string $content, ?string $declaredType = null): UploadedFile
    {
        $path = sys_get_temp_dir().'/'.uniqid('replace_test_');
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, $declaredType, null, true);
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

    private function replacer(): DocumentFileReplacer
    {
        return static::getContainer()->get(DocumentFileReplacer::class);
    }

    private function runner(): TransactionRunner
    {
        return static::getContainer()->get(TransactionRunner::class);
    }

    private function storage(): FilesystemOperator
    {
        return static::getContainer()->get('documents.storage');
    }
}
