<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Report;

use RZ\Roadiz\ApiBundle\Admin\Listing\AdminListingInterface;
use RZ\Roadiz\ApiBundle\Admin\Node\TranslationFieldState;
use RZ\Roadiz\ApiBundle\Admin\State\AdminQueryFilters;
use RZ\Roadiz\ApiBundle\Admin\Usage\NodeUsageScope;
use RZ\Roadiz\ApiBundle\Repository\AdminLogEntryRepository;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;
use RZ\Roadiz\CoreBundle\NodeType\NodeTypeClassLocator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * `missing_translations` report: readable nodes (as `/api/admin/nodes`, deleted excluded) without
 * node-source in the required `locale`, counted and sliced in the query. With `compareFields=true`,
 * also the nodes whose node-source in `locale` leaves a translatable field (among the fields the
 * actor may view) empty while it is filled in the default translation, or holds the same value as
 * in the default translation (TranslationFieldState).
 *
 * Fields are compared in PHP, on the column values of the node-sources in `locale` and in the
 * default translation (relations and virtual fields are not compared); then the nodes are counted
 * and sliced in the query.
 *
 * @internal
 */
final readonly class MissingTranslationsReport implements AdminReportInterface, AdminListingInterface
{
    use AdminReportListingTrait;

    // ponytail: with `compareFields`, every translated node of the scope is compared on each page; beyond
    // this bound the report is a 422 (narrow it with `under` or `nodeType[]`). Store translation states if sites outgrow it.
    public const int MAX_SOURCES = 5000;

    public function __construct(
        private NodeReportScope $scope,
        private NodeUsageScope $usageScope,
        private AdminNodeRepository $nodeRepository,
        private AdminLogEntryRepository $logEntryRepository,
        private TranslationRepository $translationRepository,
        private DecoratedNodeTypes $nodeTypes,
        private NodeTypeClassLocator $classLocator,
    ) {
    }

    #[\Override]
    public static function getResourceClass(): string
    {
        return Node::class;
    }

    #[\Override]
    public static function getOperation(): string
    {
        return 'missing_translations';
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Missing translations';
    }

    #[\Override]
    public function getDescription(): string
    {
        return 'Readable nodes (deleted excluded) without node-source in `locale`, and with `compareFields=true` those whose '
            .'node-source in `locale` leaves a translatable field empty while filled in the default translation, or identical '
            .'to it, sorted by id: `node`, `nodeName`, `nodeType`, `status`, `title` (default translation, null without one), `locales` '
            .'(their node-sources), `nodeSource` (in `locale`, null without one), `emptyFields` and `identicalFields` (null '
            .'unless compared), `updatedAt` and `defaultUpdatedAt` (date of the latest version of the node-source in `locale` '
            .'and in the default translation). With `compareFields=true`, more than '.self::MAX_SOURCES.' translated nodes to '
            .'compare is a 422.';
    }

    #[\Override]
    public function getParameters(): array
    {
        return [
            ['name' => 'locale', 'required' => true, 'description' => 'Translation locale, see /api/admin/translations.'],
            ['name' => 'compareFields', 'required' => false, 'description' => 'true to also list translated nodes whose translatable fields are empty or identical to the default translation (at most '.self::MAX_SOURCES.' translated nodes, else 422).'],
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
        $locale = AdminQueryFilters::string($filters, 'locale')
            ?? throw new BadRequestHttpException('"locale" is required, see /api/admin/translations.');
        $translation = $this->translationRepository->findOneBy(['locale' => $locale])
            ?? throw new BadRequestHttpException(\sprintf('Unknown locale "%s", see /api/admin/translations.', $locale));
        $compare = AdminQueryFilters::boolean($filters, 'compareFields') ?? false;
        [$nodeIds, $nodeTypes] = $this->scope->resolve($actor, $filters);
        $default = $compare ? $this->translationRepository->findOneBy(['defaultTranslation' => true]) : null;

        // Untranslated fields of the node-sources in `locale`, by node id.
        $untranslated = [];
        if (null !== $default && $default->getId() !== $translation->getId()) {
            $fields = [];
            foreach ($this->usageScope->viewableFields($actor, fn (NodeTypeField $field) => $field->isTranslatable() && (null === $nodeTypes || \in_array($field->getNodeTypeName(), $nodeTypes, true))) as $field) {
                $fields[$field->getNodeTypeName()]['class'] ??= $this->classLocator->getSourceEntityFullQualifiedClassName($field->getNodeType());
                $fields[$field->getNodeTypeName()]['fields'][$field->getName()] = $field->getVarName();
            }
            $pairs = $this->nodeRepository->findTranslationPairs($nodeIds, $fields, (int) $translation->getId(), (int) $default->getId(), self::MAX_SOURCES + 1);
            if (\count($pairs) > self::MAX_SOURCES) {
                throw new UnprocessableEntityHttpException(\sprintf('More than %d translated nodes to compare: narrow the report with "under" or "nodeType[]".', self::MAX_SOURCES));
            }
            foreach ($pairs as $pair) {
                $empty = [];
                $identical = [];
                foreach ($pair['defaultValues'] as $name => $defaultValue) {
                    match (TranslationFieldState::of($defaultValue, $pair['values'][$name] ?? null)) {
                        TranslationFieldState::EMPTY_TO => $empty[] = $name,
                        TranslationFieldState::IDENTICAL => $identical[] = $name,
                        default => null,
                    };
                }
                if ([] !== $empty || [] !== $identical) {
                    $untranslated[$pair['node']] = ['nodeSource' => $pair['nodeSource'], 'emptyFields' => $empty, 'identicalFields' => $identical];
                }
            }
        }

        [$rows, $total] = $this->nodeRepository->findMissingTranslation($nodeIds, $nodeTypes, (int) $translation->getId(), array_keys($untranslated), $offset, $limit);
        $nodes = array_map(fn (array $row) => (int) $row['node'], $rows);
        $locales = $this->nodeRepository->findSourceLocales($nodes);

        // Latest version dates of the listed node-sources, by generated class (as Gedmo stores it).
        $ids = [];
        foreach ($rows as $row) {
            $class = $this->sourceClass((string) $row['nodeType']);
            foreach ([$row['defaultSource'], $untranslated[(int) $row['node']]['nodeSource'] ?? null] as $sourceId) {
                if (null !== $class && null !== $sourceId) {
                    $ids[$class][] = (string) $sourceId;
                }
            }
        }
        $dates = $this->logEntryRepository->findLatestVersionDates($ids);
        $date = fn (array $row, mixed $sourceId) => null !== $sourceId ? $dates[$this->sourceClass((string) $row['nodeType']) ?? ''][(string) $sourceId] ?? null : null;

        return [array_map(fn (array $row, int $node) => [
            'node' => $node,
            'nodeName' => $row['nodeName'],
            'nodeType' => $row['nodeType'],
            'status' => $row['status'],
            'title' => $row['title'],
            'locales' => $locales[$node] ?? [],
            'nodeSource' => $untranslated[$node]['nodeSource'] ?? null,
            'emptyFields' => $compare ? $untranslated[$node]['emptyFields'] ?? [] : null,
            'identicalFields' => $compare ? $untranslated[$node]['identicalFields'] ?? [] : null,
            'updatedAt' => $date($row, $untranslated[$node]['nodeSource'] ?? null),
            'defaultUpdatedAt' => $date($row, $row['defaultSource']),
        ], $rows, $nodes), $total];
    }

    #[\Override]
    public function row(object|array $item): array
    {
        \assert(\is_array($item));

        return ['id' => $item['node'], 'label' => $item['title'] ?? $item['nodeName']];
    }

    /**
     * Generated node-source class of a node-type, null for an unknown node-type.
     */
    private function sourceClass(string $nodeTypeName): ?string
    {
        $nodeType = $this->nodeTypes->get($nodeTypeName);

        return null !== $nodeType ? $this->classLocator->getSourceEntityFullQualifiedClassName($nodeType) : null;
    }
}
