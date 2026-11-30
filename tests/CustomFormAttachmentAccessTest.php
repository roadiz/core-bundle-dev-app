<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use League\Flysystem\FilesystemOperator;
use RZ\Roadiz\Core\AbstractEntities\AbstractField;
use RZ\Roadiz\CoreBundle\CustomForm\CustomFormHelperFactory;
use RZ\Roadiz\CoreBundle\Document\DocumentFactory;
use RZ\Roadiz\CoreBundle\Document\Message\AbstractDocumentMessage;
use RZ\Roadiz\CoreBundle\Document\Message\DocumentAudioVideoMessage;
use RZ\Roadiz\CoreBundle\Document\Message\DocumentFilesizeMessage;
use RZ\Roadiz\CoreBundle\Document\Message\DocumentPdfMessage;
use RZ\Roadiz\CoreBundle\Document\Message\DocumentRawMessage;
use RZ\Roadiz\CoreBundle\Document\MessageHandler\DocumentAudioVideoMessageHandler;
use RZ\Roadiz\CoreBundle\Document\MessageHandler\DocumentPdfMessageHandler;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use RZ\Roadiz\CoreBundle\Entity\CustomFormFieldAttribute;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\Role;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\Documents\DownscaleImageManager;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Transport\InMemoryTransport;
use Symfony\Component\Process\Process;

/**
 * Documents attached to a custom form answer are only readable from the back-office
 * with the custom forms role, on top of the documents role. Other documents are unchanged.
 */
final class CustomFormAttachmentAccessTest extends WebTestCase
{
    private const DOCUMENTS_ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_DOCUMENTS'];

    private KernelBrowser $client;
    private InMemoryTransport $transport;

