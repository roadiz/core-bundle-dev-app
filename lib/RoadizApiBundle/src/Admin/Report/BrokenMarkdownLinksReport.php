<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Report;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Parser\MarkdownParser;
use RZ\Roadiz\ApiBundle\Admin\State\AdminQueryFilters;
use RZ\Roadiz\ApiBundle\Admin\Usage\NodeUsageScope;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\NodeType\NodeTypeClassLocator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * `broken_markdown_links` report: node-sources of readable nodes (deleted excluded) whose Markdown
 * fields (among the fields the actor may view) link to a node they cannot reach. Roadiz has no
 * internal link syntax: a link is internal when its destination is a root-relative path, resolved
 * as public paths (and the `path` filter of `/api/admin/nodes`): `/{locale}/{node name or URL
 * alias}`, the locale being optional (default translation). A link is broken when its node is
 * deleted, has no node-source in the locale of the path, or is not published while the linking
 * node is. Paths designating no node (custom routes, documents, front-end pages…) and the home
 * page are not checked; neither are images nor absolute URLs. A target outside the actor's chroot
 * (or `under`) is neither listed nor counted.
 *
 * Links are extracted in PHP (CommonMark parser), from the node-sources whose fields hold a
 * root-relative link pattern: the items are counted and sliced after the extraction.
 */
