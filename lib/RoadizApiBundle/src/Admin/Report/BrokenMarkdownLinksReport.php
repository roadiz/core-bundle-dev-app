<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Report;

use RZ\Roadiz\ApiBundle\Admin\Node\MarkdownInternalLinks;
use RZ\Roadiz\ApiBundle\Admin\State\AdminQueryFilters;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * `broken_markdown_links` report: node-sources of readable nodes (deleted excluded) whose Markdown
 * fields (among the fields the actor may view) link to a node they cannot reach. Internal links are
 * extracted and resolved by MarkdownInternalLinks. A link is broken when its node is
 * deleted, has no node-source in the locale of the path, or is not published while the linking
 * node is. Paths designating no node (custom routes, documents, front-end pages…) and the home
 * page are not checked; neither are images nor absolute URLs. A target outside the actor's chroot
 * (or `under`) is neither listed nor counted.
 *
 * Links are extracted in PHP (CommonMark parser), from the node-sources whose fields hold a
 * root-relative link pattern: the items are counted and sliced after the extraction.
 *
 * @internal
 */
final readonly class BrokenMarkdownLinksReport implements AdminReportInterface
{
    // ponytail: every candidate node-source is parsed on each page; beyond this bound the report is
    // a 422 (narrow it with `under`, `nodeType[]` or `locale`). Store extracted links if sites outgrow it.
    public const int MAX_SOURCES = 5000;

    public function __construct(
        private NodeReportScope $scope,
        private MarkdownInternalLinks $links,
        private AdminNodeRepository $nodeRepository,
        private TranslationRepository $translationRepository,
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
    public function isGranted(Actor $actor): bool
    {
        return $this->scope->isGranted($actor);
    }

    #[\Override]
    public function run(Actor $actor, array $filters, int $offset, int $limit): array
    {
        $unavailable = [];
        $translationId = null;
        $locale = AdminQueryFilters::string($filters, 'locale');
        foreach ($this->translationRepository->findAll() as $translation) {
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
        [$nodeIds, $nodeTypes] = $this->scope->resolve($actor, $filters);

        $sources = $this->nodeRepository->findSourcesWithMarkdownLinks(
            $nodeIds,
            $this->links->viewableFields($actor, $nodeTypes),
            [AdminNodeRepository::MARKDOWN_LINK_PATTERNS],
            $translationId,
            false,
            self::MAX_SOURCES + 1,
        );
        if (\count($sources) > self::MAX_SOURCES) {
            throw new UnprocessableEntityHttpException(\sprintf('More than %d node-sources hold links: narrow the report with "under", "nodeType[]" or "locale".', self::MAX_SOURCES));
        }

        $links = $this->links->extract(array_column($sources, 'values'));
        $targets = $this->links->resolve($links);
        $readable = null !== $nodeIds ? array_flip($nodeIds) : null;
        $rows = [];
        foreach ($links as $index => $sourceLinks) {
            $broken = [];
            foreach ($sourceLinks as [$name, $url, $pathLocale, $identifier]) {
                $target = $targets[$identifier] ?? null;
                if (null === $target || (null !== $readable && !isset($readable[$target['node']]))) {
                    continue;
                }
                $reason = match (true) {
                    NodeStatus::DELETED === $target['status'] => 'deleted',
                    isset($unavailable[$pathLocale]) => 'unavailableTranslation',
                    null !== $target['locales'] && !\in_array($pathLocale, $target['locales'], true) => 'missingTranslation',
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
