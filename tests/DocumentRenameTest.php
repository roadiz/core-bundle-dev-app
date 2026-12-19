<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemOperator;
use RZ\Roadiz\CoreBundle\Document\DocumentFactory;
use RZ\Roadiz\CoreBundle\Document\Message\DocumentSizeMessage;
use RZ\Roadiz\CoreBundle\Document\MessageHandler\DocumentSizeMessageHandler;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\Documents\DocumentFolderGenerator;
use RZ\Roadiz\Documents\Exceptions\DocumentTypeNotAllowedException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\File;

/**
 * Renaming a stored document must keep its file extension, whatever the caller
 * (back-office form or any code flushing a new filename), and its MIME type
 * cannot be edited by hand.
 */
final class DocumentRenameTest extends WebTestCase
{
    private KernelBrowser $client;

    /** @var list<string> */
    private array $folders = [];
    /** @var list<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
    }

    #[\Override]
    protected function tearDown(): void
    {
        // A refused flush closes the entity manager: start from a fresh one.
        static::getContainer()->get('doctrine')->resetManager();
        $em = $this->em();
        foreach (array_reverse($this->created) as [$class, $id]) {
            $entity = $em->find($class, $id);
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }
        foreach ($this->folders as $folder) {
            foreach (['public://', 'private://'] as $mount) {
                if ($this->storage()->directoryExists($mount.$folder)) {
                    $this->storage()->deleteDirectory($mount.$folder);
                }
            }
        }

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function changedExtensionProvider(): iterable
    {
        yield 'html' => ['renamed.html'];
        yield 'svg' => ['renamed.svg'];
        yield 'xml' => ['renamed.xml'];
        yield 'no extension' => ['renamed'];
    }

    /**
     * @dataProvider changedExtensionProvider
     */
    public function testFlushRefusesExtensionChange(string $newFilename): void
    {
        $document = $this->createTextDocument();
        $folder = $document->getFolder();

        $refused = false;
        try {
            $document->setFilename($newFilename);
            $this->em()->flush();
        } catch (DocumentTypeNotAllowedException) {
            $refused = true;
        }

        self::assertTrue($refused, 'Changing the extension of a stored document must be refused.');
        self::assertTrue($this->storage()->fileExists('public://'.$folder.'/original.txt'));
        self::assertFalse($this->storage()->fileExists('public://'.$folder.'/'.$newFilename));
    }

    public function testFlushRenamesFileKeepingExtension(): void
    {
        $document = $this->createTextDocument();
        $folder = $document->getFolder();

        $document->setFilename('renamed.txt');
        $this->em()->flush();

        self::assertFalse($this->storage()->fileExists('public://'.$folder.'/original.txt'));
        self::assertTrue($this->storage()->fileExists('public://'.$folder.'/renamed.txt'));
    }

    public function testReplacingFileWithAnotherTypeStillWorks(): void
    {
        $document = $this->createTextDocument();
        $folder = $document->getFolder();

        $path = sys_get_temp_dir().'/'.uniqid('rename_test_').'.csv';
        file_put_contents($path, "a,b\n1,2\n");
        /** @var DocumentFactory $factory */
        $factory = static::getContainer()->get(DocumentFactory::class);
        $factory->setFile(new File($path));
        $factory->updateDocument($document);
        $this->em()->flush();

        self::assertSame(basename($path), $document->getFilename());
        self::assertTrue($this->storage()->fileExists('public://'.$folder.'/'.basename($path)));
    }

