<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemOperator;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\Documents\DocumentFolderGenerator;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Back-office document and folder pages grant and deny access from the documents roles:
 * each page keeps the exact role it required before going through DocumentVoter and FolderVoter.
 */
final class DocumentFolderAccessTest extends WebTestCase
{
    private const array ROLE_SETS = [
        'backend user only' => [],
        'documents' => ['ROLE_ACCESS_DOCUMENTS'],
        'documents delete' => ['ROLE_ACCESS_DOCUMENTS_DELETE'],
        'documents limitations' => ['ROLE_ACCESS_DOCUMENTS_LIMITATIONS'],
        'superadmin' => ['ROLE_SUPERADMIN'],
    ];

    private KernelBrowser $client;
    private ?string $storageFolder = null;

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
        $em = $this->em();
        $em->clear();
        foreach (array_reverse($this->created) as [$class, $id]) {
            $entity = $em->find($class, $id);
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }
        if (null !== $this->storageFolder && $this->storage()->directoryExists('public://'.$this->storageFolder)) {
            $this->storage()->deleteDirectory('public://'.$this->storageFolder);
        }

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function pageProvider(): iterable
    {
        yield 'document edit' => ['/rz-admin/documents/edit/{document}', 'ROLE_ACCESS_DOCUMENTS'];
        yield 'document meta' => ['/rz-admin/documents/meta/{document}', 'ROLE_ACCESS_DOCUMENTS'];
        yield 'document limitations' => ['/rz-admin/documents/limitations/{document}', 'ROLE_ACCESS_DOCUMENTS_LIMITATIONS'];
        yield 'document adjust' => ['/rz-admin/documents/adjust/{document}', 'ROLE_ACCESS_DOCUMENTS'];
        yield 'document preview' => ['/rz-admin/documents/preview/{document}', 'ROLE_ACCESS_DOCUMENTS'];
        yield 'document usage' => ['/rz-admin/documents/usage/{document}', 'ROLE_ACCESS_DOCUMENTS'];
        yield 'document download' => ['/rz-admin/documents/download/{document}', 'ROLE_ACCESS_DOCUMENTS'];
        yield 'document download inline' => ['/rz-admin/documents/download-inline/{document}', 'ROLE_ACCESS_DOCUMENTS'];
        yield 'document bulk download' => ['/rz-admin/documents/bulk-download?documents=%5B{document}%5D', 'ROLE_ACCESS_DOCUMENTS'];
        yield 'document delete' => ['/rz-admin/documents/delete/{document}', 'ROLE_ACCESS_DOCUMENTS_DELETE'];
        yield 'document bulk delete' => ['/rz-admin/documents/bulk-delete?documents=%5B{document}%5D', 'ROLE_ACCESS_DOCUMENTS_DELETE'];
        yield 'document upload into folder' => ['/rz-admin/documents/upload/html/{folder}', 'ROLE_ACCESS_DOCUMENTS'];
        yield 'document embed into folder' => ['/rz-admin/documents/embed/{folder}', 'ROLE_ACCESS_DOCUMENTS'];
        yield 'folder add child' => ['/rz-admin/folders/add/{folder}', 'ROLE_ACCESS_DOCUMENTS'];
        yield 'folder edit' => ['/rz-admin/folders/edit/{folder}', 'ROLE_ACCESS_DOCUMENTS'];
        yield 'folder edit translation' => ['/rz-admin/folders/edit/{folder}/translation/{translation}', 'ROLE_ACCESS_DOCUMENTS'];
        yield 'folder download' => ['/rz-admin/folders/download/{folder}', 'ROLE_ACCESS_DOCUMENTS'];
        yield 'folder delete' => ['/rz-admin/folders/delete/{folder}', 'ROLE_ACCESS_DOCUMENTS_DELETE'];
    }

