<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\CustomForm\CustomFormHelperFactory;
use RZ\Roadiz\CoreBundle\Document\DocumentFactory;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\Role;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\Documents\Exceptions\DocumentTypeNotAllowedException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Transport\InMemoryTransport;

/**
 * Uploaded documents must never be stored with a web-executable file extension,
 * whatever the upload path (document factory, back-office, custom forms).
 */
final class DocumentUploadExtensionTest extends WebTestCase
{
    private KernelBrowser $client;

    /** @var list<string> */
    private array $filenames = [];
    /** @var list<string> */
    private array $tmpFiles = [];
    /** @var list<object> */
    private array $entities = [];
    private ?string $customFormFolderPath = null;
    private bool $customFormsFolderExisted = true;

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
        $doctrine = static::getContainer()->get('doctrine');
        $doctrine->resetManager();
        $em = $this->em();

        foreach (array_reverse($this->entities) as $entity) {
            $managed = $em->find($entity::class, $entity->getId());
            if (null !== $managed) {
                $em->remove($managed);
                $em->flush();
            }
        }
        if ([] !== $this->filenames) {
            foreach ($em->getRepository(Document::class)->findBy(['filename' => $this->filenames]) as $document) {
                $em->remove($document);
            }
            $em->flush();
        }
        if (null !== $this->customFormFolderPath) {
            $folderRepository = $em->getRepository(Folder::class);
            $folders = [$folderRepository->findOneByFolderName(basename($this->customFormFolderPath))];
            if (!$this->customFormsFolderExisted) {
                $folders[] = $folderRepository->findOneByFolderName('custom_forms');
            }
            foreach ($folders as $folder) {
                if (null !== $folder) {
                    $em->remove($folder);
                    $em->flush();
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
    public static function forbiddenExtensionProvider(): iterable
    {
        yield 'php' => ['php'];
        yield 'html' => ['html'];
        yield 'phtml' => ['phtml'];
    }

    /**
     * @dataProvider forbiddenExtensionProvider
     */
    public function testDocumentFactoryRejectsForbiddenExtension(string $extension): void
    {
        $file = $this->createUploadedFile($extension);

        $refused = false;
        try {
            $this->documentFactory()->setFile($file)->getDocument();
            $this->em()->flush();
        } catch (DocumentTypeNotAllowedException) {
            $refused = true;
        }

        self::assertTrue($refused, sprintf('A ".%s" upload must be refused.', $extension));
        self::assertSame(0, $this->countDocuments($file->getClientOriginalName()));
    }

    public function testDocumentFactoryAcceptsJpg(): void
    {
        $file = $this->createUploadedFile('jpg');

        $document = $this->documentFactory()->setFile($file)->getDocument();
        $this->em()->flush();

        self::assertInstanceOf(Document::class, $document);
        self::assertSame(1, $this->countDocuments($file->getClientOriginalName()));
        self::assertTrue(static::getContainer()->get('documents.storage')->fileExists($document->getMountPath()));
    }

    /**
     * @dataProvider forbiddenExtensionProvider
     */
    public function testBackofficeUploadRejectsForbiddenExtension(string $extension): void
    {
        $file = $this->createUploadedFile($extension);

        $this->uploadInBackoffice($file);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString(
            '"error"',
            (string) $this->client->getResponse()->getContent(),
            'Dropzone displays the "error" key of the JSON response.'
        );
        self::assertSame(0, $this->countDocuments($file->getClientOriginalName()));
    }

    public function testBackofficeUploadAcceptsJpg(): void
    {
        $file = $this->createUploadedFile('jpg');

        $this->uploadInBackoffice($file);

        self::assertResponseStatusCodeSame(201);
        self::assertSame(1, $this->countDocuments($file->getClientOriginalName()));
    }

    /**
     * @dataProvider forbiddenExtensionProvider
     */
    public function testCustomFormRejectsForbiddenExtension(string $extension): void
    {
        $file = $this->createUploadedFile($extension);

        $answer = $this->submitCustomForm($file);

        self::assertNotNull($answer->getId(), 'The answer itself is still saved.');
        self::assertSame(0, $this->countDocuments($file->getClientOriginalName()));
    }

    public function testCustomFormAcceptsJpg(): void
    {
        $file = $this->createUploadedFile('jpg');

        $this->submitCustomForm($file);

        self::assertSame(1, $this->countDocuments($file->getClientOriginalName()));
    }

    private function uploadInBackoffice(UploadedFile $file): void
    {
        $this->client->loginUser($this->createUser(), 'main');
        $this->client->request(
            'POST',
            '/rz-admin/documents/upload/json',
            [],
            ['form' => ['attachment' => $file]],
            ['HTTP_X-Requested-With' => 'XMLHttpRequest']
        );
    }

    private function submitCustomForm(UploadedFile $file): CustomFormAnswer
    {
        $em = $this->em();
        $this->customFormsFolderExisted = null !== $em->getRepository(Folder::class)->findOneByFolderName('custom_forms');

        $customForm = new CustomForm();
        $customForm->setName(uniqid('upload-test-'));
        $customForm->setDisplayName('Upload test');
        $field = new CustomFormField();
        $field->setLabel('attachment');
        $field->setType(FieldType::DOCUMENTS_T);
        $field->setCustomForm($customForm);
        $em->persist($customForm);
        $em->persist($field);
        $em->flush();
        $this->entities[] = $customForm;
        $this->customFormFolderPath = 'custom_forms/'.
            $customForm->getCreatedAt()->format('Ymd').'_'.
            \mb_substr($customForm->getDisplayName(), 0, 30);

        $helper = static::getContainer()->get(CustomFormHelperFactory::class)->createHelper($customForm);
        $form = $helper->getForm(new Request(), false, false);
        $form->submit([$field->getName() => [$file]]);
        self::assertTrue($form->isValid(), (string) $form->getErrors(true));

        return $helper->parseAnswerFormData($form, null, '127.0.0.1');
    }

    /**
     * Real JPEG content, so only the file name differs between cases. Unique bytes avoid
     * the factory serving an already stored document with the same hash.
     */
    private function createUploadedFile(string $extension): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'upload_test_');
        $this->tmpFiles[] = $path;
        $image = imagecreatetruecolor(2, 2);
        imagejpeg($image, $path);
        file_put_contents($path, uniqid('', true), FILE_APPEND);

        $filename = uniqid('upload_test_').'.'.$extension;
        $this->filenames[] = $filename;

        return new UploadedFile($path, $filename, 'image/jpeg', null, true);
    }

    private function createUser(): User
    {
        $em = $this->em();
        $user = new User();
        $user->setUsername(uniqid('upload-test-'));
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

    private function countDocuments(string $filename): int
    {
        return \count($this->em()->getRepository(Document::class)->findBy(['filename' => $filename]));
    }

    private function documentFactory(): DocumentFactory
    {
        return static::getContainer()->get(DocumentFactory::class);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }
}