    public function testReplacingFileWithAnUndecodableImageKeepsTheNewFile(): void
    {
        $document = $this->createTextDocument();
        $document->setImageWidth(800);
        $document->setImageHeight(600);
        $this->em()->flush();
        // JPEG cut before its image data: readable header (2×3), undecodable content.
        $content = base64_decode('/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDABALDA4MChAODQ4SERATGCgaGBYWGDEjJR0oOjM9PDkzODdASFxOQERXRTc4UG1RV19iZ2hnPk1xeXBkeFxlZ2P/2wBDARESEhgVGC8aGi9jQjhCY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2P/wAARCAADAAIDASIAAhEBAxEB/8QAHwAAAQUBAQEBAQEAAAAAAAAAAAECAwQFBgcICQoL/8QAtRAAAgEDAwIEAwUFBAQAAAF9AQIDAAQRBRIhMUEGE1FhByJxFDKBkaEII0KxwRVS0fAkM2JyggkKFhcYGRolJicoKSo0NTY3ODk6Q0RFRkdISUpTVFVWV1hZWmNkZWZnaGlqc3R1dnd4eXqDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uHi4+Tl5ufo6erx8vP09fb3+Pn6/8QAHwEAAwEBAQEBAQEBAQAAAAAAAAECAwQFBgcICQoL/8QAtREAAgECBAQDBAcFBAQAAQJ3AAECAxEEBSExBhJBUQdhcRMiMoEIFEKRobHBCSMzUvAVYnLRChYkNOEl8RcYGRomJygpKjU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6goOEhYaHiImKkpOUlZaXmJmaoqOkpaanqKmqsrO0tba3uLm6wsPExcbHyMnK0tPU1dbX2Nna4uPk5ebn6Onq8vP09fb3+Pn6');

        $dir = sys_get_temp_dir().'/'.uniqid('broken_test_');
        mkdir($dir);
        file_put_contents($dir.'/broken.jpg', $content);
        $this->replaceFile($document, $dir.'/broken.jpg');
        rmdir($dir);
        $this->folders[] = $document->getFolder();

        $reloaded = $this->reload($document);
        self::assertSame('broken.jpg', $reloaded->getFilename());
        self::assertSame($content, $this->storage()->read('public://'.$reloaded->getFolder().'/broken.jpg'));
        // Header size only: nothing is decoded during the request.
        self::assertSame([2, 3], [$reloaded->getImageWidth(), $reloaded->getImageHeight()]);
    }

    public function testSizeHandlerCorrectsAProvisionalSize(): void
    {
        $document = $this->createTextDocument();
        $dir = sys_get_temp_dir().'/'.uniqid('size_test_');
        mkdir($dir);
        // 2×3 px PNG
        file_put_contents($dir.'/new.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAIAAAADCAIAAAA2iEnWAAAAEElEQVR4nGP4z8AARAwoFABE0AX7pM/egAAAAABJRU5ErkJggg=='));
        $this->replaceFile($document, $dir.'/new.png');
        rmdir($dir);
        $this->folders[] = $document->getFolder();
        // A wrong size, e.g. read from a header with an uncertain orientation.
        $document->setImageWidth(3);
        $document->setImageHeight(2);
        $this->em()->flush();

        static::getContainer()->get(DocumentSizeMessageHandler::class)(new DocumentSizeMessage((int) $document->getId()));

