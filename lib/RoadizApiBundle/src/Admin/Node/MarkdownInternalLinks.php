<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Node;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Parser\MarkdownParser;
use RZ\Roadiz\ApiBundle\Admin\Usage\NodeUsageScope;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\NodeType\NodeTypeClassLocator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;

/**
 * Internal links of Markdown fields. Roadiz has no internal link syntax: a link is internal when
 * its destination is a root-relative path, resolved as public paths (and the `path` filter of
 * `/api/admin/nodes`): `/{locale}/{node name or URL alias}`, the locale prefix (locale or override
 * locale) being optional (default translation), the identifier being the last segment without its
 * `.html` format. Images, code and absolute URLs are not links.
 *
 * @internal
 */
final readonly class MarkdownInternalLinks
{
    /**
     * Bounds of the CommonMark parser (unbounded by default), so that a pathological value stored by an editor
     * (deeply nested blocks, thousands of delimiters on one line) cannot make every usage and report request costly.
     * Deeper blocks and further delimiters are read as text: links inside them are still found.
     */
    public const array PARSER_LIMITS = ['max_nesting_level' => 20, 'max_delimiters_per_line' => 1000];

    public function __construct(
        private NodeUsageScope $usageScope,
        private AdminNodeRepository $nodeRepository,
        private TranslationRepository $translationRepository,
        private NodeTypeClassLocator $classLocator,
    ) {
    }

    /**
     * Markdown fields the actor may view (NodeTypeFieldVoter::VIEW).
     *
     * @param non-empty-list<string>|null $nodeTypes node-type names, null for every node-type
     *
     * @return array<string, array{class: class-string<NodesSources>, fields: array<string, string>}> by node-type name:
     *                                                                                                the generated node-source class and its property names by field name
     */
    public function viewableFields(Actor $actor, ?array $nodeTypes = null): array
    {
        $fields = [];
        foreach ($this->usageScope->viewableFields($actor, fn (NodeTypeField $field) => FieldType::MARKDOWN_T === $field->getType() && (null === $nodeTypes || \in_array($field->getNodeTypeName(), $nodeTypes, true))) as $field) {
            $fields[$field->getNodeTypeName()]['class'] ??= $this->classLocator->getSourceEntityFullQualifiedClassName($field->getNodeType());
            $fields[$field->getNodeTypeName()]['fields'][$field->getName()] = $field->getVarName();
        }

        return $fields;
    }

    /**
     * Internal links of Markdown values, in field then text order.
     *
     * @template K of array-key
     *
     * @param array<K, array<string, string>> $values Markdown values by field name, by key
     *
     * @return array<K, list<array{string, string, string|null, string}>> `[field, url, locale of the path, lowercase
     *                                                                    identifier]` by key, keys without internal link omitted
     */
    public function extract(array $values): array
    {
        // Locales of the path prefixes (locale or override locale) and of a path without prefix.
        $prefixes = [];
        foreach ($this->translationRepository->findAll() as $translation) {
            $prefixes[mb_strtolower($translation->getLocale())] = $translation->getLocale();
            if (null !== $override = $translation->getOverrideLocale()) {
                $prefixes[mb_strtolower($override)] ??= $translation->getLocale();
            }
        }
        $defaultLocale = $this->translationRepository->findDefault()?->getLocale();

        $environment = new Environment(self::PARSER_LIMITS);
        $environment->addExtension(new CommonMarkCoreExtension());
        $parser = new MarkdownParser($environment);
        $links = [];
        foreach ($values as $key => $fieldValues) {
            foreach ($fieldValues as $name => $markdown) {
                foreach ($parser->parse($markdown)->iterator() as $node) {
                    if (!$node instanceof Link || !str_starts_with($url = $node->getUrl(), '/') || str_starts_with($url, '//')) {
                        continue;
                    }
                    $tokens = array_values(array_filter(explode('/', (string) preg_replace('/[?#].*$/s', '', $url)), fn (string $token) => '' !== $token));
                    $pathLocale = isset($tokens[0], $prefixes[mb_strtolower($tokens[0])]) ? $prefixes[mb_strtolower(array_shift($tokens))] : $defaultLocale;
                    if ([] !== $tokens) {
                        // Like NodesSourcesPathResolver, the identifier is the last token without its format extension.
                        $links[$key][] = [(string) $name, $url, $pathLocale, mb_strtolower((string) preg_replace('/\.html$/i', '', $tokens[\count($tokens) - 1]))];
                    }
                }
            }
        }

        return $links;
    }

    /**
     * Nodes the identifiers of the links designate, whatever their status, as
     * NodesSourcesRepository::findOneByIdentifierAndTranslation() resolves them: a URL alias first,
     * else a node name. Identifiers designating no node are omitted.
     *
     * @param array<array-key, list<array{string, string, string|null, string}>> $links as extract() returns them
     *
     * @return array<string, array{node: int, status: NodeStatus, locales: list<string>|null}> by identifier: `locales`
     *                                                                                         of the node-sources of a node designated by its node name, null for a URL alias
     */
    public function resolve(array $links): array
    {
        $identifiers = array_values(array_unique(array_merge([], ...array_map(fn (array $sourceLinks) => array_column($sourceLinks, 3), array_values($links)))));
        $targets = $this->nodeRepository->findPathTargets($identifiers);
        $resolved = [];
        foreach ($identifiers as $identifier) {
            if (isset($targets['aliases'][$identifier])) {
                $resolved[$identifier] = [...$targets['aliases'][$identifier], 'locales' => null];
            } elseif (isset($targets['names'][$identifier])) {
                $resolved[$identifier] = $targets['names'][$identifier];
            }
        }

        return $resolved;
    }
}
