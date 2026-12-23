<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemOperator;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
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
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodesSourcesDocuments;
use RZ\Roadiz\CoreBundle\Entity\Role;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\Documents\DocumentFolderGenerator;
use RZ\Roadiz\Documents\DownscaleImageManager;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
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
        if (null === (new ExecutableFinder())->find('ffmpeg')) {
            self::markTestSkipped('ffmpeg is not installed.');
        }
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
            (new \Imagick())->readImageBlob($pdf);
        } catch (\ImagickException $exception) {
            self::markTestSkipped('ImageMagick cannot write or read PDF files (Ghostscript delegate or security policy): '.$exception->getMessage());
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

    public function testDeletingAnswerKeepsDocumentSharedWithAnotherAnswer(): void
    {
        $document = $this->attachToAnswer($this->createAttachment());
        $id = $document->getId();
        $path = (string) $document->getMountPath();
        [$first, $second] = $this->answerIds($document);

        $this->removeAndClear(CustomFormAnswer::class, $first);
        self::assertNotNull($this->em()->find(Document::class, $id));
        self::assertTrue($this->storage()->fileExists($path));

        $this->removeAndClear(CustomFormAnswer::class, $second);
        self::assertNull($this->em()->find(Document::class, $id));
        self::assertFalse($this->storage()->fileExists($path));
    }

    public function testDeletingAnswerKeepsDocumentUsedByNodeSource(): void
    {
        $document = $this->createAttachment();
        $source = $this->createSource();
        $source->addDocumentsByFields((new NodesSourcesDocuments($source, $this->em()->find(Document::class, $document->getId())))->setFieldName('images'));
        $this->em()->flush();
        $this->em()->clear();

        $this->removeAndClear(CustomFormAnswer::class, $this->answerIds($document)[0]);

        self::assertNotNull($this->em()->find(Document::class, $document->getId()));
        self::assertTrue($this->storage()->fileExists((string) $document->getMountPath()));
    }

    public function testDeletingCustomFormOnlyDeletesDocumentsOfItsAnswers(): void
    {
        $own = $this->createAttachment();
        $customForm = $this->attachmentOwner($own, CustomForm::class);
        self::assertInstanceOf(CustomForm::class, $customForm);
        $customFormId = (int) $customForm->getId();
        // Two answers of the same form share a document, a third document is shared with another form.
        $ownId = $this->attachToAnswer($own, $customFormId)->getId();
        $sharedId = $this->attachToAnswer($this->createAttachment(), $customFormId)->getId();

        $this->removeAndClear(CustomForm::class, $customFormId);

        self::assertNull($this->em()->find(Document::class, $ownId));
        self::assertNotNull($this->em()->find(Document::class, $sharedId));
    }

    public function testDeletingAnswerKeepsAThumbnailAttachedToAnotherAnswer(): void
    {
        $attachmentId = (int) $this->createAttachment()->getId();
        $otherId = (int) $this->createAttachment()->getId();
        $attachment = $this->em()->find(Document::class, $attachmentId);
        self::assertInstanceOf(Document::class, $attachment);
        $this->em()->find(Document::class, $otherId)?->setOriginal($attachment);
        $this->em()->flush();
        $this->em()->clear();

        $this->removeAndClear(CustomFormAnswer::class, $this->answerIds($attachment)[0]);

        self::assertNull($this->em()->find(Document::class, $attachmentId));
        self::assertTrue($this->em()->find(Document::class, $otherId)?->isCustomFormAttachment());
    }

    public function testDeletingAnswerDeletesAttachmentThumbnail(): void
    {
        $attachment = $this->createAttachment();
        $thumbnail = $this->createPublicDocument('<p>thumbnail '.uniqid().'</p>');
        $thumbnail->setOriginal($this->em()->find(Document::class, $attachment->getId()));
        $this->em()->flush();
        $this->em()->clear();
        $path = (string) $thumbnail->getMountPath();

        $this->removeAndClear(CustomFormAnswer::class, $this->answerIds($attachment)[0]);

        self::assertNull($this->em()->find(Document::class, $attachment->getId()));
        self::assertNull($this->em()->find(Document::class, $thumbnail->getId()));
        self::assertFalse($this->storage()->fileExists($path));
    }

    /**
     * A copy of the previous file would have no link with the answer: neither its rights nor its deletion.
     */
    public function testAdjustingAnAttachmentKeepsNoCopy(): void
    {
        $attachment = $this->em()->find(Document::class, $this->createAttachment()->getId());
        self::assertInstanceOf(Document::class, $attachment);
        $this->client->loginUser($this->createUser([...self::DOCUMENTS_ROLES, 'ROLE_ACCESS_CUSTOMFORMS']), 'main');
        $rawId = $this->addRawDocument($attachment);
        // The form of the page comes from another document.
        $count = 1 + (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM documents');

        $this->adjust($attachment);

        $this->em()->clear();
        $stored = $this->em()->find(Document::class, $attachment->getId());
        self::assertNotNull($stored);
        $this->folders[] = (string) $stored->getFolder();
        self::assertTrue($stored->isCustomFormAttachment());
        self::assertSame('%PDF-1.4 adjusted', $this->storage()->read((string) $stored->getMountPath()));
        self::assertNull($stored->getRawDocument());
        // The raw document of the previous file is deleted with it.
        self::assertFalse($this->documentExists($rawId));
        self::assertSame($count - 1, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM documents'));
    }

    public function testAdjustingAnOrdinaryDocumentKeepsACopy(): void
    {
        $document = $this->em()->find(Document::class, $this->createPublicDocument('%PDF-1.4 '.uniqid())->getId());
        self::assertInstanceOf(Document::class, $document);
        $this->client->loginUser($this->createUser(self::DOCUMENTS_ROLES), 'main');
        $rawId = $this->addRawDocument($document);

        $this->adjust($document);

        self::assertResponseIsSuccessful();
        $this->em()->clear();
        $copy = $this->em()->find(Document::class, $rawId)?->getDownscaledDocument();
        self::assertInstanceOf(Document::class, $copy);
        self::assertStringStartsWith('original_', $copy->getFilename());
        $this->created[] = [Document::class, (int) $copy->getId()];
        $this->folders[] = (string) $this->em()->find(Document::class, $document->getId())?->getFolder();
    }

    /**
     * @testWith ["/rz-admin/documents/delete/%d"]
     *           ["/rz-admin/documents/bulk-delete?documents%%5B%%5D=%d"]
     */
    public function testDeletingAnAttachmentDeletesItsThumbnails(string $uri): void
    {
        $attachment = $this->createAttachment();
        $private = $this->createPrivateDocument();
        $public = $this->createPublicDocument('<p>thumbnail '.uniqid().'</p>');
        foreach ([$private, $public] as $thumbnail) {
            $thumbnail->setOriginal($this->em()->find(Document::class, $attachment->getId()));
        }
        // Even used by a page: kept without original, it would be readable without the right to read the answer.
        $source = $this->createSource();
        $source->addDocumentsByFields((new NodesSourcesDocuments($source, $this->em()->find(Document::class, $private->getId())))->setFieldName('images'));
        $this->em()->flush();
        $paths = [(string) $private->getMountPath(), (string) $public->getMountPath()];
        $this->client->loginUser($this->createUser([...self::DOCUMENTS_ROLES, 'ROLE_ACCESS_DOCUMENTS_DELETE', 'ROLE_ACCESS_CUSTOMFORMS']), 'main');

        $this->client->submit($this->client->request('GET', sprintf($uri, $attachment->getId()))->filter('#main-content form')->form());

        self::assertResponseRedirects();
        foreach ([$attachment, $private, $public] as $document) {
            self::assertFalse($this->documentExists((int) $document->getId()));
        }
        foreach ($paths as $path) {
            self::assertFalse($this->storage()->fileExists($path));
        }
    }

    public function testDeletingAnAttachmentWithItsThumbnailInTheSameSelection(): void
    {
        $attachment = $this->createAttachment();
        $thumbnail = $this->createPrivateDocument();
        $thumbnail->setOriginal($this->em()->find(Document::class, $attachment->getId()));
        $other = $this->createPrivateDocument();
        $this->em()->flush();
        $ids = array_map(static fn (Document $document): int => (int) $document->getId(), [$attachment, $thumbnail, $other]);
        $this->client->loginUser($this->createUser([...self::DOCUMENTS_ROLES, 'ROLE_ACCESS_DOCUMENTS_DELETE', 'ROLE_ACCESS_CUSTOMFORMS']), 'main');

        $this->client->submit($this->client->request('GET', '/rz-admin/documents/bulk-delete?'.http_build_query(['documents' => $ids]))->filter('#main-content form')->form());

        self::assertResponseRedirects();
        foreach ($ids as $id) {
            self::assertFalse($this->documentExists($id));
        }
    }

    /**
     * @testWith ["/rz-admin/documents/delete/%d"]
     *           ["/rz-admin/documents/bulk-delete?documents%%5B%%5D=%d"]
     */
    public function testDeletingAnAttachmentKeepsAThumbnailUsedByAPage(string $uri): void
    {
        $attachment = $this->createAttachment();
        $thumbnail = $this->createPublicDocument('<p>thumbnail '.uniqid().'</p>');
        $source = $this->createSource();
        $thumbnail = $this->em()->find(Document::class, $thumbnail->getId());
        self::assertInstanceOf(Document::class, $thumbnail);
        $thumbnail->setOriginal($this->em()->find(Document::class, $attachment->getId()));
        $source->addDocumentsByFields((new NodesSourcesDocuments($source, $thumbnail))->setFieldName('images'));
        $this->em()->flush();
        $this->em()->clear();
        $this->client->loginUser($this->createUser([...self::DOCUMENTS_ROLES, 'ROLE_ACCESS_DOCUMENTS_DELETE', 'ROLE_ACCESS_CUSTOMFORMS']), 'main');

        $this->client->submit($this->client->request('GET', sprintf($uri, $attachment->getId()))->filter('#main-content form')->form());

        self::assertResponseRedirects();
        self::assertFalse($this->documentExists((int) $attachment->getId()));
        self::assertTrue($this->documentExists((int) $thumbnail->getId()));
        self::assertTrue($this->storage()->fileExists((string) $thumbnail->getMountPath()));
    }

    public function testDeletingAnOrdinaryDocumentKeepsItsThumbnail(): void
    {
        $document = $this->createPrivateDocument();
        $thumbnail = $this->createPublicDocument('<p>thumbnail '.uniqid().'</p>');
        $thumbnail->setOriginal($document);
        $this->em()->flush();
        $this->client->loginUser($this->createUser([...self::DOCUMENTS_ROLES, 'ROLE_ACCESS_DOCUMENTS_DELETE']), 'main');

        $this->client->submit($this->client->request('GET', '/rz-admin/documents/delete/'.$document->getId())->filter('#main-content form')->form());

        self::assertResponseRedirects();
        self::assertTrue($this->documentExists((int) $thumbnail->getId()));
    }

    private function documentExists(int $id): bool
    {
        return false !== $this->em()->getConnection()->fetchOne('SELECT id FROM documents WHERE id = ?', [$id]);
    }

    /**
     * @return int id of the raw document
     */
    private function addRawDocument(Document $document): int
    {
        $raw = $this->createPrivateDocument(filename: 'raw.pdf');
        $raw->setRaw(true);
        $document->setRawDocument($raw);
        $this->em()->flush();

        return (int) $raw->getId();
    }

    private function adjust(Document $document): void
    {
        $path = sys_get_temp_dir().'/'.uniqid('cf_adjust_').'.pdf';
        file_put_contents($path, '%PDF-1.4 adjusted');
        // The page of a private image needs its public URL: the form is taken from a public one.
        $public = $this->createPublicDocument('%PDF-1.4 '.uniqid());
        $public->setMimeType('image/png')->setImageWidth(800)->setImageHeight(600);
        $this->em()->flush();
        $form = $this->client->request('GET', '/rz-admin/documents/adjust/'.$public->getId())->filter('form[name="form"]')->form();
        $form['form[editDocument]']->upload($path);
        $this->client->request('POST', '/rz-admin/documents/adjust/'.$document->getId(), $form->getPhpValues(), $form->getPhpFiles());
    }

    public function testPruneKeepsDocumentsStillUsedByRecentAnswers(): void
    {
        $shared = $this->createAttachment();
        $customForm = $this->attachmentOwner($shared, CustomForm::class);
        self::assertInstanceOf(CustomForm::class, $customForm);
        $customFormId = (int) $customForm->getId();
        $oldAnswerId = $this->answerIds($shared)[0];
        // Also attached to a recent answer.
        $sharedId = $this->attachToAnswer($shared, $customFormId)->getId();
        // Prune still deletes the public documents of old answers.
        $legacy = $this->attachToAnswer($this->createPublicDocument('<p>legacy '.uniqid().'</p>'), $customFormId);
        $legacyId = $legacy->getId();
        foreach ([$oldAnswerId, $this->answerIds($legacy)[0]] as $answerId) {
            $this->em()->find(CustomFormAnswer::class, $answerId)?->setSubmittedAt(new \DateTime('-2 days'));
        }
        $this->em()->find(CustomForm::class, $customFormId)?->setRetentionTime('P1D');
        $this->em()->flush();
        $this->em()->clear();

        $tester = new CommandTester((new Application(self::$kernel))->find('custom-form-answer:prune'));
        $tester->execute([], ['interactive' => false]);
        $tester->assertCommandIsSuccessful();
        $this->em()->clear();

        self::assertNull($this->em()->find(CustomFormAnswer::class, $oldAnswerId));
        self::assertNotNull($this->em()->find(Document::class, $sharedId));
        self::assertNull($this->em()->find(Document::class, $legacyId));
    }

    /**
     * @return list<int>
     */
    private function answerIds(Document $document): array
    {
        $document = $this->em()->find(Document::class, $document->getId());
        self::assertInstanceOf(Document::class, $document);

        return array_values($document->getCustomFormFieldAttributes()
            ->map(fn (CustomFormFieldAttribute $attribute): int => (int) $attribute->getCustomFormAnswer()->getId())
            ->toArray());
    }

    /**
     * @param class-string $class
     */
    private function removeAndClear(string $class, int $id): void
    {
        $entity = $this->em()->find($class, $id);
        self::assertNotNull($entity);
        $this->em()->remove($entity);
        $this->em()->flush();
        $this->em()->clear();
    }

    private function createSource(): NodesSources
    {
        $container = static::getContainer();
        $nodeType = $container->get(NodeTypes::class)->get('Page');
        $translation = $container->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($nodeType);
        self::assertNotNull($translation);

        $source = $container->get(UniqueNodeGenerator::class)->generate(nodeType: $nodeType, translation: $translation);
        $this->em()->flush();
        $this->created[] = [Node::class, (int) $source->getNode()->getId()];

        return $source;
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

    private function attachToAnswer(Document $document, ?int $customFormId = null): Document
    {
        $customForm = null !== $customFormId ? $this->em()->find(CustomForm::class, $customFormId) : $this->createCustomForm();
        self::assertInstanceOf(CustomForm::class, $customForm);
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
