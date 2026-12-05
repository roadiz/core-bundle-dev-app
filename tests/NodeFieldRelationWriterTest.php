<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesCustomForms;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodesSourcesDocuments;
use RZ\Roadiz\CoreBundle\Entity\NodesToNodes;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;
use RZ\Roadiz\CoreBundle\Node\NodeFieldRelationWriter;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Field relations are replaced in the given order, positions from 0, persisted without flush.
 */
final class NodeFieldRelationWriterTest extends KernelTestCase
{
    /** @var list<array{class-string, int}> */
    private array $created = [];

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

        parent::tearDown();
    }

    public function testReplaceDocumentsKeepsOrderHotspotAndOtherFields(): void
    {
        $source = $this->createPage();
        [$docA, $docB, $stale, $other] = [$this->createDocument(), $this->createDocument(), $this->createDocument(), $this->createDocument()];
        $source->addDocumentsByFields(new NodesSourcesDocuments($source, $stale, $this->field('images')));
        $source->addDocumentsByFields(new NodesSourcesDocuments($source, $other, $this->field('pictures')));
        $this->em()->flush();

        $this->writer()->replaceDocuments($source, $this->field('images'), [
            ['document' => $docB, 'hotspot' => ['x' => 0.25, 'y' => 0.75], 'imageCropAlignment' => 'top-left'],
            ['document' => $docA, 'hotspot' => null, 'imageCropAlignment' => null],
        ]);
        self::assertSame([$stale->getId()], $this->storedDocumentIds($source, 'images'), 'Not flushed');

        $this->em()->flush();
        $this->em()->clear();
        $rows = $this->em()->getRepository(NodesSourcesDocuments::class)->findBy(
            ['nodeSource' => $source->getId(), 'fieldName' => 'images'],
            ['position' => 'ASC'],
        );
        self::assertSame(
            [[$docB->getId(), 0.0, ['x' => 0.25, 'y' => 0.75], 'top-left'], [$docA->getId(), 1.0, null, null]],
            array_map(fn (NodesSourcesDocuments $row) => [
                $row->getDocument()->getId(),
                $row->getPosition(),
                $row->getHotspot(),
                $row->getImageCropAlignment(),
            ], $rows),
        );
        self::assertSame([$other->getId()], $this->storedDocumentIds($source, 'pictures'));
    }

    public function testReplaceNodesOnSeveralNodesDoesNotLeak(): void
    {
        $nodeA = $this->createPage()->getNode();
        $nodeB = $this->createPage()->getNode();
        [$first, $second, $stale] = [$this->createPage()->getNode(), $this->createPage()->getNode(), $this->createPage()->getNode()];
        $nodeA->addBNode(new NodesToNodes($nodeA, $stale, $this->field('node_references')));
        $this->em()->flush();

        $this->writer()->replaceNodes($nodeA, $this->field('node_references'), [$second, $first]);
        $this->writer()->replaceNodes($nodeB, $this->field('node_references'), [$first]);
        self::assertSame([[$stale->getId(), 0.0]], $this->storedNodes($nodeA), 'Not flushed');

        $this->em()->flush();
        $this->em()->clear();
        self::assertSame([[$second->getId(), 0.0], [$first->getId(), 1.0]], $this->storedNodes($nodeA));
        self::assertSame([[$first->getId(), 0.0]], $this->storedNodes($nodeB));
    }

    public function testReplaceCustomForms(): void
    {
        $node = $this->createPage()->getNode();
        [$formA, $formB, $stale] = [$this->createCustomForm(), $this->createCustomForm(), $this->createCustomForm()];
        $this->em()->persist(new NodesCustomForms($node, $stale, $this->field('custom_form')));
        $this->em()->flush();

        $this->writer()->replaceCustomForms($node, $this->field('custom_form'), [$formB, $formA]);
        self::assertSame([$stale->getId()], $this->storedCustomFormIds($node), 'Not flushed');

        $this->em()->flush();
        $this->em()->clear();
        self::assertSame([$formB->getId(), $formA->getId()], $this->storedCustomFormIds($node));
        $positions = array_map(
            fn (NodesCustomForms $row) => $row->getPosition(),
            $this->em()->getRepository(NodesCustomForms::class)->findBy(['node' => $node->getId()], ['position' => 'ASC']),
        );
        self::assertSame([0.0, 1.0], $positions);
    }

    /**
     * @return list<int>
     */
    private function storedDocumentIds(NodesSources $source, string $fieldName): array
    {
        $ids = $this->em()->getConnection()->fetchFirstColumn(
            'SELECT document_id FROM nodes_sources_documents WHERE ns_id = ? AND field_name = ? ORDER BY position',
            [$source->getId(), $fieldName],
        );

        return array_map(intval(...), $ids);
    }

    /**
     * @return list<array{int, float}>
     */
    private function storedNodes(Node $node): array
    {
        $rows = $this->em()->getConnection()->fetchAllNumeric(
            'SELECT node_b_id, position FROM nodes_to_nodes WHERE node_a_id = ? ORDER BY position',
            [$node->getId()],
        );

        return array_map(fn (array $row) => [(int) $row[0], (float) $row[1]], $rows);
    }

    /**
     * @return list<int>
     */
    private function storedCustomFormIds(Node $node): array
    {
        $ids = $this->em()->getConnection()->fetchFirstColumn(
            'SELECT custom_form_id FROM nodes_custom_forms WHERE node_id = ? ORDER BY position',
            [$node->getId()],
        );

        return array_map(intval(...), $ids);
    }

    private function createPage(): NodesSources
    {
        $container = self::getContainer();
        $nodeType = $container->get(NodeTypes::class)->get('Page');
        $translation = $container->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($nodeType);
        self::assertNotNull($translation);

        $source = $container->get(UniqueNodeGenerator::class)->generate(nodeType: $nodeType, translation: $translation);
        $this->created[] = [Node::class, (int) $source->getNode()->getId()];

        return $source;
    }

    private function createDocument(): Document
    {
        $document = (new Document())
            ->setFilename('writer-'.uniqid().'.jpg')
            ->setMimeType('image/jpeg')
            ->setFolder('writer');
        $this->em()->persist($document);
        $this->em()->flush();
        $this->created[] = [Document::class, (int) $document->getId()];

        return $document;
    }

    private function createCustomForm(): CustomForm
    {
        $customForm = (new CustomForm())->setName('writer-'.uniqid());
        $customForm->setDisplayName('Writer '.uniqid());
        $this->em()->persist($customForm);
        $this->em()->flush();
        $this->created[] = [CustomForm::class, (int) $customForm->getId()];

        return $customForm;
    }

    private function field(string $name): NodeTypeField
    {
        $field = self::getContainer()->get(NodeTypes::class)->get('Page')?->getFieldByName($name);
        self::assertNotNull($field);

        return $field;
    }

    private function writer(): NodeFieldRelationWriter
    {
        return self::getContainer()->get(NodeFieldRelationWriter::class);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
