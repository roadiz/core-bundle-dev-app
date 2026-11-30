<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemOperator;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\Documents\DocumentFolderGenerator;
use RZ\Roadiz\Documents\UrlGenerators\DocumentUrlGeneratorInterface;
use RZ\Roadiz\RozierBundle\Form\DocumentEditType;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Changing whether a document is private requires ROLE_ACCESS_DOCUMENTS_PRIVACY
 * once the application declares this role, and every change is logged.
 */
final class DocumentPrivacyToggleTest extends WebTestCase
{
    private KernelBrowser $client;
    private TestHandler $logs;

    /** @var list<string> */
    private array $folders = [];
    /** @var list<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->logs = new TestHandler();
        $logger = static::getContainer()->get('monolog.logger');
        self::assertInstanceOf(Logger::class, $logger);
        $logger->pushHandler($this->logs);
    }

    #[\Override]
    protected function tearDown(): void
    {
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

    public function testDocumentsRoleAloneCannotMakePrivateDocumentPublic(): void
    {
        $document = $this->createDocument(true);
        $this->client->loginUser($this->createUser(['ROLE_ACCESS_DOCUMENTS']), 'main');

        $this->submitEditForm($document, false);

        self::assertResponseRedirects();
        self::assertTrue($this->reload($document)->isPrivate());
        self::assertTrue($this->storage()->fileExists('private://'.$document->getFolder().'/file.txt'));
        self::assertFalse($this->storage()->fileExists('public://'.$document->getFolder().'/file.txt'));
    }

    public function testDocumentsRoleAloneCannotMakePublicDocumentPrivate(): void
    {
        $document = $this->createDocument(false);
        $this->client->loginUser($this->createUser(['ROLE_ACCESS_DOCUMENTS']), 'main');

        $this->submitEditForm($document, true);

        self::assertResponseRedirects();
        self::assertFalse($this->reload($document)->isPrivate());
        self::assertTrue($this->storage()->fileExists('public://'.$document->getFolder().'/file.txt'));
    }

    public function testPrivacyRoleMakesDocumentPublicAndIsLogged(): void
    {
        $document = $this->createDocument(true);
        $this->client->loginUser($this->createUser(['ROLE_ACCESS_DOCUMENTS', 'ROLE_ACCESS_DOCUMENTS_PRIVACY']), 'main');

        $this->submitEditForm($document, false);

        self::assertResponseRedirects();
        self::assertFalse($this->reload($document)->isPrivate());
        self::assertTrue($this->storage()->fileExists('public://'.$document->getFolder().'/file.txt'));
        $this->assertPrivacyChangeLogged($document, 'is now public');
    }

    public function testPrivacyRoleMakesDocumentPrivateAndIsLogged(): void
    {
        $document = $this->createDocument(false);
        $this->client->loginUser($this->createUser(['ROLE_ACCESS_DOCUMENTS', 'ROLE_ACCESS_DOCUMENTS_PRIVACY']), 'main');

        $this->submitEditForm($document, true);

        self::assertResponseRedirects();
        self::assertTrue($this->reload($document)->isPrivate());
        $this->assertPrivacyChangeLogged($document, 'is now private');
    }

    public function testDocumentsRoleStillChangesPrivacyWhenPrivacyRoleIsNotDeclared(): void
    {
        // An application whose role hierarchy does not declare the privacy role keeps the previous behaviour.
        $container = static::getContainer();
        $container->set(DocumentEditType::class, new DocumentEditType(
            $container->get(Security::class),
            $container->get(DocumentUrlGeneratorInterface::class),
            ['ROLE_SUPERADMIN' => ['ROLE_ACCESS_DOCUMENTS']],
        ));
        $document = $this->createDocument(true);
        $this->client->loginUser($this->createUser(['ROLE_ACCESS_DOCUMENTS']), 'main');

        $this->submitEditForm($document, false);

        self::assertResponseRedirects();
        self::assertFalse($this->reload($document)->isPrivate());
        $this->assertPrivacyChangeLogged($document, 'is now public');
    }

    private function assertPrivacyChangeLogged(Document $document, string $message): void
    {
        foreach ($this->logs->getRecords() as $record) {
            $entity = $record->context['entity'] ?? null;
            if (
                str_contains($record->message, $message)
                && $entity instanceof Document
                && $entity->getId() === $document->getId()
            ) {
                $this->addToAssertionCount(1);

                return;
            }
        }
        self::fail(\sprintf('No log record "%s" for document #%d.', $message, $document->getId()));
    }

    private function submitEditForm(Document $document, bool $private): void
    {
        $crawler = $this->client->request('GET', '/rz-admin/documents/edit/'.$document->getId());
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('#edit-document-form')->form();
        // Post raw values so that a read-only checkbox can still be forged.
        $values = $form->getPhpValues();
        if ($private) {
            $values['document_edit']['private'] = '1';
        } else {
            unset($values['document_edit']['private']);
        }
        $this->client->request($form->getMethod(), $form->getUri(), $values);
    }

    private function createDocument(bool $private): Document
    {
        $folder = DocumentFolderGenerator::generateFolderName();
        $this->folders[] = $folder;
        $this->storage()->write(($private ? 'private://' : 'public://').$folder.'/file.txt', 'plain text');

        $document = new Document();
        $document->setFolder($folder);
        $document->setFilename('file.txt');
        $document->setMimeType('text/plain');
        $document->setPrivate($private);
        $this->em()->persist($document);
        $this->em()->flush();
        $this->created[] = [Document::class, (int) $document->getId()];

        return $document;
    }

    /**
     * @param list<string> $roles
     */
    private function createUser(array $roles): User
    {
        $user = new User();
        $user->setUsername('document-privacy-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_BACKEND_USER', ...$roles]);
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