    /**
     * @dataProvider pageProvider
     */
    public function testPageIsGrantedFromItsRoleOnly(string $page, string $role): void
    {
        $url = $this->url($page);

        foreach (self::ROLE_SETS as $label => $roles) {
            // Pages may leave unsaved entities behind (e.g. a new child folder).
            $this->em()->clear();
            $this->client->loginUser($this->createUser($roles), 'main');
            $this->client->request('GET', $url);
            $status = $this->client->getResponse()->getStatusCode();

            if (\in_array($role, $roles, true) || \in_array('ROLE_SUPERADMIN', $roles, true)) {
                self::assertLessThan(400, $status, $label);
            } else {
                self::assertSame(403, $status, $label);
            }
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function missingItemPageProvider(): iterable
    {
        yield 'document edit' => ['/rz-admin/documents/edit/0'];
        yield 'document meta' => ['/rz-admin/documents/meta/0'];
        yield 'document adjust' => ['/rz-admin/documents/adjust/0'];
        yield 'document usage' => ['/rz-admin/documents/usage/0'];
        yield 'document download' => ['/rz-admin/documents/download/0'];
        yield 'document delete' => ['/rz-admin/documents/delete/0'];
        yield 'folder edit' => ['/rz-admin/folders/edit/0'];
        yield 'folder download' => ['/rz-admin/folders/download/0'];
        yield 'folder delete' => ['/rz-admin/folders/delete/0'];
    }

    /**
     * Without the role, a missing item is still denied: the response does not tell which ids exist.
     *
     * @dataProvider missingItemPageProvider
     */
    public function testMissingItemIsDeniedWithoutRole(string $page): void
    {
        $this->client->loginUser($this->createUser([]), 'main');
        $this->client->request('GET', $page);

        self::assertResponseStatusCodeSame(403);
    }

    public function testFolderPositionIsGrantedFromDocumentsRoleOnly(): void
    {
        $parent = $this->createFolder();
        $folder = $this->createFolder();

        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $this->client->jsonRequest('POST', '/rz-admin/ajax/folder/position', [
                'csrfToken' => $this->ajaxToken(),
                'id' => $folder->getId(),
                'newParentId' => $parent->getId(),
                'firstPosition' => true,
            ]);
            $status = $this->client->getResponse()->getStatusCode();

            if (\in_array('ROLE_ACCESS_DOCUMENTS', $roles, true) || \in_array('ROLE_SUPERADMIN', $roles, true)) {
                self::assertLessThan(400, $status, $label);
            } else {
                self::assertSame(403, $status, $label);
            }
        }

        $this->em()->clear();
        self::assertSame($parent->getId(), $this->em()->find(Folder::class, $folder->getId())?->getParent()?->getId());
    }

    private function url(string $page): string
    {
        $folder = $this->createFolder();
        $document = $this->createDocument($folder);
        $translation = $this->em()->getRepository(Translation::class)->findDefault();

        return strtr($page, [
            '{document}' => (string) $document->getId(),
            '{folder}' => (string) $folder->getId(),
            '{translation}' => (string) $translation?->getId(),
        ]);
    }

    private function createFolder(): Folder
    {
        $folder = (new Folder())->setFolderName('access-'.uniqid());
        $this->em()->persist($folder);
        $this->em()->flush();
        $this->created[] = [Folder::class, (int) $folder->getId()];

        return $folder;
    }

    private function createDocument(Folder $folder): Document
    {
        $this->storageFolder = DocumentFolderGenerator::generateFolderName();
        $this->storage()->write('public://'.$this->storageFolder.'/access.pdf', '%PDF-1.4 test');

        $document = new Document();
        $document->setFolder($this->storageFolder);
        $document->setFilename('access.pdf');
        $document->setMimeType('application/pdf');
        $document->addFolder($folder);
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
        $user->setUsername('document-access-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_BACKEND_USER', ...$roles]);
        $user->setEnabled(true);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = [User::class, (int) $user->getId()];

        return $user;
    }

    private function ajaxToken(): string
    {
        $this->client->request('GET', '/rz-admin');
        preg_match("/ajaxToken['\"]?\s*:\s*'([^']+)'/", (string) $this->client->getResponse()->getContent(), $matches);
        self::assertArrayHasKey(1, $matches, 'ajaxToken must be present in the rendered dashboard');

        return $matches[1];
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
