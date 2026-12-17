<?php

declare(strict_types=1);

namespace RZ\Roadiz\EntityGenerator\Tests;

use Doctrine\Common\Collections\ArrayCollection;
use PHPUnit\Framework\TestCase;
use RZ\Roadiz\Contracts\NodeType\NodeTypeInterface;
use RZ\Roadiz\EntityGenerator\EntityGenerator;

final class EntityGeneratorApiFilterTest extends TestCase
{
    use NodeTypeAwareTestTrait;

    private const array OPTIONS = [
        'parent_class' => '\mock\Entity\NodesSources',
        'node_class' => '\mock\Entity\Node',
        'translation_class' => '\mock\Entity\Translation',
        'document_class' => '\mock\Entity\Document',
        'document_base_class' => '\mock\Models\BaseDocumentInterface',
        'document_proxy_class' => '\mock\Entity\NodesSourcesDocument',
        'custom_form_class' => '\mock\Entity\CustomForm',
        'custom_form_proxy_class' => '\mock\Entity\NodesSourcesCustomForm',
        'repository_class' => '\mock\Entity\Repository\NodesSourcesRepository',
        'use_native_json' => true,
        'use_api_platform_filters' => true,
    ];

    /**
     * @param iterable<\RZ\Roadiz\Contracts\NodeType\NodeTypeFieldInterface> $fields
     */
    private function createNodeType(iterable $fields): NodeTypeInterface
    {
        $nodeType = $this->createStub(NodeTypeInterface::class);
        $nodeType->method('getFields')->willReturn(new ArrayCollection([...$fields]));
        $nodeType->method('getSourceEntityTableName')->willReturn('ns_mock');
        $nodeType->method('getSourceEntityClassName')->willReturn('NSMock');
        $nodeType->method('getName')->willReturn('Mock');
        $nodeType->method('isReachable')->willReturn(true);
        $nodeType->method('isPublishable')->willReturn(true);

        return $nodeType;
    }

    private function generate(NodeTypeInterface $nodeType): string
    {
        return (new EntityGenerator(
            $nodeType,
            $this->getMockNodeTypeResolver(),
            $this->getMockDefaultValuesResolver(),
            new SimpleNodeTypeClassLocator(
                'RZ\Roadiz\EntityGenerator\Tests\Mocks\GeneratedNodesSources',
                'RZ\Roadiz\EntityGenerator\Tests\Mocks\GeneratedNodesSources\Repository',
            ),
            self::OPTIONS,
        ))->getClassContent();
    }

    private function stringField(string $name): SimpleNodeTypeField
    {
        return (new SimpleNodeTypeField())
            ->setName($name)
            ->setTypeName('string')
            ->setVirtual(false)
            ->setLabel($name)
            ->setIndexed(true);
    }

    private function manyToOneField(string $name): SimpleNodeTypeField
    {
        return (new SimpleNodeTypeField())
            ->setName($name)
            ->setTypeName('many_to_one')
            ->setVirtual(false)
            ->setLabel($name)
            ->setIndexed(true)
            ->setDefaultValues("classname: \\MyCustomEntity\ndisplayable: getName");
    }

    /**
     * Returns the generated docblock and attributes of the property.
     */
    private function propertyAttributes(string $content, string $property): string
    {
        $end = strpos($content, ' $'.$property.' ');
        self::assertNotFalse($end, sprintf('Property "%s" is missing.', $property));
        $start = strrpos(substr($content, 0, $end), "\n    /**");
        self::assertNotFalse($start);

        return substr($content, $start, $end - $start);
    }

    public function testFieldsInDefaultGroupsKeepFilters(): void
    {
        $content = $this->generate($this->createNodeType([
            $this->stringField('public_text'),
            $this->stringField('listed_text')->setSerializationGroups(['nodes_sources_base', 'custom']),
            $this->manyToOneField('public_relation'),
        ]));

        self::assertStringContainsString('SearchFilter::class', $this->propertyAttributes($content, 'publicText'));
        self::assertStringContainsString('SearchFilter::class', $this->propertyAttributes($content, 'listedText'));
        self::assertStringContainsString('SearchFilter::class', $this->propertyAttributes($content, 'publicRelation'));
    }

    public function testReservedOrExcludedFieldsGetNoFilter(): void
    {
        $content = $this->generate($this->createNodeType([
            $this->stringField('reserved_text')->setSerializationGroups(['realm_a']),
            $this->stringField('excluded_text')->setExcludedFromSerialization(true),
            $this->manyToOneField('reserved_relation')->setSerializationGroups(['realm-a']),
        ]));

        foreach (['reservedText', 'excludedText', 'reservedRelation'] as $property) {
            self::assertStringNotContainsString('ApiFilter', $this->propertyAttributes($content, $property), $property);
        }
    }
}