        $reloaded = $this->reload($document);
        self::assertSame([2, 3], [$reloaded->getImageWidth(), $reloaded->getImageHeight()]);
    }

    public function testSizeHandlerKeepsTheMediaSizeOfAnEmbed(): void
    {
        $document = $this->createTextDocument();
        $dir = sys_get_temp_dir().'/'.uniqid('size_test_');
        mkdir($dir);
        // 2×3 px PNG, standing for an embed thumbnail
        file_put_contents($dir.'/new.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAIAAAADCAIAAAA2iEnWAAAAEElEQVR4nGP4z8AARAwoFABE0AX7pM/egAAAAABJRU5ErkJggg=='));
        $this->replaceFile($document, $dir.'/new.png');
        rmdir($dir);
        $this->folders[] = $document->getFolder();
        $document->setEmbedPlatform('vimeo');
        $document->setEmbedId('1');
        $document->setImageWidth(1920);
        $document->setImageHeight(1080);
        $this->em()->flush();

        static::getContainer()->get(DocumentSizeMessageHandler::class)(new DocumentSizeMessage((int) $document->getId()));

        $reloaded = $this->reload($document);
        self::assertSame([1920, 1080], [$reloaded->getImageWidth(), $reloaded->getImageHeight()]);
    }

    public function testReplacingFileDeletesRawDocumentOfPreviousFile(): void
    {
        $document = $this->createTextDocument();
        $folder = $document->getFolder();
        $rawId = $this->createRawDocument($document);

        $path = sys_get_temp_dir().'/'.uniqid('raw_test_').'.csv';
        file_put_contents($path, "a,b\n1,2\n");
        $this->replaceFile($document, $path);

        self::assertNull($this->reload($document)->getRawDocument());
        self::assertNull($this->em()->find(Document::class, $rawId));
        self::assertFalse($this->storage()->fileExists('public://'.$folder.'/original_raw.txt'));
    }

    public function testReplacingFileNamedLikeItsRawDocumentKeepsTheNewFile(): void
    {
        $document = $this->createTextDocument();
        $rawId = $this->createRawDocument($document);

        $dir = sys_get_temp_dir().'/'.uniqid('raw_test_');
        mkdir($dir);
        file_put_contents($dir.'/original_raw.txt', 'new content');
        $this->replaceFile($document, $dir.'/original_raw.txt');
        rmdir($dir);
        $this->folders[] = $document->getFolder();

        $reloaded = $this->reload($document);
        self::assertNull($this->em()->find(Document::class, $rawId));
        self::assertSame('original_raw.txt', $reloaded->getFilename());
        self::assertSame('new content', $this->storage()->read('public://'.$reloaded->getFolder().'/original_raw.txt'));
    }

    private function createRawDocument(Document $document): int
    {
        $this->storage()->write('public://'.$document->getFolder().'/original_raw.txt', '<p>raw</p>');
        $rawDocument = new Document();
        $rawDocument->setFolder($document->getFolder());
        $rawDocument->setFilename('original_raw.txt');
        $rawDocument->setMimeType('text/plain');
        $rawDocument->setRaw(true);
        $document->setRawDocument($rawDocument);
        $this->em()->persist($rawDocument);
        $this->em()->flush();
        $rawId = (int) $rawDocument->getId();
        $this->created[] = [Document::class, $rawId];

        return $rawId;
    }

    private function replaceFile(Document $document, string $path): void
    {
        /** @var DocumentFactory $factory */
        $factory = static::getContainer()->get(DocumentFactory::class);
        $factory->setFile(new File($path));
        $factory->updateDocument($document);
        $this->em()->flush();
    }

    public function testEditFormRefusesExtensionChange(): void
    {
        $document = $this->createTextDocument();
        $this->client->loginUser($this->createUser(), 'main');

        $this->submitEditForm($document, ['filename' => 'renamed.html']);

        self::assertResponseStatusCodeSame(200);
        self::assertStringContainsString('File extension cannot be changed', (string) $this->client->getResponse()->getContent());
        $reloaded = $this->reload($document);
        self::assertSame('original.txt', $reloaded->getFilename());
        self::assertTrue($this->storage()->fileExists('public://'.$document->getFolder().'/original.txt'));
        self::assertFalse($this->storage()->fileExists('public://'.$document->getFolder().'/renamed.html'));
    }

    public function testEditFormIgnoresSubmittedMimeType(): void
    {
        $document = $this->createTextDocument();
        $this->client->loginUser($this->createUser(), 'main');

        $this->submitEditForm($document, ['filename' => 'renamed.txt', 'mimeType' => 'image/svg+xml']);

        self::assertResponseRedirects();
        $reloaded = $this->reload($document);
        self::assertSame('renamed.txt', $reloaded->getFilename());
        self::assertSame('text/plain', $reloaded->getMimeType());
    }

    /**
     * @param array<string, string> $fields
     */
    private function submitEditForm(Document $document, array $fields): void
    {
        $crawler = $this->client->request('GET', '/rz-admin/documents/edit/'.$document->getId());
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('#edit-document-form')->form();
        // Post raw values so that fields rendered as read-only can still be forged.
        $values = $form->getPhpValues();
        foreach ($fields as $name => $value) {
            $values['document_edit'][$name] = $value;
        }
        $this->client->request($form->getMethod(), $form->getUri(), $values);
    }

    private function createTextDocument(): Document
    {
        $folder = DocumentFolderGenerator::generateFolderName();
        $this->folders[] = $folder;
        $this->storage()->write('public://'.$folder.'/original.txt', '<p>plain text</p>');

        $document = new Document();
        $document->setFolder($folder);
        $document->setFilename('original.txt');
        $document->setMimeType('text/plain');
        $this->em()->persist($document);
        $this->em()->flush();
        $this->created[] = [Document::class, (int) $document->getId()];

        return $document;
    }

    private function createUser(): User
    {
        $user = new User();
        $user->setUsername('document-rename-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_BACKEND_USER', 'ROLE_ACCESS_DOCUMENTS']);
        $user->setEnabled(true);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = [User::class, (int) $user->getId()];

        return $user;
    }

    private function reload(Document $document): Document
    {
        $this->em()->clear();
        $reloaded = $this->em()->find(Document::class, $document->getId());
        self::assertInstanceOf(Document::class, $reloaded);

        return $reloaded;
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function storage(): FilesystemOperator
    {
        return static::getContainer()->get('documents.storage');
    }
}
