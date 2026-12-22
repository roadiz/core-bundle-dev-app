<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use RZ\Roadiz\ApiBundle\Admin\Report\AdminReportInterface;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminReport;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminReportRow;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Security\Actor;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * `GET /api/admin/reports`: the AdminReportInterface services the actor may run (isGranted()),
 * sorted by key; with `counts=true`, each report of the page is counted for the actor with the other
 * query parameters (count capped at COUNT_CAP, null when the report answers 400, 404 or 422 with
 * them). `GET /api/admin/reports/{key}`: one page of the report items (`page`,
 * `itemsPerPage`), filtered by the report in its query. An unknown report is a 404, a report the
 * actor may not run a 403, an invalid parameter a 400.
 *
 * @implements AdminFilteredCollectionProviderInterface<AdminReport|AdminReportRow>
 *
 * @internal
 */
final readonly class AdminReportProvider implements AdminFilteredCollectionProviderInterface
{
    /** Counts above are reported as COUNT_CAP and `capped` (a dashboard shows "999+"). */
    public const int COUNT_CAP = 999;

    /**
     * @param iterable<AdminReportInterface> $reports
     */
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AdminPagination $pagination,
        #[AutowireIterator(AdminReportInterface::class)]
        private iterable $reports,
    ) {
    }

    /**
     * @return TraversablePaginator<AdminReport>|TraversablePaginator<AdminReportRow>
     */
    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TraversablePaginator
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $user = $this->adminAuthentication->getUser();
        $actor = $this->adminAuthentication->getActor();

        $reports = [];
        foreach ($this->reports as $report) {
            if (isset($reports[$report->getKey()])) {
                throw new \LogicException(\sprintf('Two reports use the "%s" key.', $report->getKey()));
            }
            $reports[$report->getKey()] = $report;
        }
        ksort($reports, \SORT_STRING);

        $key = $uriVariables['key'] ?? null;
        $filters = $context['filters'] ?? [];
        if (null === $key) {
            $counted = AdminQueryFilters::boolean($filters, 'counts') ?? false;

            return $this->pagination->paginateArray(
                array_values(array_filter($reports, fn (AdminReportInterface $report) => $report->isGranted($actor))),
                function (AdminReportInterface $report) use ($user, $actor, $filters, $counted): AdminReport {
                    $count = $counted ? $this->count($report, $actor, $filters) : null;

                    return new AdminReport(
                        $user,
                        $report->getKey(),
                        $report->getLabel(),
                        $report->getDescription(),
                        $report->getParameters(),
                        null !== $count ? min($count, self::COUNT_CAP) : null,
                        null !== $count ? $count > self::COUNT_CAP : null,
                    );
                },
                $operation,
                $context,
            );
        }

        $report = (\is_string($key) ? $reports[$key] ?? null : null) ?? throw new NotFoundHttpException('Report not found, see /api/admin/reports.');
        if (!$report->isGranted($actor)) {
            throw new AccessDeniedHttpException(\sprintf('Access denied to the "%s" report.', $report->getKey()));
        }

        return $this->pagination->paginate(function (int $offset, int $limit) use ($report, $filters, $user, $actor): array {
            [$items, $total] = $report->run($actor, $filters, $offset, $limit);

            return [array_map(fn (array $values) => new AdminReportRow($user, $values), $items), $total];
        }, $operation, $context);
    }

    /**
     * Total of a granted report (no item fetched), null when it cannot run with these parameters
     * (missing or invalid parameter, unreadable `under`, bound exceeded): run it for the error.
     *
     * @param array<string, mixed> $filters
     */
    private function count(AdminReportInterface $report, Actor $actor, array $filters): ?int
    {
        try {
            return $report->run($actor, $filters, 0, 0)[1];
        } catch (BadRequestHttpException|NotFoundHttpException|UnprocessableEntityHttpException) {
            return null;
        }
    }
}
