<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemOperator;
use RZ\Roadiz\CoreBundle\Captcha\CaptchaServiceInterface;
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
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\Documents\DocumentFolderGenerator;
use RZ\Roadiz\Documents\DownscaleImageManager;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\TraceableMessageBus;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Documents attached to a custom form answer are only readable from the back-office
 * with the custom forms role, on top of the documents role. Other documents are unchanged.
 */
final class CustomFormAttachmentAccessTest extends WebTestCase
{
    private const DOCUMENTS_ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_DOCUMENTS'];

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
            [$document->getFolder().'/'.$document->getFilename()],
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
            $attachment->getFolder().'/'.$attachment->getFilename(),
            $document->getFolder().'/'.$document->getFilename(),
        ];
        sort($expected);

        self::assertSame($expected, $entries);
    }

    public function testFolderArchiveWithOnlyAttachmentsIsDeniedWithoutCustomFormsRole(): void
    {
        $folder = $this->createFolder();
        $this->createAttachment($folder);
        $this->client->loginUser($this->createUser(self::DOCUMENTS_ROLES), 'main');

        $this->client->request('GET', '/rz-admin/folders/download/'.$folder->getId());

        self::assertResponseStatusCodeSame(403);
    }

    public function testPublicDocumentLinkedToAnAnswerIsAllowedWithDocumentsRole(): void
    {
        $document = $this->attachToAnswer($this->createPublicDocument('<p>public</p>'));
        $this->client->loginUser($this->createUser(self::DOCUMENTS_ROLES), 'main');

        $this->client->request('GET', '/rz-admin/documents/download/'.$document->getId());

        self::assertResponseIsSuccessful();
    }

    public function testUploadMatchingPublicDocumentCreatesNewPrivateAttachment(): void
    {
        $content = '%PDF-1.4 '.uniqid();
        $public = $this->createPublicDocument($content);
        $customForm = $this->createCustomForm();

        $attachments = $this->submitAnswerWithFile($customForm, $content);
        self::assertCount(1, $attachments);
        self::assertNotSame($public->getId(), $attachments[0]->getId());
        self::assertTrue($attachments[0]->isPrivate());

        $this->client->loginUser($this->createUser(self::DOCUMENTS_ROLES), 'main');
        $this->client->request('GET', '/rz-admin/documents/download/'.$public->getId());
        self::assertResponseIsSuccessful();
    }

    public function testAttachmentUploadDispatchesNoDerivedDocumentMessages(): void
    {
        // The async transport is not in memory here: record what the bus dispatches.
        $bus = static::getContainer()->get('messenger.default_bus');
        self::assertInstanceOf(TraceableMessageBus::class, $bus);
        $bus->reset();

        $attachments = $this->submitAnswerWithFile($this->createCustomForm(), '%PDF-1.4 '.uniqid());
        self::assertCount(1, $attachments);

        $dispatched = [];
        foreach ($bus->getDispatchedMessages() as $context) {
            $message = $context['message'];
            if ($message instanceof AbstractDocumentMessage
                && $message->getDocumentId() === $attachments[0]->getId()) {
                $dispatched[] = $message::class;
            }
        }
        self::assertContains(DocumentFilesizeMessage::class, $dispatched);
        self::assertNotContains(DocumentRawMessage::class, $dispatched);
        self::assertNotContains(DocumentPdfMessage::class, $dispatched);
        // Media metadata (duration, dimensions) are still extracted, without thumbnail.
        self::assertContains(DocumentAudioVideoMessage::class, $dispatched);
    }

    public function testAttachmentVideoGetsMetadataWithoutThumbnail(): void
    {
        if (null === (new ExecutableFinder())->find('ffmpeg')) {
            self::markTestSkipped('ffmpeg is not installed.');
        }
        $path = sys_get_temp_dir().'/'.uniqid('cf_video_').'.mp4';
        (new Process(['ffmpeg', '-y', '-f', 'lavfi', '-i', sprintf('color=c=0x%06x:s=32x24:d=2', random_int(0, 0xFFFFFF)), '-pix_fmt', 'yuv420p', $path]))->mustRun();
        $attachment = $this->createAttachment(null, (string) file_get_contents($path), 'answer.mp4', 'video/mp4');
        unlink($path);

        static::getContainer()->get(DocumentAudioVideoMessageHandler::class)(new DocumentAudioVideoMessage((int) $attachment->getId()));

        $this->assertHasNoThumbnail($attachment);
        if (\class_exists('getID3')) {
            $attachment = $this->em()->find(Document::class, $attachment->getId());
            self::assertInstanceOf(Document::class, $attachment);
            self::assertSame(32, $attachment->getImageWidth());
            self::assertSame(24, $attachment->getImageHeight());
            self::assertSame(2, $attachment->getMediaDuration());
        }
    }

    public function testPrivateImageIsNotDownscaled(): void
    {
        $image = new \Imagick();
        $image->newImage(3000, 10, 'red');
        $image->setImageFormat('png');
        $document = $this->createAttachment(null, $image->getImagesBlob(), 'answer.png', 'image/png');

        static::getContainer()->get(DownscaleImageManager::class)->processAndOverrideDocument($document);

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

        $this->client->request('GET', '/rz-admin/documents/download/'.$raw->getId());

        self::assertResponseStatusCodeSame(403);
    }

    public function testPrivateVideoGetsNoThumbnail(): void
    {
        $path = sys_get_temp_dir().'/'.uniqid('cf_video_').'.mp4';
        (new Process(['ffmpeg', '-y', '-f', 'lavfi', '-i', sprintf('color=c=0x%06x:s=32x32:d=1', random_int(0, 0xFFFFFF)), '-pix_fmt', 'yuv420p', $path]))->mustRun();
        $document = $this->createPrivateDocument(null, (string) file_get_contents($path), 'video.mp4', 'video/mp4');
        unlink($path);

        static::getContainer()->get(DocumentAudioVideoMessageHandler::class)(new DocumentAudioVideoMessage((int) $document->getId()));

        $this->assertHasNoThumbnail($document);
    }

    public function testPublicThumbnailOfAttachmentIsDenied(): void
    {
        $attachment = $this->createAttachment();
        $thumbnail = $this->createPublicDocument('<p>thumbnail '.uniqid().'</p>');
        $thumbnail->setOriginal($this->em()->find(Document::class, $attachment->getId()));
        $this->em()->flush();
        $this->em()->clear();
        $this->client->loginUser($this->createUser(self::DOCUMENTS_ROLES), 'main');

        $this->client->request('GET', '/rz-admin/documents/download/'.$thumbnail->getId());

        self::assertResponseStatusCodeSame(403);
    }

    public function testPublicUploadNeverReusesPrivateDocument(): void
    {
        $content = '%PDF-1.4 '.uniqid();
        $attachment = $this->createAttachment(null, $content);
        $attachment->setFileHash(hash('sha256', $content));
        $attachment->setFileHashAlgorithm('sha256');
        $this->em()->flush();

        $path = sys_get_temp_dir().'/'.uniqid('cf_public_upload_').'.pdf';
        file_put_contents($path, $content);
        /** @var DocumentFactory $factory */
        $factory = static::getContainer()->get(DocumentFactory::class);
        $document = $factory->setFolder(null)->setFile(new File($path))->getDocument();
        self::assertInstanceOf(Document::class, $document);
        $this->em()->flush();
        $this->created[] = [Document::class, (int) $document->getId()];
        $this->folders[] = (string) $document->getFolder();

        self::assertNotSame($attachment->getId(), $document->getId());
        self::assertFalse($document->isPrivate());
    }

    public function testPrivatePdfGetsNoThumbnail(): void
    {
        $image = new \Imagick();
        $image->newImage(20, 20, sprintf('#%06x', random_int(0, 0xFFFFFF)));
        $image->setImageFormat('pdf');
        try {
            $pdf = $image->getImagesBlob();
        } catch (\ImagickException $exception) {
            self::markTestSkipped('The ImageMagick security policy disables the PDF coder: '.$exception->getMessage());
        }
        $document = $this->createPrivateDocument(null, $pdf);

        static::getContainer()->get(DocumentPdfMessageHandler::class)(new DocumentPdfMessage((int) $document->getId()));

        $this->assertHasNoThumbnail($document);
    }

    private function assertHasNoThumbnail(Document $document): void
    {
        $this->em()->clear();
        // Private thumbnails are filtered out of getThumbnails(): look them up by original.
        $thumbnail = $this->em()->getRepository(Document::class)->findOneBy(['original' => $document->getId()]);
        if (null !== $thumbnail) {
            $this->created[] = [Document::class, (int) $thumbnail->getId()];
            $this->folders[] = (string) $thumbnail->getFolder();
        }
        self::assertNull($thumbnail, 'A private document must not get a thumbnail.');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function attachmentOwnerProvider(): iterable
    {
        yield 'answer' => [CustomFormAnswer::class];
        yield 'field' => [CustomFormField::class];
        yield 'custom form' => [CustomForm::class];
    }

    /**
     * @dataProvider attachmentOwnerProvider
     */
    public function testDeletingOwnerDeletesAttachments(string $ownerClass): void
    {
        $attachment = $this->createAttachment();
        $id = $attachment->getId();
        $path = (string) $attachment->getMountPath();
        self::assertTrue($this->storage()->fileExists($path));

        $this->em()->remove($this->attachmentOwner($attachment, $ownerClass));
        $this->em()->flush();
        $this->em()->clear();

        self::assertNull($this->em()->find(Document::class, $id));
        self::assertFalse($this->storage()->fileExists($path));
    }

    public function testDeletingAnswerKeepsPublicDocument(): void
    {
        $document = $this->attachToAnswer($this->createPublicDocument('<p>public '.uniqid().'</p>'));

        $this->em()->remove($this->attachmentOwner($document, CustomFormAnswer::class));
        $this->em()->flush();
        $this->em()->clear();

        self::assertNotNull($this->em()->find(Document::class, $document->getId()));
    }

    private function attachmentOwner(Document $document, string $ownerClass): object
    {
        $attribute = $document->getCustomFormFieldAttributes()->first();
        self::assertInstanceOf(CustomFormFieldAttribute::class, $attribute);

        return match ($ownerClass) {
            CustomFormAnswer::class => $attribute->getCustomFormAnswer(),
            CustomFormField::class => $attribute->getCustomFormField(),
            default => $attribute->getCustomFormAnswer()->getCustomForm(),
        };
    }

    /**
     * @return list<Document>
     */
    private function submitAnswerWithFile(CustomForm $customForm, string $content): array
    {
        $path = sys_get_temp_dir().'/'.uniqid('cf_upload_').'.pdf';
        file_put_contents($path, $content);
        // Public form protection is environment-dependent and out of scope here.
        static::getContainer()->set(CaptchaServiceInterface::class, $this->createStub(CaptchaServiceInterface::class));
        $helper = static::getContainer()->get(CustomFormHelperFactory::class)->createHelper($customForm);
        $form = $helper->getForm(new Request());
        $form->submit(['file' => [new UploadedFile($path, 'answer.pdf', 'application/pdf', null, true)]]);
        self::assertTrue($form->isValid(), (string) $form->getErrors(true));
        $answer = $helper->parseAnswerFormData($form, null, '127.0.0.1');

        $attachments = [];
        foreach ($answer->getAnswerFields() as $field) {
            foreach ($field->getDocuments() as $attachment) {
                $attachments[] = $attachment;
                $this->created[] = [Document::class, (int) $attachment->getId()];
                $this->folders[] = (string) $attachment->getFolder();
            }
        }

        return $attachments;
    }

    /**
     * @return list<string>
     */
    private function downloadFolderEntries(Folder $folder): array
    {
        $this->client->request('GET', '/rz-admin/folders/download/'.$folder->getId());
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
        $customForm->setName('attachment-access-'.uniqid());
        $this->em()->persist($customForm);

        $field = new CustomFormField();
        $field->setCustomForm($customForm);
        $field->setName('file');
        $field->setLabel('File');
        $field->setType(FieldType::DOCUMENTS_T);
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
        $storageFolder = DocumentFolderGenerator::generateFolderName();
        $this->folders[] = $storageFolder;
        $this->storage()->write('public://'.$storageFolder.'/public.pdf', $content);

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
        $storageFolder = DocumentFolderGenerator::generateFolderName();
        $this->folders[] = $storageFolder;
        $this->storage()->write('private://'.$storageFolder.'/'.$filename, $content);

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

    private function createFolder(): Folder
    {
        $folder = new Folder();
        $folder->setFolderName('attachment-access-'.uniqid());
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
        $user->setUsername('cf-attachment-'.uniqid().'@test.test');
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
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function storage(): FilesystemOperator
    {
        return static::getContainer()->get('documents.storage');
    }
}
