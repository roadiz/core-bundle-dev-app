<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\TagTranslation;
use RZ\Roadiz\CoreBundle\Entity\TagTranslationDocuments;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use Zenstruck\Foundry\Test\Factories;

/**
 * `DELETE /api/admin/documents/{id}` (DocumentDeleter) and the `delete`, `private` and `public` bulk actions on
 * documents: 404 unless readable, DocumentVoter::DELETE or TOGGLE_PRIVATE voted, dry runs write nothing and warn
 * about documents still used; no ETag precondition on the deletion.
 */
final class DocumentDeleteTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    private string $token;
    /** @var list<int> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->token = 'apidel'.substr(md5(uniqid('', true)), 0, 10);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $connection = $this->connection();
        $types = ['ids' => ArrayParameterType::INTEGER];
        $connection->executeStatement('DELETE FROM tags_translations_documents WHERE document_id IN (:ids)', ['ids' => [0, ...$this->created]], $types);
        $connection->executeStatement('DELETE FROM documents WHERE id IN (:ids)', ['ids' => [0, ...$this->created]], $types);

        parent::tearDown();
    }

    public function testDeleterDeletesDocumentAndItsRawCopy(): void
    {
        $raw = $this->createDocument('raw.jpg', raw: true);
        $document = $this->createDocument('poster.jpg', rawDocument: $raw);

        $this->delete($document, Persona::DELETER);

        self::assertResponseStatusCodeSame(204);
        self::assertFalse($this->exists($document));
        self::assertFalse($this->exists($raw));
    }

    public function testDeletionIsVoted(): void
    {
        $document = $this->createDocument('voted.pdf');
        $private = $this->createDocument('private.pdf', private: true);

        // Readable, but no ROLE_ACCESS_DOCUMENTS_DELETE.
        $this->delete($document, Persona::EDITOR);
        self::assertProblemJson(403);
        // Not readable: not revealed.
        $this->delete($document, Persona::BACKEND_MINIMAL);
        self::assertProblemJson(404);
        $this->delete($private, Persona::BACKEND_MINIMAL);
        self::assertProblemJson(404);
        // Read-only token: dry run only.
        $this->delete($document, Persona::DELETER, readOnly: true);
        self::assertProblemJson(403);
        $this->delete($document, Persona::DELETER, '?dryRun=1', readOnly: true);
        self::assertResponseIsSuccessful();
        self::assertTrue($this->exists($document));
    }

    public function testDryRunWarnsAboutDocumentStillUsed(): void
    {
        $unused = $this->createDocument('unused.pdf');
        $used = $this->createDocument('used.pdf');
        $this->useInTag($used, 'backend');

        $result = $this->delete($unused, Persona::DELETER, '?dryRun=1');
        self::assertResponseIsSuccessful();
        self::assertSame(['documents/'.$unused->getId() => ['from' => $unused->getId(), 'to' => null]], $result['changes']);
        self::assertSame([], $result['warnings']);

        $result = $this->delete($used, Persona::DELETER, '?dryRun=1');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $result['warnings']);
        self::assertStringContainsString($this->token.'_used.pdf', $result['warnings'][0]);
        self::assertTrue($this->exists($used));

        // Still used: deleted all the same, with its usages.
        $this->delete($used, Persona::DELETER);
        self::assertResponseStatusCodeSame(204);
        self::assertFalse($this->exists($used));
    }

    public function testDeletionChecksIfMatch(): void
    {
        $document = $this->createDocument('etag.pdf');

        $this->delete($document, Persona::DELETER, headers: ['If-Match' => '"stale"']);
        self::assertProblemJson(412);
        self::assertTrue($this->exists($document));

        $etag = self::createClient()->request('GET', '/api/admin/documents/'.$document->getId(), [
            'auth_bearer' => self::personaApiToken(Persona::DELETER)['secret'],
        ])->getHeaders()['etag'][0] ?? '';
        self::assertNotSame('', $etag);
        $this->delete($document, Persona::DELETER, headers: ['If-Match' => $etag]);
        self::assertResponseStatusCodeSame(204);
        self::assertFalse($this->exists($document));
    }

    public function testDeletionInABatch(): void
    {
        $document = $this->createDocument('batch.pdf');

        self::createClient()->request('POST', '/api/admin/batch', [
            'auth_bearer' => self::personaApiToken(Persona::DELETER)['secret'],
            'headers' => ['Accept' => 'application/json'],
            'json' => ['operations' => [['method' => 'DELETE', 'path' => '/api/admin/documents/'.$document->getId()]]],
        ]);

        self::assertResponseIsSuccessful();
        self::assertFalse($this->exists($document));
    }

    public function testBulkDeletion(): void
    {
        $first = $this->createDocument('first.pdf');
        $second = $this->createDocument('second.pdf');
        $this->useInTag($second, 'backend');

        $result = $this->bulk('delete', Persona::EDITOR, [$first, $second]);
        self::assertSame(0, $result['accepted']);
        self::assertSame([$first->getId(), $second->getId()], $result['refusedIds']);

        $result = $this->bulk('delete', Persona::DELETER, [$first, $second], '?dryRun=1');
        self::assertSame(2, $result['accepted']);
        self::assertCount(1, $result['warnings']);
        self::assertTrue($this->exists($first));

        $result = $this->bulk('delete', Persona::DELETER, [$first, $second]);
        self::assertSame(2, $result['accepted']);
        self::assertFalse($this->exists($first));
        self::assertFalse($this->exists($second));
    }

    public function testBulkPrivacy(): void
    {
        $public = $this->createDocument('public.pdf');
        $private = $this->createDocument('private.pdf', private: true);

        // TOGGLE_PRIVATE needs ROLE_ACCESS_DOCUMENTS_PRIVACY; an unchanged document is accepted all the same.
        $result = $this->bulk('private', Persona::EDITOR, [$public, $private]);
        self::assertSame([$public->getId()], $result['refusedIds']);
        self::assertFalse($this->isPrivate($public));

        $result = $this->bulk('private', Persona::ADMIN, [$public, $private], '?dryRun=1');
        self::assertSame(2, $result['accepted']);
        self::assertSame(['documents/'.$public->getId().'/private' => ['from' => false, 'to' => true]], $result['changes']);
        self::assertFalse($this->isPrivate($public));

        $this->bulk('private', Persona::ADMIN, [$public, $private]);
        self::assertTrue($this->isPrivate($public));

        $this->bulk('public', Persona::ADMIN, [$public, $private]);
        self::assertFalse($this->isPrivate($public));
        self::assertFalse($this->isPrivate($private));
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array<string, mixed>
     */
    private function delete(Document $document, Persona $persona, string $query = '', bool $readOnly = false, array $headers = []): array
    {
        $this->em()->clear();
        $response = self::createClient()->request('DELETE', '/api/admin/documents/'.$document->getId().$query, [
            'auth_bearer' => self::personaApiToken($persona, $readOnly)['secret'],
            'headers' => ['Accept' => 'application/json', ...$headers],
        ]);
        $content = $response->getContent(false);

        return '' !== $content ? $response->toArray(false) : [];
    }

    /**
     * @param list<Document> $documents
     *
     * @return array<string, mixed>
     */
    private function bulk(string $action, Persona $persona, array $documents, string $query = ''): array
    {
        $this->em()->clear();
        $response = self::createClient()->request('POST', '/api/admin/documents/bulk/'.$action.$query, [
            'auth_bearer' => self::personaApiToken($persona)['secret'],
            'headers' => ['Accept' => 'application/json'],
            'json' => ['ids' => array_map(fn (Document $document) => $document->getId(), $documents)],
        ]);
        self::assertResponseIsSuccessful();

        return $response->toArray();
    }

    private function createDocument(string $filename, bool $private = false, bool $raw = false, ?Document $rawDocument = null): Document
    {
        $em = $this->em();
        $document = (new Document())
            ->setFilename($this->token.'_'.$filename)
            ->setMimeType('application/pdf')
            ->setFolder('apitest')
            ->setPrivate($private)
            ->setRaw($raw)
            ->setRawDocument(null !== $rawDocument ? $em->getReference(Document::class, $rawDocument->getId()) : null);
        $em->persist($document);
        $em->flush();
        $this->created[] = (int) $document->getId();

        return $document;
    }

    private function useInTag(Document $document, string $tagName): void
    {
        $em = $this->em();
        $tagId = (int) $this->connection()->fetchOne('SELECT id FROM tags WHERE tag_name = ?', [$tagName]);
        $translation = $em->getRepository(Translation::class)->findOneBy(['defaultTranslation' => true]);
        $tagTranslation = $em->getRepository(TagTranslation::class)->findOneBy(['tag' => $tagId, 'translation' => $translation]);
        self::assertInstanceOf(TagTranslation::class, $tagTranslation);
        $position = (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM tags_translations_documents WHERE tag_translation_id = ?', [$tagTranslation->getId()]);
        $em->persist((new TagTranslationDocuments($tagTranslation, $em->getReference(Document::class, $document->getId())))->setPosition($position + 1));
        $em->flush();
    }

    private function exists(Document $document): bool
    {
        return false !== $this->connection()->fetchOne('SELECT id FROM documents WHERE id = ?', [$document->getId()]);
    }

    private function isPrivate(Document $document): bool
    {
        return (bool) $this->connection()->fetchOne('SELECT private FROM documents WHERE id = ?', [$document->getId()]);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function connection(): Connection
    {
        return $this->em()->getConnection();
    }
}
