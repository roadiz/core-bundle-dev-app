<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\ApiBundle\Repository\AdminDocumentRepository;
use RZ\Roadiz\CoreBundle\Entity\Attribute;
use RZ\Roadiz\CoreBundle\Entity\AttributeDocuments;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use RZ\Roadiz\CoreBundle\Entity\CustomFormFieldAttribute;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodesSourcesDocuments;
use RZ\Roadiz\CoreBundle\Entity\Setting;
use RZ\Roadiz\CoreBundle\Entity\TagTranslation;
use RZ\Roadiz\CoreBundle\Entity\TagTranslationDocuments;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\CoreBundle\Reference\CoreEntityReferenceProvider;
use RZ\Roadiz\CoreBundle\Reference\EntityReferenceProviderInterface;
use RZ\Roadiz\CoreBundle\Reference\EntityReferenceQueries;
use RZ\Roadiz\CoreBundle\Reference\EntityReferences;
use RZ\Roadiz\CoreBundle\Repository\DocumentRepository;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * A document is unused when no declared reference (EntityReferenceProviderInterface) nor setting
 * uses it and it is not derived from another document. The back-office list and
 * documents:prune:unused (DocumentRepository) and the `orphan` filter of the administration API
 * (AdminDocumentRepository) share this rule. Raw copies are never listed.
 */
final class DocumentReferencesTest extends KernelTestCase
{
    private const array UNUSED = ['orphan', 'private', 'in-folder'];
    private const array USED = ['node', 'tag', 'attribute', 'answer', 'setting', 'thumbnail'];

    private string $prefix;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->prefix = 'docref-'.substr(md5(uniqid('', true)), 0, 10);
        $this->em()->getConnection()->beginTransaction();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $connection = $this->em()->getConnection();
        if ($connection->isTransactionActive()) {
            $connection->rollBack();
        }

        parent::tearDown();
    }

    public function testCoreAndApiAgreeOnUnusedDocuments(): void
    {
        $documents = $this->createDocuments();
        $repository = self::getContainer()->get(DocumentRepository::class);
        $adminRepository = self::getContainer()->get(AdminDocumentRepository::class);

        self::assertSame(self::UNUSED, $this->names($documents, $repository->getAllUnusedQueryBuilder()->getQuery()->getResult()));
        self::assertSame(self::UNUSED, $this->names($documents, $repository->findAllUnused()));
        self::assertSame(self::UNUSED, $this->names($documents, $adminRepository->createAdminListQueryBuilder(true, ['orphan' => true])->getQuery()->getResult()));
        self::assertSame(self::USED, $this->names($documents, $adminRepository->createAdminListQueryBuilder(true, ['orphan' => false])->getQuery()->getResult()));
    }

    public function testDeclaredReferenceMakesDocumentUsed(): void
    {
        $documents = $this->createDocuments();
        // A third-party declaration: here, filing in a folder uses the document.
        $references = new EntityReferences([new CoreEntityReferenceProvider(), self::provider([Folder::class => 'documents'])], $this->registry());
        $repository = new DocumentRepository($this->registry(), self::getContainer()->get(EventDispatcherInterface::class), new EntityReferenceQueries($references, $this->registry()));
        $adminRepository = new AdminDocumentRepository($this->registry(), $repository);

        self::assertSame(['orphan', 'private'], $this->names($documents, $repository->findAllUnused()));
        self::assertSame(['orphan', 'private'], $this->names($documents, $adminRepository->createAdminListQueryBuilder(true, ['orphan' => true])->getQuery()->getResult()));
    }

    /**
     * One document per kind of usage, plus unused ones and a raw copy.
     *
     * @return array<string, Document>
     */
    private function createDocuments(): array
    {
        $em = $this->em();
        $documents = [];
        foreach (['orphan', 'private', 'in-folder', 'node', 'tag', 'attribute', 'answer', 'setting', 'thumbnail', 'raw'] as $name) {
            $documents[$name] = (new Document())
                ->setFilename($this->prefix.'_'.$name.'.pdf')
                ->setMimeType('application/pdf')
                ->setFolder('docref')
                ->setPrivate('private' === $name)
                ->setRaw('raw' === $name);
            $em->persist($documents[$name]);
        }
        $documents['thumbnail']->setOriginal($documents['node']);
        $documents['node']->setRawDocument($documents['raw']);

        $folder = (new Folder())->setFolderName($this->prefix);
        $folder->addDocument($documents['in-folder']);
        $em->persist($folder);

        $source = $em->find(NodesSources::class, (int) $em->getConnection()->fetchOne('SELECT id FROM nodes_sources ORDER BY id LIMIT 1'));
        self::assertInstanceOf(NodesSources::class, $source, 'Load fixtures first.');
        $em->persist((new NodesSourcesDocuments($source, $documents['node']))->setFieldName('images')->setPosition(99));

        $tagTranslation = $em->find(TagTranslation::class, (int) $em->getConnection()->fetchOne('SELECT id FROM tags_translations ORDER BY id LIMIT 1'));
        self::assertInstanceOf(TagTranslation::class, $tagTranslation, 'Load fixtures first.');
        $em->persist((new TagTranslationDocuments($tagTranslation, $documents['tag']))->setPosition(99));

        $attribute = (new Attribute())->setCode($this->prefix);
        $em->persist($attribute);
        $em->persist((new AttributeDocuments($attribute, $documents['attribute']))->setPosition(1));

        $customForm = (new CustomForm())->setDisplayName($this->prefix);
        $em->persist($customForm);
        $field = new CustomFormField();
        $field->setCustomForm($customForm);
        $field->setName('file');
        $field->setLabel('File');
        $field->setType(FieldType::DOCUMENTS_T);
        $customForm->addField($field);
        $em->persist($field);
        $answer = new CustomFormAnswer();
        $answer->setCustomForm($customForm);
        $answer->setIp('127.0.0.1');
        $answer->setSubmittedAt(new \DateTime());
        $em->persist($answer);
        $answerAttribute = new CustomFormFieldAttribute();
        $answerAttribute->setCustomFormAnswer($answer);
        $answerAttribute->setCustomFormField($field);
        $answerAttribute->getDocuments()->add($documents['answer']);
        $em->persist($answerAttribute);
        $em->flush();

        $setting = new Setting();
        $setting->setName($this->prefix);
        $setting->setType(FieldType::DOCUMENTS_T);
        $setting->setValue((string) $documents['setting']->getId());
        $em->persist($setting);
        $em->flush();

        return $documents;
    }

    /**
     * Names of the test documents among the given ones, in creation order.
     *
     * @param array<string, Document> $documents
     * @param iterable<Document>      $found
     *
     * @return list<string>
     */
    private function names(array $documents, iterable $found): array
    {
        $ids = [];
        foreach ($found as $document) {
            $ids[] = $document->getId();
        }

        return array_keys(array_filter($documents, fn (Document $document) => \in_array($document->getId(), $ids, true)));
    }

    /**
     * @param array<string, string|list<string>> $declaration
     */
    private static function provider(array $declaration): EntityReferenceProviderInterface
    {
        return new class($declaration) implements EntityReferenceProviderInterface {
            /**
             * @param array<string, string|list<string>> $declaration
             */
            public function __construct(private readonly array $declaration)
            {
            }

            #[\Override]
            public function getEntityReferences(): iterable
            {
                return $this->declaration;
            }
        };
    }

    private function registry(): ManagerRegistry
    {
        return self::getContainer()->get(ManagerRegistry::class);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
