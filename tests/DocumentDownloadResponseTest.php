<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use League\Flysystem\FilesystemOperator;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Role;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Back-office document downloads must never render a document able to run
 * scripts (HTML, SVG, XML…) on the back-office origin.
 */
final class DocumentDownloadResponseTest extends WebTestCase
{
    private const PNG = "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89\x00\x00\x00\rIDATx\x9cc\xf8\x0f\x00\x00\x01\x01\x00\x05\x18\xd8N\x00\x00\x00\x00IEND\xaeB`\x82";
    private const PDF = "%PDF-1.4\n1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n2 0 obj << /Type /Pages /Kids [] /Count 0 >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";

    private KernelBrowser $client;
    /** @var list<string> */
    private array $folders = [];
    /** @var list<Document|User|Role> */
    private array $entities = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
    }

    protected function tearDown(): void
    {
        $this->service(ManagerRegistry::class)->resetManager();
        $em = $this->em();
        foreach (array_reverse($this->entities) as $entity) {
            $managed = $em->find($entity::class, $entity->getId());
            if (null !== $managed) {
                $em->remove($managed);
                $em->flush();
            }
        }
        foreach ($this->folders as $folder) {
            if ($this->storage()->directoryExists('private://' . $folder)) {
                $this->storage()->deleteDirectory('private://' . $folder);
            }
        }

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function activeDocumentProvider(): iterable
    {
        $routes = ['download' => '/rz-admin/documents/download/', 'inline' => '/rz-admin/documents/download-inline/'];
        foreach ($routes as $routeName => $route) {
            yield $routeName . ' html' => [$route, 'page.html', '<!DOCTYPE html><html><body><script>document.title="x"</script></body></html>'];
            yield $routeName . ' svg' => [$route, 'image.svg', '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"><script>document.title="x"</script></svg>'];
            yield $routeName . ' xml' => [$route, 'data.xml', '<?xml version="1.0"?><root/>'];
            yield $routeName . ' html content with txt name' => [$route, 'notes.txt', '<!DOCTYPE html><html><body><script>document.title="x"</script></body></html>'];
        }
    }

    /**
     * @dataProvider activeDocumentProvider
     */
    public function testActiveDocumentIsServedAsSandboxedAttachment(string $route, string $filename, string $content): void
    {
        $document = $this->createDocument($filename, $content);
        $this->client->loginUser($this->createUser(), 'main');

        $this->client->request('GET', $route . $document->getId());
        $response = $this->client->getResponse();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringStartsWith('attachment', (string) $response->headers->get('Content-Disposition'));
        self::assertSame('sandbox', $response->headers->get('Content-Security-Policy'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function passiveDocumentProvider(): iterable
    {
        yield 'pdf' => ['doc.pdf', self::PDF, 'application/pdf'];
        yield 'png' => ['image.png', self::PNG, 'image/png'];
    }

    /**
     * @dataProvider passiveDocumentProvider
     */
    public function testPassiveDocumentStaysInline(string $filename, string $content, string $contentType): void
    {
        $document = $this->createDocument($filename, $content);
        $this->client->loginUser($this->createUser(), 'main');

        $this->client->request('GET', '/rz-admin/documents/download-inline/' . $document->getId());
        $response = $this->client->getResponse();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame($contentType, $response->headers->get('Content-Type'));
        self::assertNull($response->headers->get('Content-Disposition'));
    }

    private function createDocument(string $filename, string $content): Document
    {
        // Stored directly (DocumentFactory refuses active extensions), in a unique private folder.
        $folder = hash('crc32b', uniqid('download_test_', true));
        $this->folders[] = $folder;
        $document = new Document();
        $document->setFilename($filename);
        $document->setFolder($folder);
        $document->setMimeType('text/plain');
        $document->setPrivate(true);
        $this->storage()->write((string) $document->getMountPath(), $content);
        $this->em()->persist($document);
        $this->em()->flush();
        $this->entities[] = $document;

        return $document;
    }

    private function createUser(): User
    {
        $em = $this->em();
        $user = new User();
        $user->setUsername(uniqid('doc-download-'));
        $user->setEmail($user->getUsername() . '@test.test');
        $user->setPassword('not-used');
        $user->setEnabled(true);
        $roleRepository = $em->getRepository(Role::class);
        foreach (['ROLE_BACKEND_USER', 'ROLE_ACCESS_DOCUMENTS'] as $roleName) {
            if (0 === $roleRepository->countByName($roleName)) {
                // Role created on demand: remove it afterwards.
                $this->entities[] = $roleRepository->findOneByName($roleName);
            }
            $user->addRoleEntity($roleRepository->findOneByName($roleName));
        }
        $em->persist($user);
        $em->flush();
        $this->entities[] = $user;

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