final readonly class BrokenMarkdownLinksReport implements AdminReportInterface
{
    // ponytail: every candidate node-source is parsed on each page; beyond this bound the report is
    // a 422 (narrow it with `under`, `nodeType[]` or `locale`). Store extracted links if sites outgrow it.
    public const int MAX_SOURCES = 5000;

    public function __construct(
        private NodeReportScope $scope,
        private NodeUsageScope $usageScope,
        private AdminNodeRepository $nodeRepository,
        private TranslationRepository $translationRepository,
        private NodeTypeClassLocator $classLocator,
    ) {
    }

    #[\Override]
    public function getKey(): string
    {
        return 'broken_markdown_links';
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Broken Markdown links';
    }

    #[\Override]
    public function getDescription(): string
    {
        return 'Node-sources of readable nodes (deleted excluded) whose Markdown fields link (root-relative path, '
            .'resolved as public paths: /{locale}/{node name or URL alias}) to a readable node that is deleted, has no '
            .'node-source in the locale of the path, or is not published while the linking node is, sorted by node then '
            .'node-source: `node`, `nodeSource`, `locale`, `title`, `nodeType`, `status` and `links` (`field`, `url`, '
            .'`reason`: deleted, missingTranslation or unpublished, `target`: `id`, `status`). Paths designating no node '
            .'are not checked. More than '.self::MAX_SOURCES.' node-sources holding links is a 422.';
    }

    #[\Override]
    public function getParameters(): array
    {
        return [
            ['name' => 'locale', 'required' => false, 'description' => 'Translation locale of the node-sources (default: every locale), see /api/admin/translations.'],
            ...NodeReportScope::PARAMETERS,
        ];
    }

    #[\Override]
    public function isGranted(): bool
    {
        return $this->scope->isGranted();
    }

    #[\Override]
    public function run(array $filters, int $offset, int $limit): array
    {
        // Locales of the path prefixes (locale or override locale) and of a path without prefix.
        $prefixes = [];
        $unavailable = [];
        $translationId = null;
        $locale = AdminQueryFilters::string($filters, 'locale');
        foreach ($this->translationRepository->findAll() as $translation) {
            $prefixes[mb_strtolower($translation->getLocale())] = $translation->getLocale();
            if (null !== $override = $translation->getOverrideLocale()) {
                $prefixes[mb_strtolower($override)] ??= $translation->getLocale();
            }
            if (!$translation->isAvailable()) {
                // Public paths only resolve available translations: a link to another one is a 404.
                $unavailable[$translation->getLocale()] = true;
            }
            if ($locale === $translation->getLocale()) {
                $translationId = (int) $translation->getId();
            }
        }
        if (null !== $locale && null === $translationId) {
            throw new BadRequestHttpException(\sprintf('Unknown locale "%s", see /api/admin/translations.', $locale));
        }
        $defaultLocale = $this->translationRepository->findDefault()?->getLocale();
        [$nodeIds, $nodeTypes] = $this->scope->resolve($filters);

        $fields = [];
        foreach ($this->usageScope->viewableFields(fn (NodeTypeField $field) => FieldType::MARKDOWN_T === $field->getType() && (null === $nodeTypes || \in_array($field->getNodeTypeName(), $nodeTypes, true))) as $field) {
            $fields[$field->getNodeTypeName()]['class'] ??= $this->classLocator->getSourceEntityFullQualifiedClassName($field->getNodeType());
            $fields[$field->getNodeTypeName()]['fields'][$field->getName()] = $field->getVarName();
        }
        $sources = $this->nodeRepository->findSourcesWithMarkdownLinks($nodeIds, $fields, $translationId, self::MAX_SOURCES + 1);
        if (\count($sources) > self::MAX_SOURCES) {
            throw new UnprocessableEntityHttpException(\sprintf('More than %d node-sources hold links: narrow the report with "under", "nodeType[]" or "locale".', self::MAX_SOURCES));
        }

        // Internal links of each node-source: [field, url, locale of the path, identifier].
        $environment = new Environment();
        $environment->addExtension(new CommonMarkCoreExtension());
        $parser = new MarkdownParser($environment);
        $links = [];
        foreach ($sources as $index => $source) {
            foreach ($source['values'] as $name => $markdown) {
                foreach ($parser->parse($markdown)->iterator() as $node) {
                    if (!$node instanceof Link || !str_starts_with($url = $node->getUrl(), '/') || str_starts_with($url, '//')) {
                        continue;
                    }
                    $tokens = array_values(array_filter(explode('/', (string) preg_replace('/[?#].*$/s', '', $url)), fn (string $token) => '' !== $token));
                    $pathLocale = isset($tokens[0], $prefixes[mb_strtolower($tokens[0])]) ? $prefixes[mb_strtolower(array_shift($tokens))] : $defaultLocale;
                    if ([] !== $tokens) {
                        // Like NodesSourcesPathResolver, the identifier is the last token without its format extension.
                        $links[$index][] = [$name, $url, $pathLocale, mb_strtolower((string) preg_replace('/\.html$/i', '', $tokens[\count($tokens) - 1]))];
                    }
                }
            }
        }

        $targets = $this->nodeRepository->findPathTargets(array_values(array_unique(array_merge([], ...array_map(fn (array $sourceLinks) => array_column($sourceLinks, 3), $links)))));
        $readable = null !== $nodeIds ? array_flip($nodeIds) : null;
        $rows = [];
        foreach ($links as $index => $sourceLinks) {
            $broken = [];
            foreach ($sourceLinks as [$name, $url, $pathLocale, $identifier]) {
                $alias = $targets['aliases'][$identifier] ?? null;
                $named = null === $alias ? $targets['names'][$identifier] ?? null : null;
                $target = $alias ?? $named;
                if (null === $target || (null !== $readable && !isset($readable[$target['node']]))) {
                    continue;
                }
                $reason = match (true) {
                    NodeStatus::DELETED === $target['status'] => 'deleted',
                    isset($unavailable[$pathLocale]) => 'unavailableTranslation',
                    null !== $named && !\in_array($pathLocale, $named['locales'], true) => 'missingTranslation',
                    NodeStatus::PUBLISHED->getLabel() === $sources[$index]['status'] && NodeStatus::PUBLISHED !== $target['status'] => 'unpublished',
                    default => null,
                };
                if (null !== $reason) {
                    $broken[] = ['field' => $name, 'url' => $url, 'reason' => $reason, 'target' => ['id' => $target['node'], 'status' => $target['status']->getLabel()]];
                }
            }
            if ([] !== $broken) {
                $rows[] = [...array_diff_key($sources[$index], ['values' => true]), 'links' => $broken];
            }
        }

        return [$limit > 0 ? \array_slice($rows, $offset, $limit) : [], \count($rows)];
    }
}
