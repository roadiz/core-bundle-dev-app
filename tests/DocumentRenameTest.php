<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemOperator;
use RZ\Roadiz\CoreBundle\Document\DocumentFactory;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Role;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\Documents\DocumentFolderGenerator;
use RZ\Roadiz\Documents\Exceptions\DocumentTypeNotAllowedException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\Messenger\Transport\InMemoryTransport;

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
    /** @var list<object> */
    private array $entities = [];
    /** @var list<string> */
    private array $tmpFiles = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        // Keep document messages away from the shared async transport (consumed by the dev worker).
        static::getContainer()->set('messenger.transport.async', new InMemoryTransport());
    }

    #[\Override]
    protected function tearDown(): void
    {
        // A refused flush closes the entity manager: start from a fresh one.
        static::getContainer()->get('doctrine')->resetManager();
        $em = $this->em();
        foreach (array_reverse($this->entities) as $entity) {
            $managed = $em->find($entity::class, $entity->getId());
            if (null !== $managed) {
                $em->remove($managed);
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
        foreach ($this->tmpFiles as $tmpFile) {
            if (file_exists($tmpFile)) {
                unlink($tmpFile);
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
        yield 'upper case html' => ['renamed.HTML'];
        // Stored transliterated to ASCII: "renamed.svg".
        yield 'look-alike svg' => ['renamed.ſvg'];
    }

    /**
     * @dataProvider changedExtensionProvider
     */
    public function testFlushRefusesExtensionChange(string $newFilename): void
    {
        $document = $this->createTextDocument();
        $folder = $document->getFolder();

        $document->setFilename($newFilename);
        $storedFilename = $document->getFilename();

        $refused = false;
        try {
            $this->em()->flush();
        } catch (DocumentTypeNotAllowedException) {
            $refused = true;
        }

        self::assertTrue($refused, 'Changing the extension of a stored document must be refused.');
        self::assertTrue($this->storage()->fileExists('public://'.$folder.'/original.txt'));
        self::assertFalse($this->storage()->fileExists('public://'.$folder.'/'.$storedFilename));
    }

    public function testFlushRenamesFileKeepingExtension(): void
    {
        $document = $this->createTextDocument();
        $folder = $document->getFolder();

        $document->setFilename('Renamed.TXT');
        $this->em()->flush();

        self::assertFalse($this->storage()->fileExists('public://'.$folder.'/original.txt'));
        self::assertTrue($this->storage()->fileExists('public://'.$folder.'/renamed.txt'));
    }

    public function testReplacingFileWithAnotherTypeStillWorks(): void
    {
        $document = $this->createTextDocument();
        $folder = $document->getFolder();

        $path = sys_get_temp_dir().'/'.uniqid('rename_test_').'.csv';
        $this->tmpFiles[] = $path;
        file_put_contents($path, "a,b\n1,2\n");
        /** @var DocumentFactory $factory */
        $factory = static::getContainer()->get(DocumentFactory::class);
        $factory->setFile(new File($path));
        $factory->updateDocument($document);
        $this->em()->flush();

        self::assertSame(basename($path), $document->getFilename());
        self::assertTrue($this->storage()->fileExists('public://'.$folder.'/'.basename($path)));
        self::assertFalse($this->storage()->fileExists('public://'.$folder.'/original.txt'));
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
        $this->entities[] = $document;

        return $document;
    }

    private function createUser(): User
    {
        $em = $this->em();
        $user = new User();
        $user->setUsername(uniqid('rename-test-'));
        $user->setEmail($user->getUsername().'@test.test');
        $user->setPassword('not-used');
        $user->setEnabled(true);
        foreach (['ROLE_BACKEND_USER', 'ROLE_ACCESS_DOCUMENTS'] as $roleName) {
            $roleRepository = $em->getRepository(Role::class);
            if (0 === $roleRepository->countByName($roleName)) {
                $this->entities[] = $roleRepository->findOneByName($roleName);
            }
            $user->addRoleEntity($roleRepository->findOneByName($roleName));
        }
        $em->persist($user);
        $em->flush();
        $this->entities[] = $user;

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