    /** @var list<string> */
    private array $folders = [];
    /** @var list<array{class-string, int}> */
    private array $created = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        // Keep document messages away from the shared async transport (consumed by the dev worker).
        $this->transport = new InMemoryTransport();
        static::getContainer()->set('messenger.transport.async', $this->transport);
    }

    protected function tearDown(): void
    {
        $this->service(ManagerRegistry::class)->resetManager();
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
                if ($this->storage()->directoryExists($mount . $folder)) {
                    $this->storage()->deleteDirectory($mount . $folder);
                }
            }
        }

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function documentPageProvider(): iterable
    {
        yield 'download' => ['/rz-admin/documents/download/%d'];
        yield 'download inline' => ['/rz-admin/documents/download-inline/%d'];
        yield 'preview' => ['/rz-admin/documents/preview/%d'];
        yield 'edit' => ['/rz-admin/documents/edit/%d'];
        yield 'adjust' => ['/rz-admin/documents/adjust/%d'];
        yield 'bulk download' => ['/rz-admin/documents/bulk-download?documents%%5B0%%5D=%d'];
    }

    /**
     * @dataProvider documentPageProvider
     */
    public function testAttachmentIsDeniedWithoutCustomFormsRole(string $page): void
    {
        $attachment = $this->createAttachment();
        $this->client->loginUser($this->createUser(self::DOCUMENTS_ROLES), 'main');

        $this->client->request('GET', sprintf($page, $attachment->getId()));

        self::assertResponseStatusCodeSame(403);
    }

    /**
     * @dataProvider documentPageProvider
     */
    public function testAttachmentIsAllowedWithCustomFormsRole(string $page): void
    {
        $attachment = $this->createAttachment();
        $this->client->loginUser($this->createUser([...self::DOCUMENTS_ROLES, 'ROLE_ACCESS_CUSTOMFORMS']), 'main');

        $this->client->request('GET', sprintf($page, $attachment->getId()));

        self::assertResponseIsSuccessful();
    }

    /**
     * @dataProvider documentPageProvider
     */
    public function testOrdinaryPrivateDocumentIsAllowedWithDocumentsRole(string $page): void
    {
        $document = $this->createPrivateDocument();
        $this->client->loginUser($this->createUser(self::DOCUMENTS_ROLES), 'main');

        $this->client->request('GET', sprintf($page, $document->getId()));

        self::assertResponseIsSuccessful();
    }

    public function testFolderArchiveLeavesAttachmentsOutWithoutCustomFormsRole(): void
    {
        $folder = $this->createFolder();
        $attachment = $this->createAttachment($folder);
        $document = $this->createPrivateDocument($folder);
        $this->client->loginUser($this->createUser(self::DOCUMENTS_ROLES), 'main');

        self::assertSame(
            [$document->getFolder() . '/' . $document->getFilename()],
            $this->downloadFolderEntries($folder),
        );
        self::assertNotNull($attachment->getId());
    }

    public function testFolderArchiveKeepsAttachmentsWithCustomFormsRole(): void
    {
        $folder = $this->createFolder();
        $attachment = $this->createAttachment($folder);
        $document = $this->createPrivateDocument($folder);
        $this->client->loginUser($this->createUser([...self::DOCUMENTS_ROLES, 'ROLE_ACCESS_CUSTOMFORMS']), 'main');

        $entries = $this->downloadFolderEntries($folder);
        sort($entries);
        $expected = [
            $attachment->getFolder() . '/' . $attachment->getFilename(),
            $document->getFolder() . '/' . $document->getFilename(),
        ];
        sort($expected);

        self::assertSame($expected, $entries);
    }

    public function testFolderArchiveWithOnlyAttachmentsIsDeniedWithoutCustomFormsRole(): void
    {
        $folder = $this->createFolder();
        $this->createAttachment($folder);
        $this->client->loginUser($this->createUser(self::DOCUMENTS_ROLES), 'main');

        $this->client->request('GET', '/rz-admin/folders/download/' . $folder->getId());

        self::assertResponseStatusCodeSame(403);
    }

    public function testPublicDocumentLinkedToAnAnswerIsAllowedWithDocumentsRole(): void
    {
        $document = $this->attachToAnswer($this->createPublicDocument('<p>public</p>'));
        $this->client->loginUser($this->createUser(self::DOCUMENTS_ROLES), 'main');

        $this->client->request('GET', '/rz-admin/documents/download/' . $document->getId());

        self::assertResponseIsSuccessful();
    }

    public function testUploadMatchingPublicDocumentCreatesNewPrivateAttachment(): void
    {
        $content = '%PDF-1.4 ' . uniqid();
        $public = $this->createPublicDocument($content);
        $customForm = $this->createCustomForm();

        $attachments = $this->submitAnswerWithFile($customForm, $content);
        self::assertCount(1, $attachments);
        self::assertNotSame($public->getId(), $attachments[0]->getId());
        self::assertTrue($attachments[0]->isPrivate());

        $this->client->loginUser($this->createUser(self::DOCUMENTS_ROLES), 'main');
        $this->client->request('GET', '/rz-admin/documents/download/' . $public->getId());
        self::assertResponseIsSuccessful();
    }

    public function testAttachmentUploadDispatchesNoDerivedDocumentMessages(): void
    {
        $attachments = $this->submitAnswerWithFile($this->createCustomForm(), '%PDF-1.4 ' . uniqid());
        self::assertCount(1, $attachments);

        $dispatched = [];
        foreach ($this->transport->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if (
                $message instanceof AbstractDocumentMessage
                && $message->getDocumentId() === $attachments[0]->getId()
            ) {
                $dispatched[] = $message::class;
            }
        }
        self::assertContains(DocumentFilesizeMessage::class, $dispatched);
        self::assertNotContains(DocumentRawMessage::class, $dispatched);
        self::assertNotContains(DocumentAudioVideoMessage::class, $dispatched);
        self::assertNotContains(DocumentPdfMessage::class, $dispatched);
    }

    public function testPrivateImageIsNotDownscaled(): void
    {
        $image = new \Imagick();
        $image->newImage(3000, 10, 'red');
        $image->setImageFormat('png');
        $document = $this->createAttachment(null, $image->getImagesBlob(), 'answer.png', 'image/png');

        $this->service(DownscaleImageManager::class)->processAndOverrideDocument($document);

        $this->em()->clear();
        $raw = $this->em()->getRepository(Document::class)->findOneBy(['raw' => true, 'folder' => $document->getFolder()]);
        if (null !== $raw) {
            $this->created[] = [Document::class, (int) $raw->getId()];
        }
        self::assertNull($raw?->getId(), 'A private image must not be downscaled.');
    }

    public function testRawOriginalOfAttachmentIsDenied(): void
    {
        $attachment = $this->createAttachment();
        $raw = $this->createPrivateDocument();
        $raw->setRaw(true);
        $attachment = $this->em()->find(Document::class, $attachment->getId());
        self::assertInstanceOf(Document::class, $attachment);
        $attachment->setRawDocument($raw);
        $this->em()->flush();
        $this->em()->clear();
        $this->client->loginUser($this->createUser(self::DOCUMENTS_ROLES), 'main');

        $this->client->request('GET', '/rz-admin/documents/download/' . $raw->getId());

        self::assertResponseStatusCodeSame(403);
    }

    public function testVideoThumbnailOfPrivateDocumentIsPrivate(): void
    {
        $path = sys_get_temp_dir() . '/' . uniqid('cf_video_') . '.mp4';
        (new Process([
            'ffmpeg', '-y', '-f', 'lavfi',
            '-i', sprintf('color=c=0x%06x:s=32x32:d=1', random_int(0, 0xFFFFFF)),
            '-pix_fmt', 'yuv420p', $path,
        ]))->mustRun();
        $document = $this->createPrivateDocument(null, (string) file_get_contents($path), 'video.mp4', 'video/mp4');
        unlink($path);

        $this->service(DocumentAudioVideoMessageHandler::class)(new DocumentAudioVideoMessage((int) $document->getId()));

        $this->em()->clear();
        $thumbnail = $this->em()->getRepository(Document::class)->findOneBy(['original' => $document->getId()]);
        self::assertInstanceOf(Document::class, $thumbnail);
        $this->created[] = [Document::class, (int) $thumbnail->getId()];
        $this->folders[] = $thumbnail->getFolder();
        self::assertTrue($thumbnail->isPrivate());
    }

    public function testPublicThumbnailOfAttachmentIsDenied(): void
    {
        $attachment = $this->createAttachment();
        $thumbnail = $this->createPublicDocument('<p>thumbnail ' . uniqid() . '</p>');
        $thumbnail->setOriginal($this->em()->find(Document::class, $attachment->getId()));
        $this->em()->flush();
        $this->em()->clear();
        $this->client->loginUser($this->createUser(self::DOCUMENTS_ROLES), 'main');

        $this->client->request('GET', '/rz-admin/documents/download/' . $thumbnail->getId());

        self::assertResponseStatusCodeSame(403);
    }

    public function testPublicUploadNeverReusesPrivateDocument(): void
    {
        $content = '%PDF-1.4 ' . uniqid();
        $attachment = $this->createAttachment(null, $content);
        $attachment->setFileHash(hash('sha256', $content));
        $attachment->setFileHashAlgorithm('sha256');
        $this->em()->flush();

        $path = sys_get_temp_dir() . '/' . uniqid('cf_public_upload_') . '.pdf';
        file_put_contents($path, $content);
        $factory = $this->service(DocumentFactory::class);
        $document = $factory->setFolder(null)->setFile(new File($path))->getDocument();
        self::assertInstanceOf(Document::class, $document);
        $this->em()->flush();
        $this->created[] = [Document::class, (int) $document->getId()];
        $this->folders[] = $document->getFolder();

        self::assertNotSame($attachment->getId(), $document->getId());
        self::assertFalse($document->isPrivate());
    }

    public function testPdfThumbnailOfAttachmentIsPrivateAndDenied(): void
    {
        $image = new \Imagick();
        $image->newImage(20, 20, sprintf('#%06x', random_int(0, 0xFFFFFF)));
        try {
            $image->setImageFormat('pdf');
            $pdf = $image->getImagesBlob();
        } catch (\ImagickException $exception) {
            self::markTestSkipped('The ImageMagick security policy disables the PDF coder: ' . $exception->getMessage());
        }
        $attachment = $this->createAttachment(null, $pdf);

        $this->service(DocumentPdfMessageHandler::class)(new DocumentPdfMessage((int) $attachment->getId()));

        $this->em()->clear();
        // Private thumbnails are filtered out of getThumbnails(): look them up by original.
        $thumbnail = $this->em()->getRepository(Document::class)->findOneBy(['original' => $attachment->getId()]);
        self::assertInstanceOf(Document::class, $thumbnail);
        $this->created[] = [Document::class, (int) $thumbnail->getId()];
        $this->folders[] = $thumbnail->getFolder();
        self::assertTrue($thumbnail->isPrivate());

        $this->client->loginUser($this->createUser(self::DOCUMENTS_ROLES), 'main');
        $this->client->request('GET', '/rz-admin/documents/download/' . $thumbnail->getId());
        self::assertResponseStatusCodeSame(403);
    }

    /**
     * @return list<Document>
     */
    private function submitAnswerWithFile(CustomForm $customForm, string $content): array
    {
        $folderRepository = $this->em()->getRepository(Folder::class);
        $customFormsFolderExisted = null !== $folderRepository->findOneByFolderName('custom_forms');
        $path = sys_get_temp_dir() . '/' . uniqid('cf_upload_') . '.pdf';
        file_put_contents($path, $content);
        $field = $customForm->getFields()->first();
        self::assertInstanceOf(CustomFormField::class, $field);
        $helper = $this->service(CustomFormHelperFactory::class)->createHelper($customForm);
        $form = $helper->getForm(new Request(), false, false);
        $form->submit([$field->getName() => [new UploadedFile($path, 'answer.pdf', 'application/pdf', null, true)]]);
        self::assertTrue($form->isValid(), (string) $form->getErrors(true));
        $answer = $helper->parseAnswerFormData($form, null, '127.0.0.1');

        // Folders created for the answer files: removed after their documents.
        if (!$customFormsFolderExisted) {
            $this->created[] = [Folder::class, (int) $folderRepository->findOneByFolderName('custom_forms')?->getId()];
        }
        $attachments = [];
        foreach ($answer->getAnswerFields() as $fieldAttribute) {
            foreach ($fieldAttribute->getDocuments() as $attachment) {
                self::assertInstanceOf(Document::class, $attachment);
                foreach ($attachment->getFolders() as $documentFolder) {
                    $this->created[] = [Folder::class, (int) $documentFolder->getId()];
                }
                $attachments[] = $attachment;
                $this->created[] = [Document::class, (int) $attachment->getId()];
                $this->folders[] = $attachment->getFolder();
            }
        }

        return $attachments;
    }

    /**
     * @return list<string>
     */
    private function downloadFolderEntries(Folder $folder): array
    {
        $this->client->request('GET', '/rz-admin/folders/download/' . $folder->getId());
        self::assertResponseIsSuccessful();

        $path = tempnam(sys_get_temp_dir(), 'cf_attachment_');
        self::assertIsString($path);
        file_put_contents($path, $this->client->getInternalResponse()->getContent());
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path));
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $entries[] = (string) $zip->getNameIndex($i);
        }
        $zip->close();
        unlink($path);

        return $entries;
    }

    private function createAttachment(
        ?Folder $folder = null,
        string $content = '%PDF-1.4 test',
        string $filename = 'answer.pdf',
        string $mimeType = 'application/pdf',
    ): Document {
        return $this->attachToAnswer($this->createPrivateDocument($folder, $content, $filename, $mimeType));
    }

    private function createCustomForm(): CustomForm
    {
        $customForm = new CustomForm();
        $customForm->setName(uniqid('attachment-access-'));
        $customForm->setDisplayName($customForm->getName());
        $this->em()->persist($customForm);

        $field = new CustomFormField();
        $field->setLabel('file');
        $field->setType(AbstractField::DOCUMENTS_T);
        $field->setCustomForm($customForm);
        $customForm->addField($field);
        $this->em()->persist($field);
        $this->em()->flush();
        // Custom form removal cascades to its answers and their attributes.
        $this->created[] = [CustomForm::class, (int) $customForm->getId()];

        return $customForm;
    }

    private function attachToAnswer(Document $document): Document
    {
        $customForm = $this->createCustomForm();
        $field = $customForm->getFields()->first();
        self::assertInstanceOf(CustomFormField::class, $field);

        $answer = new CustomFormAnswer();
        $answer->setCustomForm($customForm);
        $answer->setIp('127.0.0.1');
        $answer->setSubmittedAt(new \DateTime());
        $this->em()->persist($answer);

        $attribute = new CustomFormFieldAttribute();
        $attribute->setCustomFormAnswer($answer);
        $attribute->setCustomFormField($field);
        $attribute->getDocuments()->add($document);
        $this->em()->persist($attribute);
        $this->em()->flush();
        // Reload the document so that its inverse custom form relation is hydrated.
        $this->em()->clear();

        $reloaded = $this->em()->find(Document::class, $document->getId());
        self::assertInstanceOf(Document::class, $reloaded);

        return $reloaded;
    }

    private function createPublicDocument(string $content): Document
    {
        $storageFolder = $this->storageFolder();
        $this->storage()->write('public://' . $storageFolder . '/public.pdf', $content);

        $document = new Document();
        $document->setFolder($storageFolder);
        $document->setFilename('public.pdf');
        $document->setMimeType('application/pdf');
        $document->setFileHash(hash('sha256', $content));
        $document->setFileHashAlgorithm('sha256');
        $this->em()->persist($document);
        $this->em()->flush();
        $this->created[] = [Document::class, (int) $document->getId()];

        return $document;
    }

    private function createPrivateDocument(
        ?Folder $folder = null,
        string $content = '%PDF-1.4 test',
        string $filename = 'answer.pdf',
        string $mimeType = 'application/pdf',
    ): Document {
        $storageFolder = $this->storageFolder();
        $this->storage()->write('private://' . $storageFolder . '/' . $filename, $content);

        $document = new Document();
        $document->setFolder($storageFolder);
        $document->setFilename($filename);
        $document->setMimeType($mimeType);
        $document->setPrivate(true);
        if (null !== $folder) {
            $document->addFolder($this->em()->find(Folder::class, $folder->getId()) ?? $folder);
        }
        $this->em()->persist($document);
        $this->em()->flush();
        $this->created[] = [Document::class, (int) $document->getId()];

        return $document;
    }

    /**
     * Unique storage folder (2.3 has no DocumentFolderGenerator): its deletion cannot touch other documents.
     */
    private function storageFolder(): string
    {
        $storageFolder = hash('crc32b', uniqid('cf_attachment_', true));
        $this->folders[] = $storageFolder;

        return $storageFolder;
    }

    private function createFolder(): Folder
    {
        $folder = new Folder();
        $folder->setFolderName(uniqid('attachment-access-'));
        $this->em()->persist($folder);
        $this->em()->flush();
        $this->created[] = [Folder::class, (int) $folder->getId()];

        return $folder;
    }

    /**
     * @param array<string> $roles
     */
    private function createUser(array $roles): User
    {
        $user = new User();
        $user->setUsername(uniqid('cf-attachment-') . '@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setEnabled(true);
        $roleRepository = $this->em()->getRepository(Role::class);
        foreach ($roles as $roleName) {
            if (0 === $roleRepository->countByName($roleName)) {
                // Role created on demand: remove it afterwards.
                $this->created[] = [Role::class, (int) $roleRepository->findOneByName($roleName)->getId()];
            }
            $user->addRoleEntity($roleRepository->findOneByName($roleName));
        }
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = [User::class, (int) $user->getId()];

        return $user;
    }

    private function em(): EntityManagerInterface
    {
        return $this->service(EntityManagerInterface::class);
    }

    private function storage(): FilesystemOperator
    {
        $storage = static::getContainer()->get('documents.storage');
        self::assertInstanceOf(FilesystemOperator::class, $storage);

        return $storage;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    private function service(string $id): object
    {
        $service = static::getContainer()->get($id);
        self::assertInstanceOf($id, $service);

        return $service;
    }
}
