<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemOperator;
use RZ\Roadiz\CoreBundle\Captcha\CaptchaServiceInterface;
use RZ\Roadiz\CoreBundle\Captcha\NullCaptchaService;
use RZ\Roadiz\CoreBundle\CustomForm\CustomFormHelperFactory;
use RZ\Roadiz\CoreBundle\Document\DocumentFactory;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\Documents\DownloadedFile;
use RZ\Roadiz\Documents\Exceptions\DocumentTypeNotAllowedException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;

/**
 * Uploaded file names are stored transliterated to ASCII: forbidden extensions
 * must be refused on the stored name too, on every upload path.
 */
final class DocumentStoredExtensionTest extends WebTestCase
{
    private KernelBrowser $client;

    /** @var list<string> stored file names of the documents this test may have created */
    private array $storedNames = [];
    /** @var list<string> */
    private array $tmpFiles = [];
    /** @var list<array{class-string, int}> */
    private array $created = [];
    private ?string $customFormFolderPath = null;
    private bool $customFormsFolderExisted = true;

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
        // Removing a document deletes its file and empty folder (DocumentLifeCycleSubscriber).
        foreach ($em->getRepository(Document::class)->findBy(['filename' => $this->storedNames]) as $document) {
            $em->remove($document);
        }
        $em->flush();
        if (null !== $this->customFormFolderPath) {
            $folderRepository = $em->getRepository(Folder::class);
            $folders = [$folderRepository->findOneByFolderName(basename($this->customFormFolderPath))];
            if (!$this->customFormsFolderExisted) {
                $folders[] = $folderRepository->findOneByFolderName('custom_forms');
            }
            foreach (array_filter($folders) as $folder) {
                $em->remove($folder);
                $em->flush();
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
    public static function forbiddenExtensionProvider(): iterable
    {
        yield 'dotted p' => ["ph\u{1E57}"];
        yield 'fullwidth' => ["\u{FF50}\u{FF48}\u{FF50}"];
        yield 'uppercase' => ['PHP'];
    }

    /**
     * @dataProvider forbiddenExtensionProvider
     */
    public function testDocumentFactoryRefusesForbiddenStoredExtension(string $extension): void
    {
        $file = $this->createUploadedFile($extension);

        $refused = false;
        try {
            $this->documentFactory()->setFile($file)->getDocument();
            $this->em()->flush();
        } catch (DocumentTypeNotAllowedException) {
            $refused = true;
        }

        self::assertTrue($refused, 'A file stored with a forbidden extension must be refused.');
        self::assertSame(0, $this->countStoredDocuments());
    }

    public function testDocumentFactoryAcceptsJpg(): void
    {
        $document = $this->documentFactory()->setFile($this->createUploadedFile('jpg'))->getDocument();
        $this->em()->flush();

        self::assertInstanceOf(Document::class, $document);
        self::assertSame(1, $this->countStoredDocuments());
        self::assertTrue($this->storage()->fileExists((string) $document->getMountPath()));
    }

    public function testDocumentFactoryRefusesOrSanitizesLookAlikeSvg(): void
    {
        $file = $this->createUploadedFile("\u{017F}vg", '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script><rect width="1" height="1"/></svg>', 'application/octet-stream');

        try {
            $document = $this->documentFactory()->setFile($file)->getDocument();
            $this->em()->flush();
        } catch (DocumentTypeNotAllowedException) {
            self::assertSame(0, $this->countStoredDocuments());

            return;
        }

        self::assertInstanceOf(Document::class, $document);
        self::assertStringEndsWith('.svg', $document->getFilename());
        $stored = $this->storage()->read((string) $document->getMountPath());
        self::assertStringNotContainsString('<script', $stored);
        self::assertStringContainsString('<svg', $stored);
    }

    public function testFileReplacementRefusesForbiddenStoredExtension(): void
    {
        $document = $this->documentFactory()->setFile($this->createUploadedFile('jpg'))->getDocument();
        $this->em()->flush();
        self::assertInstanceOf(Document::class, $document);
        $originalPath = (string) $document->getMountPath();

        $refused = false;
        try {
            $this->documentFactory()->setFile($this->createUploadedFile("ph\u{1E57}"))->updateDocument($document);
            $this->em()->flush();
        } catch (DocumentTypeNotAllowedException) {
            $refused = true;
        }

        self::assertTrue($refused, 'Replacing a file with a forbidden stored extension must be refused.');
        self::assertTrue($this->storage()->fileExists($originalPath));
        self::assertSame(1, $this->countStoredDocuments());
    }

    public function testBackofficeUploadRefusesForbiddenStoredExtension(): void
    {
        $this->uploadInBackoffice($this->createUploadedFile("\u{FF50}\u{FF48}\u{FF50}"));

        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->countStoredDocuments());
    }

    public function testBackofficeUploadAcceptsJpg(): void
    {
        $this->uploadInBackoffice($this->createUploadedFile('jpg'));

        self::assertResponseStatusCodeSame(201);
        self::assertSame(1, $this->countStoredDocuments());
    }

    public function testCustomFormDoesNotStoreForbiddenStoredExtension(): void
    {
        $answer = $this->submitCustomForm($this->createUploadedFile("ph\u{1E57}"));

        self::assertNotNull($answer->getId(), 'The answer itself is still saved.');
        self::assertSame(0, $this->countStoredDocuments());
    }

    private function uploadInBackoffice(UploadedFile $file): void
    {
        $this->client->loginUser($this->createUser(), 'main');
        $this->client->request('GET', '/rz-admin');
        self::assertResponseIsSuccessful();
        preg_match("/ajaxToken['\"]?\s*:\s*'([^']+)'/", (string) $this->client->getResponse()->getContent(), $matches);
        self::assertArrayHasKey(1, $matches, 'ajaxToken must be present in the rendered dashboard');

        $this->client->request(
            'POST',
            '/rz-admin/documents/upload/json',
            ['_token' => $matches[1]],
            ['form' => ['attachment' => $file]],
            ['HTTP_ACCEPT' => 'application/json', 'HTTP_X-Requested-With' => 'XMLHttpRequest']
        );
    }

    private function submitCustomForm(UploadedFile $file): CustomFormAnswer
    {
        $em = $this->em();
        $this->customFormsFolderExisted = null !== $em->getRepository(Folder::class)->findOneByFolderName('custom_forms');

        $customForm = new CustomForm();
        $customForm->setName(uniqid('stored-ext-'));
        $customForm->setDisplayName('Stored extension test');
        $field = new CustomFormField();
        $field->setLabel('attachment');
        $field->setType(FieldType::DOCUMENTS_T);
        $field->setCustomForm($customForm);
        $em->persist($customForm);
        $em->persist($field);
        $em->flush();
        $this->created[] = [CustomForm::class, (int) $customForm->getId()];
        $this->customFormFolderPath = 'custom_forms/'.
            $customForm->getCreatedAt()?->format('Ymd').'_'.
            \mb_substr((string) $customForm->getDisplayName(), 0, 30);

        // Captcha depends on the local environment, and is not what this test is about.
        static::getContainer()->set(CaptchaServiceInterface::class, new NullCaptchaService());
        $helper = static::getContainer()->get(CustomFormHelperFactory::class)->createHelper($customForm);
        $form = $helper->getForm(new Request(), false, false);
        $form->submit([$field->getName() => [$file]]);
        self::assertTrue($form->isValid(), (string) $form->getErrors(true));

        return $helper->parseAnswerFormData($form, null, '127.0.0.1');
    }

    /**
     * Unique content, so the factory never serves an already stored document with the same hash.
     */
    private function createUploadedFile(string $extension, ?string $content = null, string $mimeType = 'image/jpeg'): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'stored_ext_test_');
        $this->tmpFiles[] = $path;
        if (null === $content) {
            $image = imagecreatetruecolor(2, 2);
            imagejpeg($image, $path);
            file_put_contents($path, uniqid('', true), FILE_APPEND);
        } else {
            file_put_contents($path, $content."\n<!-- ".uniqid('', true).' -->');
        }

        $filename = uniqid('stored_ext_test_').'.'.$extension;
        $this->storedNames[] = DownloadedFile::sanitizeFilename($filename);

        return new UploadedFile($path, $filename, $mimeType, null, true);
    }

    private function createUser(): User
    {
        $user = new User();
        $user->setUsername('stored-ext-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_BACKEND_USER', 'ROLE_ACCESS_DOCUMENTS']);
        $user->setEnabled(true);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = [User::class, (int) $user->getId()];

        return $user;
    }

    private function countStoredDocuments(): int
    {
        return \count($this->em()->getRepository(Document::class)->findBy(['filename' => $this->storedNames]));
    }

    private function documentFactory(): DocumentFactory
    {
        return static::getContainer()->get(DocumentFactory::class);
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
