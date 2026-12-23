<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Helper\ActorTrait;
use App\Tests\Helper\DoctrineTrait;
use App\Tests\Helper\EffectsCollectorTrait;
use League\Flysystem\FilesystemOperator;
use RZ\Roadiz\CoreBundle\Document\DocumentEmbedder;
use RZ\Roadiz\CoreBundle\Document\DocumentUploader;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use RZ\Roadiz\Documents\Events\DocumentCreatedEvent;
use RZ\Roadiz\Documents\Events\DocumentInFolderEvent;
use RZ\Roadiz\Documents\Tests\MockDownloadedFile;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * DocumentUploader and DocumentEmbedder vote for an explicit actor, check without any effect, reuse an existing
 * document only when the actor may read it, detect the MIME type from the content, dispatch DocumentCreatedEvent
 * for created documents only, and delete the stored file when the transaction rolls back.
 */
final class DocumentUploaderTest extends WebTestCase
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
        $this->prefix = 'du-'.substr(md5(uniqid('', true)), 0, 10);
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
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }

        parent::tearDown();
    }

    public function testUploadDetectsTheMimeTypeAndDispatchesInsideTransaction(): void
    {
        $connection = $this->em()->getConnection();
        $seen = [];
        static::getContainer()->get('event_dispatcher')->addListener(
            DocumentCreatedEvent::class,
            function () use ($connection, &$seen): void {
                $seen[] = $connection->isTransactionActive();
            }
        );

        $document = $this->upload($this->actor(self::ROLES), $this->file('image.png', base64_decode(self::PNG).$this->prefix, 'text/plain'));

        self::assertSame([true], $seen);
        self::assertSame('image/png', $document->getMimeType(), 'Detected from the content, not declared.');
        self::assertTrue($this->storage()->fileExists((string) $document->getMountPath()));
    }

    public function testSvgRules(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script><rect width="1" height="1"/></svg>';

        $document = $this->upload(Actor::system(), $this->file('icon.svg', $svg, 'text/plain'));
        self::assertSame('image/svg+xml', $document->getMimeType());
        self::assertStringNotContainsString('script', $this->storage()->read((string) $document->getMountPath()));

        $document = $this->upload(Actor::system(), $this->file('fake.png', $svg.' ', 'image/png'));
        self::assertSame('image/svg+xml', $document->getMimeType(), 'Recognized by its content.');
        self::assertStringNotContainsString('script', $this->storage()->read((string) $document->getMountPath()));
    }

    public function testCheckHasNoEffectAndRefusesForbiddenTypes(): void
    {
        $actor = $this->actor(self::ROLES, readOnly: true);
        $file = $this->file('page.png', base64_decode(self::PNG).$this->prefix);
        $created = self::collectEvents(DocumentCreatedEvent::class);

        $result = $this->uploader()->check($actor, $file);
        self::assertTrue($result->isValid());
        self::assertSame(['documents/new' => ['from' => null, 'to' => 'page.png']], $result->changes);
        self::assertFileExists($file->getPathname());
        self::assertCount(0, $created);

        $result = $this->uploader()->check($actor, $this->file('shell.php.png', 'x'));
        self::assertFalse($result->isValid());
        self::assertSame('document.type_not_allowed', $result->violations->get(0)->getMessageTemplate());
        try {
            $this->uploader()->upload(Actor::system(), $this->file('shell.php.png', 'x'));
            self::fail('A forbidden type must be refused.');
        } catch (ValidationFailedException) {
        }
    }

    public function testSvgThatCannotBeSanitizedIsAViolation(): void
    {
        $count = (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM documents');
        $file = $this->file('image.png', self::UNSAFE_SVG, 'image/png');

        $violation = $this->uploader()->check($this->actor(self::ROLES, readOnly: true), $file)->violations->get(0);
        self::assertSame(['file', 'document.type_not_allowed', ['%extension%' => 'svg']], [$violation->getPropertyPath(), $violation->getMessageTemplate(), $violation->getParameters()]);
        self::assertSame(self::UNSAFE_SVG, file_get_contents($file->getPathname()));
        try {
            $this->uploader()->upload(Actor::system(), $file);
            self::fail('The file cannot be sanitized.');
        } catch (ValidationFailedException) {
        }

        $this->login(self::ROLES);
        $this->client->request('POST', '/rz-admin/documents/upload/json', ['_token' => $this->ajaxToken()], [
            'form' => ['attachment' => $this->file('image.svg', self::UNSAFE_SVG)],
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame($count, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM documents'));
    }

    public function testReadOnlyAndUngrantedActorsAreRefused(): void
    {
        $folder = $this->createFolder();
        try {
            $this->uploader()->upload($this->actor(self::ROLES, readOnly: true), $this->file('a.png', base64_decode(self::PNG)));
            self::fail('A read-only actor must not upload.');
        } catch (ReadOnlyActorException) {
            $this->addToAssertionCount(1);
        }
        try {
            $this->uploader()->check($this->actor(['ROLE_BACKEND_USER']), $this->file('a.png', base64_decode(self::PNG)), $folder);
            self::fail('The upload must be denied.');
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
        }
    }

    public function testDuplicateIsReusedWithoutCreatedEvent(): void
    {
        $content = $this->prefix.' unique content';
        $first = $this->upload(Actor::system(), $this->file('a.txt', $content));
        $folder = $this->createFolder();
        $created = self::collectEvents(DocumentCreatedEvent::class);
        $inFolder = self::collectEvents(DocumentInFolderEvent::class);
        $file = $this->file('b.txt', $content);

        $check = $this->uploader()->check($this->actor(self::ROLES), $file, $folder);
        self::assertCount(1, $check->warnings);
        $reused = $this->uploader()->upload($this->actor(self::ROLES), $file, $folder);

        self::assertSame($first->getId(), $reused->getId());
        self::assertCount(0, $created);
        self::assertCount(1, $inFolder);
        self::assertFileDoesNotExist($file->getPathname());

        $first->setPrivate(true);
        $this->em()->flush();
        $duplicate = $this->upload(Actor::system(), $this->file('c.txt', $content));
        self::assertNotSame($first->getId(), $duplicate->getId(), 'A private document is never reused.');
    }

    public function testRolledBackUploadDeletesTheStoredFile(): void
    {
        $path = null;
        try {
            $this->runner()->run(function () use (&$path): void {
                $document = $this->uploader()->upload(Actor::system(), $this->file('rollback.png', base64_decode(self::PNG).$this->prefix));
                $path = $document->getMountPath();
                self::assertTrue($this->storage()->fileExists((string) $path));
                throw new \RuntimeException('Operation failed after the upload');
            });
            self::fail('The run must fail.');
        } catch (\RuntimeException) {
        }
        static::getContainer()->get('doctrine')->resetManager();

        self::assertNotNull($path);
        self::assertFalse($this->storage()->fileExists($path));
    }

    public function testEmbedReusesAnExistingMediaWithoutNetwork(): void
    {
        $url = 'https://www.youtube.com/watch?v=dfl'.substr($this->prefix, 3);
        $existing = new Document();
        $existing->setEmbedId($url);
        $existing->setEmbedPlatform('youtube');
        $existing->setFilename($this->prefix.'.jpg');
        $this->em()->persist($existing);
        $this->em()->flush();
        $this->created[] = [Document::class, (int) $existing->getId()];
        $folder = $this->createFolder();
        $created = self::collectEvents(DocumentCreatedEvent::class);
        $inFolder = self::collectEvents(DocumentInFolderEvent::class);

        $check = $this->embedder()->check($this->actor(self::ROLES), $url, $folder);
        self::assertCount(1, $check->warnings);
        self::assertFalse($this->embedder()->check($this->actor(self::ROLES), 'https://example.com/video')->isValid());
        self::assertFalse($this->embedder()->check($this->actor(self::ROLES), 'not an url')->isValid());

        $documents = $this->embedder()->embed($this->actor(self::ROLES), $url, $folder);
        self::assertSame([$existing->getId()], array_map(fn (Document $document) => $document->getId(), $documents));
        self::assertCount(0, $created);
        self::assertCount(1, $inFolder);
    }

    /**
     * An imported file is refused as an upload, its violations are on the URL of the input.
     */
    public function testImportRefusesAFileTypeOnTheUrl(): void
    {
        MockDownloadedFile::$responses = [new MockResponse('<!DOCTYPE html><html><body><script>alert(1)</script></body></html>', [
            'primary_ip' => '93.184.216.34',
            'response_headers' => ['Content-Type: text/html'],
        ])];
        $count = (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM documents');

        try {
            $this->importer()->import(Actor::system(), 'https://93.184.216.34/page');
            self::fail('An HTML page must be refused.');
        } catch (ValidationFailedException $exception) {
            $violation = $exception->getViolations()->get(0);
            self::assertSame('url', $violation->getPropertyPath());
            self::assertSame('document.type_not_allowed', $violation->getMessageTemplate());
            self::assertSame('https://93.184.216.34/page', $violation->getInvalidValue());
        }
        self::assertSame($count, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM documents'));
    }

    public function testBackofficeUploadAnswersJson(): void
    {
        $this->login(self::ROLES);
        $token = $this->ajaxToken();

        $this->client->request('POST', '/rz-admin/documents/upload/json', ['_token' => $token], [
            'form' => ['attachment' => $this->file('bo.png', base64_decode(self::PNG).$this->prefix)],
        ]);
        self::assertResponseStatusCodeSame(201);
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($data);
        $document = $this->em()->find(Document::class, $data['document']['id'] ?? 0);
        self::assertInstanceOf(Document::class, $document);
        $this->created[] = [Document::class, (int) $document->getId()];

        $this->client->request('POST', '/rz-admin/documents/upload/json', ['_token' => $token], [
            'form' => ['attachment' => $this->file('bo.php.png', 'x')],
        ]);
        self::assertResponseStatusCodeSame(422);
    }

    private function upload(Actor $actor, UploadedFile $file, ?Folder $folder = null): Document
    {
        $document = $this->uploader()->upload($actor, $file, $folder);
        $this->created[] = [Document::class, (int) $document->getId()];

        return $document;
    }

    private function file(string $name, string $content, ?string $declaredType = null): UploadedFile
    {
        $path = sys_get_temp_dir().'/'.uniqid('upload_test_');
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, $declaredType, null, true);
    }

    private function createFolder(): Folder
    {
        $folder = new Folder();
        $folder->setFolderName($this->prefix.'-'.uniqid());
        $this->em()->persist($folder);
        $this->em()->flush();
        $this->created[] = [Folder::class, (int) $folder->getId()];

        return $folder;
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

    private function ajaxToken(): string
    {
        $this->client->request('GET', '/rz-admin');
        self::assertResponseIsSuccessful();
        preg_match("/ajaxToken['\"]?\s*:\s*'([^']+)'/", (string) $this->client->getResponse()->getContent(), $matches);
        self::assertArrayHasKey(1, $matches);

        return $matches[1];
    }

    private function uploader(): DocumentUploader
    {
        return static::getContainer()->get(DocumentUploader::class);
    }

    /**
     * The uploader of the container, downloading through MockDownloadedFile.
     */
    private function importer(): DocumentUploader
    {
        $uploader = $this->uploader();
        $class = new \ReflectionClass($uploader);
        $importer = $class->newInstanceWithoutConstructor();
        foreach ($class->getProperties() as $property) {
            $property->setValue($importer, 'downloadedFileClass' === $property->getName() ? MockDownloadedFile::class : $property->getValue($uploader));
        }

        return $importer;
    }

    private function embedder(): DocumentEmbedder
    {
        return static::getContainer()->get(DocumentEmbedder::class);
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
