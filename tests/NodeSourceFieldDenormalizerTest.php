<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Explorer\ExplorerProviderLocator;
use RZ\Roadiz\CoreBundle\Node\NodeFieldRelationWriter;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\NodeSource\Exception\InvalidFieldValueException;
use RZ\Roadiz\CoreBundle\NodeSource\NodeSourceFieldDenormalizer;
use RZ\Roadiz\CoreBundle\Repository\AllStatusesNodeRepository;
use RZ\Roadiz\CoreBundle\Repository\CustomFormRepository;
use RZ\Roadiz\CoreBundle\Repository\DocumentRepository;
use RZ\Roadiz\CoreBundle\Repository\NodesSourcesDocumentsRepository;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Field values are converted by field type, from JSON values or their PHP form; references are resolved.
 */
final class NodeSourceFieldDenormalizerTest extends KernelTestCase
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

    /**
     * @dataProvider columnValues
     */
    public function testColumnValues(FieldType $type, mixed $value, mixed $expected): void
    {
        self::assertEquals($expected, $this->denormalizer()->denormalize($this->field($type), $value));
    }

    /**
     * @return iterable<string, array{FieldType, mixed, mixed}>
     */
    public static function columnValues(): iterable
    {
        yield 'string' => [FieldType::STRING_T, 'Text', 'Text'];
        yield 'null markdown' => [FieldType::MARKDOWN_T, null, null];
        yield 'boolean' => [FieldType::BOOLEAN_T, true, true];
        yield 'null boolean' => [FieldType::BOOLEAN_T, null, false];
        yield 'integer' => [FieldType::INTEGER_T, 12, 12];
        yield 'integer string' => [FieldType::INTEGER_T, '-12', -12];
        yield 'decimal float' => [FieldType::DECIMAL_T, 12.5, '12.5'];
        yield 'stored decimal' => [FieldType::DECIMAL_T, '12.500', '12.5'];
        yield 'decimal integer' => [FieldType::DECIMAL_T, 3, '3'];
        yield 'decimal zero' => [FieldType::DECIMAL_T, '0.000', '0'];
        yield 'decimal rounded as stored' => [FieldType::DECIMAL_T, '12.3456', '12.346'];
        yield 'negative decimal rounded' => [FieldType::DECIMAL_T, '-12.3455', '-12.346'];
        yield 'decimal rounded to zero' => [FieldType::DECIMAL_T, -0.0004, '0'];
        yield 'largest decimal' => [FieldType::DECIMAL_T, '999999999999999.999', '999999999999999.999'];
        yield 'date' => [FieldType::DATE_T, '2024-05-01', new \DateTime('2024-05-01')];
        yield 'date-time' => [FieldType::DATETIME_T, '2024-05-01T10:30:00+02:00', new \DateTime('2024-05-01T10:30:00+02:00')];
        yield 'date-time object' => [FieldType::DATETIME_T, new \DateTimeImmutable('2024-05-01 10:30'), new \DateTime('2024-05-01 10:30')];
        yield 'empty date' => [FieldType::DATE_T, '', null];
        yield 'multiple' => [FieldType::MULTIPLE_T, ['a' => 'dark', 'b' => 'light'], ['dark', 'light']];
        yield 'geographic coordinates' => [FieldType::GEOTAG_T, '{"type":"Point","coordinates":[1,2]}', ['type' => 'Point', 'coordinates' => [1, 2]]];
        yield 'geographic coordinates object' => [FieldType::GEOTAG_T, json_decode('{"type":"Point"}'), ['type' => 'Point']];
        yield 'collection' => [FieldType::COLLECTION_T, [['name' => 'A']], [['name' => 'A']]];
    }

    /**
     * @dataProvider invalidValues
     */
    public function testInvalidValues(FieldType $type, mixed $value): void
    {
        $this->expectException(InvalidFieldValueException::class);
        $this->denormalizer()->denormalize($this->field($type), $value);
    }

    /**
     * @return iterable<string, array{FieldType, mixed}>
     */
    public static function invalidValues(): iterable
    {
        yield 'number as string' => [FieldType::STRING_T, 12];
        yield 'string as boolean' => [FieldType::BOOLEAN_T, 'yes'];
        yield 'float as integer' => [FieldType::INTEGER_T, 1.5];
        yield 'decimal string as integer' => [FieldType::INTEGER_T, '1.5'];
        yield 'word as decimal' => [FieldType::DECIMAL_T, 'abc'];
        yield 'decimal with too many integer digits' => [FieldType::DECIMAL_T, '99999999999999999999'];
        yield 'float decimal out of range' => [FieldType::DECIMAL_T, 1e20];
        yield 'decimal rounded out of range' => [FieldType::DECIMAL_T, '999999999999999.9995'];
        yield 'relative date' => [FieldType::DATE_T, 'now'];
        yield 'relative date-time' => [FieldType::DATETIME_T, '+1 day'];
        yield 'invalid date' => [FieldType::DATE_T, 'not a date'];
        yield 'non-existing day' => [FieldType::DATE_T, '2024-02-30'];
        yield 'non-existing month' => [FieldType::DATETIME_T, '2024-13-01T10:00:00+00:00'];
        yield 'multiple scalar' => [FieldType::MULTIPLE_T, 'dark'];
        yield 'multiple numbers' => [FieldType::MULTIPLE_T, [1]];
        yield 'collection scalar' => [FieldType::COLLECTION_T, 'x'];
        yield 'invalid geographic coordinates' => [FieldType::GEOTAG_T, '{'];
        yield 'children' => [FieldType::CHILDREN_T, []];
        yield 'password' => [FieldType::PASSWORD_T, 'secret'];
        yield 'documents scalar' => [FieldType::DOCUMENTS_T, 'x'];
        yield 'unknown node' => [FieldType::NODES_T, [0]];
        yield 'unknown custom form' => [FieldType::CUSTOM_FORMS_T, ['0']];
        yield 'node as object' => [FieldType::NODES_T, [new \stdClass()]];
    }

    /**
     * Date-time columns store no time zone: values are converted to the default one. Dates keep their day.
     */
    public function testDatesAreInDefaultTimeZone(): void
    {
        $timeZone = date_default_timezone_get();
        date_default_timezone_set('Europe/Paris');
        try {
            $denormalizer = $this->denormalizer();
            foreach (['2024-06-01T11:00:00+00:00', new \DateTimeImmutable('2024-06-01T11:00:00+00:00')] as $value) {
                $dateTime = $denormalizer->denormalize($this->field(FieldType::DATETIME_T), $value);
                self::assertInstanceOf(\DateTime::class, $dateTime);
                self::assertSame('2024-06-01 13:00:00 Europe/Paris', $dateTime->format('Y-m-d H:i:s e'));
            }
            $date = $denormalizer->denormalize($this->field(FieldType::DATE_T), '2024-06-01T23:30:00-05:00');
            self::assertInstanceOf(\DateTime::class, $date);
            self::assertSame('2024-06-01 00:00:00 Europe/Paris', $date->format('Y-m-d H:i:s e'));
        } finally {
            date_default_timezone_set($timeZone);
        }
    }

    public function testDocumentsKeepOrderHotspotAndCropAlignment(): void
    {
        [$documentA, $documentB] = [$this->createDocument(), $this->createDocument()];

        $value = $this->denormalizer()->denormalize($this->pageField('images'), [
            ['document' => (string) $documentB->getId(), 'hotspot' => '{"x":0.25,"y":0.75}', 'imageCropAlignment' => 'top'],
            $documentA->getId(),
            ['document' => $documentB, 'hotspot' => ['x' => 0.5, 'y' => 0.5], 'imageCropAlignment' => ''],
        ]);

        self::assertSame([
            ['document' => $documentB, 'hotspot' => ['x' => 0.25, 'y' => 0.75], 'imageCropAlignment' => 'top'],
            ['document' => $documentA, 'hotspot' => null, 'imageCropAlignment' => null],
            ['document' => $documentB, 'hotspot' => ['x' => 0.5, 'y' => 0.5], 'imageCropAlignment' => null],
        ], $value);
        self::assertSame([], $this->denormalizer()->denormalize($this->pageField('images'), null));

        $this->expectException(InvalidFieldValueException::class);
        $this->denormalizer()->denormalize($this->pageField('images'), [['document' => 0]]);
    }

    public function testNodesCustomFormsAndEntitiesKeepOrder(): void
    {
        $nodeA = $this->createPage()->getNode();
        $nodeB = $this->createPage()->getNode();
        $nodeB->setStatus(NodeStatus::DELETED);
        $this->em()->flush();
        [$formA, $formB] = [$this->createCustomForm(), $this->createCustomForm()];
        [$folderA, $folderB] = [$this->createFolder(), $this->createFolder()];
        $denormalizer = $this->denormalizer();

        self::assertSame([$nodeB, $nodeA], $denormalizer->denormalize($this->pageField('node_references'), [(string) $nodeB->getId(), $nodeA]), 'Nodes in the trash are found.');
        self::assertSame([$formB, $formA], $denormalizer->denormalize($this->pageField('custom_form'), [$formB->getId(), $formA->getId()]));
        self::assertSame([$folderB, $folderA], $denormalizer->denormalize($this->pageField('folder_references'), [$folderB->getId(), (string) $folderA->getId()]));

        $manyToOne = $this->field(FieldType::MANY_TO_ONE_T, 'classname: \RZ\Roadiz\CoreBundle\Entity\Folder');
        self::assertSame($folderA, $denormalizer->denormalize($manyToOne, $folderA->getId()));
        self::assertNull($denormalizer->denormalize($manyToOne, ''));

        $this->expectException(InvalidFieldValueException::class);
        $denormalizer->denormalize($this->pageField('folder_references'), [0]);
    }

    public function testProviderIdsMustExist(): void
    {
        $folder = $this->createFolder();
        $denormalizer = $this->denormalizer();

        self::assertSame((string) $folder->getId(), $denormalizer->denormalize($this->pageField('folder'), (string) $folder->getId()));
        self::assertNull($denormalizer->denormalize($this->pageField('folder'), null));

        $this->expectException(InvalidFieldValueException::class);
        $denormalizer->denormalize($this->pageField('folder'), '0');
    }

    public function testCurrentValuesAndNormalization(): void
    {
        $source = $this->createPage();
        $referenced = $this->createPage()->getNode();
        $referenced->setStatus(NodeStatus::DELETED);
        $document = $this->createDocument();
        $writer = self::getContainer()->get(NodeFieldRelationWriter::class);
        $writer->replaceDocuments($source, $this->pageField('images'), [['document' => $document, 'hotspot' => ['x' => 0.5, 'y' => 0.5], 'imageCropAlignment' => 'top']]);
        $writer->replaceNodes($source->getNode(), $this->pageField('node_references'), [$referenced]);
        $source->{$this->pageField('amount')->getSetterName()}('12.50');
        $source->{$this->pageField('sub_title')->getSetterName()}('Sub-title');
        $this->em()->flush();
        $this->em()->clear();
        $source = $this->em()->find(NodesSources::class, $source->getId());
        self::assertInstanceOf(NodesSources::class, $source);
        $denormalizer = $this->denormalizer();

        $images = $denormalizer->current($source, $this->pageField('images'));
        self::assertSame(
            [['document' => $document->getId(), 'hotspot' => ['x' => 0.5, 'y' => 0.5], 'imageCropAlignment' => 'top']],
            $denormalizer->normalize($this->pageField('images'), $images),
        );
        self::assertSame([$referenced->getId()], $denormalizer->normalize(
            $this->pageField('node_references'),
            $denormalizer->current($source, $this->pageField('node_references')),
        ), 'Nodes in the trash are read.');
        self::assertSame('12.5', $denormalizer->current($source, $this->pageField('amount')));
        self::assertSame('Sub-title', $denormalizer->current($source, $this->pageField('sub_title')));
        self::assertSame([], $denormalizer->current($source, $this->pageField('custom_form')));
        self::assertNull($denormalizer->current($source, $this->pageField('children')));
        self::assertSame(
            (new \DateTime('2024-05-01T10:30:00+02:00'))->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format(\DateTimeInterface::ATOM),
            $denormalizer->normalize($this->field(FieldType::DATETIME_T), new \DateTime('2024-05-01T10:30:00+02:00')),
            'Dates are compared in the default time zone.',
        );
        self::assertSame(['12', '13'], $denormalizer->normalize($this->field(FieldType::MULTI_PROVIDER_T), [12, '13']));
    }

    private function denormalizer(): NodeSourceFieldDenormalizer
    {
        $container = self::getContainer();

        return new NodeSourceFieldDenormalizer(
            $container->get('doctrine'),
            $container->get(AllStatusesNodeRepository::class),
            $container->get(DocumentRepository::class),
            $container->get(CustomFormRepository::class),
            $container->get(NodesSourcesDocumentsRepository::class),
            $container->get(ExplorerProviderLocator::class),
        );
    }

    private function field(FieldType $type, ?string $defaultValues = null): NodeTypeField
    {
        $field = (new NodeTypeField())->setName('field')->setType($type);
        $field->setDefaultValues($defaultValues);

        return $field;
    }

    private function pageField(string $name): NodeTypeField
    {
        $field = self::getContainer()->get(NodeTypes::class)->get('Page')?->getFieldByName($name);
        self::assertInstanceOf(NodeTypeField::class, $field);

        return $field;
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
            ->setFilename('denormalizer-'.uniqid().'.jpg')
            ->setMimeType('image/jpeg')
            ->setFolder('denormalizer');
        $this->em()->persist($document);
        $this->em()->flush();
        $this->created[] = [Document::class, (int) $document->getId()];

        return $document;
    }

    private function createCustomForm(): CustomForm
    {
        $customForm = (new CustomForm())->setName('denormalizer-'.uniqid());
        $customForm->setDisplayName('Denormalizer '.uniqid());
        $this->em()->persist($customForm);
        $this->em()->flush();
        $this->created[] = [CustomForm::class, (int) $customForm->getId()];

        return $customForm;
    }

    private function createFolder(): Folder
    {
        $folder = (new Folder())->setFolderName('denormalizer-'.uniqid());
        $this->em()->persist($folder);
        $this->em()->flush();
        $this->created[] = [Folder::class, (int) $folder->getId()];

        return $folder;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
