<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Report;

use RZ\Roadiz\ApiBundle\Admin\State\AdminQueryFilters;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * `missing_translations` report: readable nodes (as `/api/admin/nodes`, deleted excluded) without
 * node-source in the required `locale`.
 */
final readonly class MissingTranslationsReport implements AdminReportInterface
{
    public function __construct(
        private NodeReportScope $scope,
        private AdminNodeRepository $nodeRepository,
        private TranslationRepository $translationRepository,
    ) {
    }

    #[\Override]
    public function getKey(): string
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
        return 'Readable nodes (deleted excluded) without node-source in `locale`, sorted by id: `node`, `nodeType`, '
            .'`status`, `title` (default translation, null without one) and `locales` (their node-sources).';
    }

    #[\Override]
    public function getParameters(): array
    {
        return [
            ['name' => 'locale', 'required' => true, 'description' => 'Translation locale, see /api/admin/translations.'],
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
        $locale = AdminQueryFilters::string($filters, 'locale')
            ?? throw new BadRequestHttpException('"locale" is required, see /api/admin/translations.');
        $translation = $this->translationRepository->findOneBy(['locale' => $locale])
            ?? throw new BadRequestHttpException(\sprintf('Unknown locale "%s", see /api/admin/translations.', $locale));
        [$nodeIds, $nodeTypes] = $this->scope->resolve($filters);

        [$rows, $total] = $this->nodeRepository->findMissingTranslation($nodeIds, $nodeTypes, (int) $translation->getId(), $offset, $limit);
        $locales = $this->nodeRepository->findSourceLocales(array_map(fn (array $row) => (int) $row['node'], $rows));

        return [array_map(fn (array $row) => [...$row, 'locales' => $locales[(int) $row['node']] ?? []], $rows), $total];
    }
}
