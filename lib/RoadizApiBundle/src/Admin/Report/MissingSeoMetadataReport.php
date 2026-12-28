<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Report;

use RZ\Roadiz\ApiBundle\Admin\State\AdminQueryFilters;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;
use RZ\Roadiz\CoreBundle\NodeType\NodeTypeClassLocator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * `missing_seo_metadata` report: published node-sources of readable nodes of reachable
 * node-types, open to search engines (`noIndex` off), without effective meta title or
 * meta-description, as computed by NodesSourcesHead: an empty meta title falls back on the
 * title, an empty meta-description on the `metaDescriptionFallback` field, and a
 * meta-description of 20 characters or less is not used.
 *
 * @internal
 */
final readonly class MissingSeoMetadataReport implements AdminReportInterface
{
    public function __construct(
        private NodeReportScope $scope,
        private AdminNodeRepository $nodeRepository,
        private TranslationRepository $translationRepository,
        private DecoratedNodeTypes $nodeTypes,
        private NodeTypeClassLocator $classLocator,
    ) {
    }

    #[\Override]
    public function getKey(): string
    {
        return 'missing_seo_metadata';
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Missing SEO metadata';
    }

    #[\Override]
    public function getDescription(): string
    {
        return 'Published node-sources of readable nodes of reachable node-types, not hidden from search engines, '
            .'without meta title (nor title) or without a meta-description (nor metaDescriptionFallback field) longer '
            .'than 20 characters, sorted by node then node-source: `node`, `nodeSource`, `locale`, `title`, '
            .'`nodeType` and `missing` (`metaTitle`, `metaDescription`).';
    }

    #[\Override]
    public function getParameters(): array
    {
        return [
            ['name' => 'locale', 'required' => false, 'description' => 'Translation locale (default: every locale), see /api/admin/translations.'],
            ...NodeReportScope::PARAMETERS,
        ];
    }

    #[\Override]
    public function isGranted(Actor $actor): bool
    {
        return $this->scope->isGranted($actor);
    }

    #[\Override]
    public function run(Actor $actor, array $filters, int $offset, int $limit): array
    {
        $translationId = null;
        if (null !== $locale = AdminQueryFilters::string($filters, 'locale')) {
            $translation = $this->translationRepository->findOneBy(['locale' => $locale])
                ?? throw new BadRequestHttpException(\sprintf('Unknown locale "%s", see /api/admin/translations.', $locale));
            $translationId = (int) $translation->getId();
        }
        [$nodeIds, $nodeTypeNames] = $this->scope->resolve($actor, $filters);

        $reachable = [];
        foreach ($this->nodeTypes->allReachable() as $nodeType) {
            if (null === $nodeTypeNames || \in_array($nodeType->getName(), $nodeTypeNames, true)) {
                $reachable[] = $nodeType->getName();
            }
        }
        if ([] === $reachable) {
            return [[], 0];
        }

        [$rows, $total] = $this->nodeRepository->findSourcesMissingSeoMetadata($nodeIds, $reachable, array_intersect_key(self::descriptionFallbacks($this->nodeTypes, $this->classLocator), array_flip($reachable)), $translationId, $offset, $limit);

        return [array_map(fn (array $row) => [
            'node' => $row['node'],
            'nodeSource' => $row['nodeSource'],
            'locale' => $row['locale'],
            'title' => $row['title'],
            'nodeType' => $row['nodeType'],
            'missing' => array_keys(array_filter(['metaTitle' => $row['metaTitleMissing'], 'metaDescription' => $row['metaDescriptionMissing']])),
        ], $rows), $total];
    }

    /**
     * Field used as meta-description when it is empty (`metaDescriptionFallback`), by reachable node-type name.
     *
     * @return array<string, array{class: class-string<NodesSources>, property: string}>
     */
    public static function descriptionFallbacks(DecoratedNodeTypes $nodeTypes, NodeTypeClassLocator $classLocator): array
    {
        $fallbacks = [];
        foreach ($nodeTypes->allReachable() as $nodeType) {
            foreach ($nodeType->getFields() as $field) {
                if ($field instanceof NodeTypeField && $field->isMetaDescriptionFallback()) {
                    /** @var class-string<NodesSources> $class */
                    $class = $classLocator->getSourceEntityFullQualifiedClassName($nodeType);
                    $fallbacks[$nodeType->getName()] = ['class' => $class, 'property' => $field->getVarName()];
                }
            }
        }

        return $fallbacks;
    }
}
