<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use RZ\Roadiz\ApiBundle\Admin\Report\AdminReportInterface;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminReport;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminReportRow;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /api/admin/reports`: the AdminReportInterface services the actor may run (isGranted()),
 * sorted by key. `GET /api/admin/reports/{key}`: one page of the report items (`page`,
 * `itemsPerPage`), filtered by the report in its query. An unknown report is a 404, a report the
 * actor may not run a 403, an invalid parameter a 400.
 *
 * @implements AdminFilteredCollectionProviderInterface<AdminReport|AdminReportRow>
 */
final readonly class AdminReportProvider implements AdminFilteredCollectionProviderInterface
{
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

        $reports = [];
        foreach ($this->reports as $report) {
            if (isset($reports[$report->getKey()])) {
                throw new \LogicException(\sprintf('Two reports use the "%s" key.', $report->getKey()));
            }
            $reports[$report->getKey()] = $report;
        }
        ksort($reports, \SORT_STRING);

        $key = $uriVariables['key'] ?? null;
        if (null === $key) {
            return $this->pagination->paginateArray(
                array_values(array_filter($reports, fn (AdminReportInterface $report) => $report->isGranted())),
                fn (AdminReportInterface $report) => new AdminReport($user, $report->getKey(), $report->getLabel(), $report->getDescription(), $report->getParameters()),
                $operation,
                $context,
            );
        }

        $report = (\is_string($key) ? $reports[$key] ?? null : null) ?? throw new NotFoundHttpException('Report not found, see /api/admin/reports.');
        if (!$report->isGranted()) {
            throw new AccessDeniedHttpException(\sprintf('Access denied to the "%s" report.', $report->getKey()));
        }
        $filters = $context['filters'] ?? [];

        return $this->pagination->paginate(function (int $offset, int $limit) use ($report, $filters, $user): array {
            [$items, $total] = $report->run($filters, $offset, $limit);

            return [array_map(fn (array $values) => new AdminReportRow($user, $values), $items), $total];
        }, $operation, $context);
    }
}
