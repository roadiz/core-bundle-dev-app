<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\NodeType\Configuration;

use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\CoreBundle\Form\Constraint\NodeSourceReservedName;
use Symfony\Component\Config\Definition\Builder\NodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

final class NodeTypeConfiguration implements ConfigurationInterface
{
    #[\Override]
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('node_type');
        $rootNode = $treeBuilder->getRootNode();

        $rootNode
            ->children()
                ->scalarNode('name')
                    ->isRequired()
                    ->cannotBeEmpty()
                ->end()
                ->scalarNode('displayName')
                    ->isRequired()
                    ->cannotBeEmpty()
                ->end()
                ->scalarNode('color')->defaultValue('#000000')->end()
                ->integerNode('defaultTtl')->defaultValue(60)->end()
                ->scalarNode('description')->end()
                ->booleanNode('visible')->defaultTrue()->end()
                ->booleanNode('nodesVisibleByDefault')->defaultTrue()->end()
                // Absent (null) is no rule, an empty list allows no children.
                ->variableNode('allowedChildren')
                    ->defaultNull()
                    ->validate()
                        ->ifTrue(fn (mixed $value) => null !== $value && (!\is_array($value) || !array_is_list($value) || [] !== array_filter($value, fn (mixed $name) => !\is_string($name) || '' === $name)))
                        ->thenInvalid('"allowedChildren" must be a list of node-type names.')
                    ->end()
                ->end()
                ->booleanNode('publishable')->defaultFalse()->end()
                ->booleanNode('unpublishable')->defaultFalse()->end()
                ->booleanNode('attributable')->defaultFalse()->end()
                ->booleanNode('searchable')->defaultTrue()->end()
                ->booleanNode('sortingAttributesByWeight')->defaultFalse()->end()
                ->booleanNode('reachable')->defaultTrue()->end()
                ->booleanNode('hidingNodes')->defaultFalse()->end()
                ->booleanNode('hidingNonReachableNodes')->defaultTrue()->end()
                ->booleanNode('highlighted')->defaultFalse()->end()
                ->append($this->addFieldsNode())
            ->end()
        ;

        return $treeBuilder;
    }

    public function addFieldsNode(): NodeDefinition
    {
        $treeBuilder = new TreeBuilder('fields');

        $node = $treeBuilder->getRootNode()
            ->isRequired()
            ->validate()
                ->ifTrue(fn (array $fields) => count(array_filter(
                    $fields,
                    fn (array $field) => $field['metaDescriptionFallback'] ?? false
                )) > 1)
                ->thenInvalid('Only one field can be flagged as "metaDescriptionFallback" per node-type.')
            ->end()
            ->validate()
                ->ifTrue(fn (array $fields) => count(array_filter(
                    $fields,
                    fn (array $field) => $field['shareImage'] ?? false
                )) > 1)
                ->thenInvalid('Only one field can be flagged as "shareImage" per node-type.')
            ->end()
            ->arrayPrototype()
                ->validate()
                    ->ifTrue(fn (array $field) => ($field['metaDescriptionFallback'] ?? false)
                        && !in_array($field['type'] ?? null, ['string', 'text', 'markdown'], true))
                    ->thenInvalid('A "metaDescriptionFallback" field must be a "string", "text" or "markdown" type.')
                ->end()
                ->validate()
                    ->ifTrue(fn (array $field) => ($field['shareImage'] ?? false)
                        && 'documents' !== ($field['type'] ?? null))
                    ->thenInvalid('A "shareImage" field must be a "documents" type.')
                ->end()
                ->validate()
                    ->ifTrue(fn (array $field) => NodeSourceReservedName::isReserved((string) ($field['name'] ?? '')))
                    ->thenInvalid('Node-type field name %s is reserved: it collides with a built-in NodesSources method (e.g. title, metaTitle, metaDescription, shareImage, publishedAt).')
                ->end()
                ->children()
                    ->scalarNode('name')
                        ->info('Unique field name without spaces or special characters')
                        ->isRequired()
                        ->cannotBeEmpty()
                    ->end()
                    ->scalarNode('label')
                        ->isRequired()
                        ->cannotBeEmpty()
                    ->end()
                    ->scalarNode('groupName')
                        ->info('Assign a group for this field, this will generate a serialization group')
                    ->end()
                    ->scalarNode('placeholder')
                        ->info('Placeholder for enum type, displays when value is NULL.')
                    ->end()
                    ->scalarNode('description')
                        ->info('Field description for editors')
                    ->end()
                    ->scalarNode('serializationExclusionExpression')
                        ->info('Expression to exclude this field from serialization')
                    ->end()
                    ->enumNode('type')
                        ->isRequired()
                        ->values(array_map(
                            fn ($value) => preg_replace('#\.type$#', '', $value),
                            array_values(FieldType::humanValues())
                        ))
                    ->end()
                    ->integerNode('minLength')->defaultNull()->end()
                    ->integerNode('maxLength')->defaultNull()->end()
                    ->integerNode('serializationMaxDepth')->defaultNull()->end()
                    ->booleanNode('universal')->defaultFalse()->end()
                    ->booleanNode('excludeFromSearch')->defaultFalse()->end()
                    ->booleanNode('excludeFromTranslation')->defaultFalse()->end()
                    ->booleanNode('excludedFromSerialization')->defaultFalse()->end()
                    ->booleanNode('indexed')->defaultFalse()->end()
                    ->booleanNode('visible')->defaultTrue()->end()
                    ->booleanNode('expanded')->defaultFalse()->end()
                    ->booleanNode('required')->defaultFalse()->end()
                    ->booleanNode('metaDescriptionFallback')->defaultFalse()->end()
                    ->booleanNode('shareImage')->defaultFalse()->end()
                    ->variableNode('defaultValues')->end()
                    ->arrayNode('normalizationContext')
                        ->children()
                            ->arrayNode('groups')->scalarPrototype()->end()->end()
                            ->booleanNode('skip_null_value')->defaultTrue()->end()
                            ->booleanNode('jsonld_embed_context')->defaultFalse()->end()
                            ->booleanNode('enable_max_depth')->defaultTrue()->end()
                        ->end()
                    ->end()
                    ->arrayNode('serializationGroups')->scalarPrototype()->end()->end()
                ->end()
            ->end()
        ;

        return $node;
    }
}
