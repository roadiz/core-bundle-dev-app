<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Node\NodeTranslator;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\NodeSource\NodeSourceEditableFields;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Universal fields are edited on the default translation, or on any translation of a node without one;
 * hidden fields are never edited.
 */
final class NodeSourceEditableFieldsTest extends KernelTestCase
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

    public function testUniversalFieldsFollowTheDefaultTranslation(): void
    {
        $other = $this->createTranslation();
        $default = $this->createPage(self::getContainer()->get(TranslationRepository::class)->findDefault());
        self::getContainer()->get(NodeTranslator::class)->translateNode(null, $other, $default->getNode());
        $this->em()->flush();
        $translated = $default->getNode()->getNodeSourcesByTranslation($other)->first();
        self::assertInstanceOf(NodesSources::class, $translated);
        $orphan = $this->createPage($other);
        $editableFields = $this->editableFields();

        self::assertTrue($editableFields->needsUniversalFields($default));
        self::assertFalse($editableFields->needsUniversalFields($translated));
        self::assertTrue($editableFields->needsUniversalFields($orphan), 'No default translation node-source.');

        $nodeType = $this->nodeType();
        self::assertSame(['universal', 'translated'], $this->names($editableFields->fields($default, $nodeType)));
        self::assertSame(['translated'], $this->names($editableFields->fields($translated, $nodeType)));
        self::assertSame(['universal', 'translated'], $this->names($editableFields->fields($orphan, $nodeType)));
    }

    /**
     * @param list<NodeTypeField> $fields
     *
     * @return list<string>
     */
    private function names(array $fields): array
    {
        return array_map(fn (NodeTypeField $field) => $field->getName(), $fields);
    }

    private function nodeType(): NodeType
    {
        $nodeType = (new NodeType())->setName('EditableFieldsTest');
        foreach ([['universal', true, true], ['translated', false, true], ['hidden', false, false], ['hidden_universal', true, false]] as [$name, $universal, $visible]) {
            $nodeType->addField((new NodeTypeField())->setName($name)->setUniversal($universal)->setVisible($visible));
        }

        return $nodeType;
    }

    private function editableFields(): NodeSourceEditableFields
    {
        return self::getContainer()->get(NodeSourceEditableFields::class);
    }

    private function createTranslation(): Translation
    {
        $used = array_map(
            static fn (Translation $translation): string => $translation->getLocale(),
            $this->em()->getRepository(Translation::class)->findAll(),
        );
        $locale = array_values(array_diff(array_keys(Translation::$availableLocales), $used))[0] ?? null;
        self::assertNotNull($locale);
        $translation = (new Translation())->setName('editable-'.uniqid())->setLocale($locale)->setAvailable(true);
        $this->em()->persist($translation);
        $this->em()->flush();
        $this->created[] = [Translation::class, (int) $translation->getId()];

        return $translation;
    }

    private function createPage(?Translation $translation): NodesSources
    {
        $nodeType = self::getContainer()->get(NodeTypes::class)->get('Page');
        self::assertNotNull($nodeType);
        self::assertNotNull($translation);

        $source = self::getContainer()->get(UniqueNodeGenerator::class)->generate(nodeType: $nodeType, translation: $translation);
        $this->created[] = [Node::class, (int) $source->getNode()->getId()];

        return $source;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
