<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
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
        // Removing a document deletes its file and empty folder (DocumentLifeCycleSubscriber).
        foreach (array_reverse($this->created) as [$class, $id]) {
            $entity = $em->find($class, $id);
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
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
            yield $routeName.' html' => [$route, 'page.html', '<!DOCTYPE html><html><body><script>document.title="x"</script></body></html>'];
            yield $routeName.' svg' => [$route, 'image.svg', '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"><script>document.title="x"</script></svg>'];
            yield $routeName.' xml' => [$route, 'data.xml', '<?xml version="1.0"?><root/>'];
            yield $routeName.' html content with txt name' => [$route, 'notes.txt', '<!DOCTYPE html><html><body><script>document.title="x"</script></body></html>'];
        }
    }

    /**
     * @dataProvider activeDocumentProvider
     */
    public function testActiveDocumentIsServedAsSandboxedAttachment(string $route, string $filename, string $content): void
    {
        $document = $this->createDocument($filename, $content);
        $this->client->loginUser($this->createUser(), 'main');

        $this->client->request('GET', $route.$document->getId());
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

        $this->client->request('GET', '/rz-admin/documents/download-inline/'.$document->getId());
        $response = $this->client->getResponse();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame($contentType, $response->headers->get('Content-Type'));
        self::assertNull($response->headers->get('Content-Disposition'));
    }

    private function createDocument(string $filename, string $content): Document
    {
        $document = new Document();
        $document->setFilename($filename);
        $document->setFolder(bin2hex(random_bytes(5)));
        $document->setMimeType('text/plain');
        $document->setPrivate(true);
        $this->storage()->write((string) $document->getMountPath(), $content);
        $this->em()->persist($document);
        $this->em()->flush();
        $this->created[] = [Document::class, (int) $document->getId()];

        return $document;
    }

    private function createUser(): User
    {
        $user = new User();
        $user->setUsername('doc-download-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setEnabled(true);
        $roleRepository = $this->em()->getRepository(Role::class);
        foreach (['ROLE_BACKEND_USER', 'ROLE_ACCESS_DOCUMENTS'] as $roleName) {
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
