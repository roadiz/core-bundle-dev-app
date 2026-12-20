<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminUsageCounts;
use RZ\Roadiz\ApiBundle\Admin\Usage\AdminUsageContributorInterface;
use RZ\Roadiz\ApiBundle\Admin\Usage\AdminUsageContributors;
use RZ\Roadiz\ApiBundle\Admin\Usage\AdminUsageCounterInterface;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * `GET /api/admin/{resource}/usage_counts?id[]=…` of any entity with a usage operation: the totals
 * of its usage groups for at most MAX_IDS entities. The operation declares the same
 * `roadiz_api.usage: {class, security}` as the usage operation: each subject is loaded and must be
 * granted by `security`, else it is left out (as unknown ids).
 *
 * Each group is counted as its `/usage` total: AdminUsageCounterInterface::countMany() for all the
 * subjects at once (one query per declared reference), else getUsage($subject, 0, 0) per subject.
 *
 * @implements AdminFilteredCollectionProviderInterface<AdminUsageCounts>
 */
final readonly class AdminUsageCountsProvider implements AdminFilteredCollectionProviderInterface
{
    public const int MAX_IDS = 100;

    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AdminSubject $adminSubject,
        private AdminUsageContributors $contributors,
    ) {
    }

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): AdminUsageCounts
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $user = $this->adminAuthentication->getUser();

        /** @var array<string, mixed> $filters */
        $filters = $context['filters'] ?? [];
        $ids = AdminQueryFilters::strings($filters, 'id') ?? throw new BadRequestHttpException('"id" must list at least one id, e.g. id[]=1&id[]=2.');
        $ids = array_values(array_unique($ids));
        if (\count($ids) > self::MAX_IDS) {
            throw new BadRequestHttpException(\sprintf('"id" lists at most %d ids.', self::MAX_IDS));
        }

        $subjects = $this->adminSubject->findMany($operation, AdminUsageProvider::EXTRA_PROPERTY, $ids);
        $groups = [];
        foreach ($subjects as $subject) {
            $groups[(string) $this->adminSubject->id($subject)] = [];
        }
        $keys = [];
        foreach ([] !== $subjects ? $this->contributors->forClass($subjects[0]::class) : [] as $contributor) {
            $supported = array_values(array_filter($subjects, $contributor->supports(...)));
            if ([] === $supported) {
                continue;
            }
            if (isset($keys[$contributor->getKey()])) {
                throw new \LogicException(\sprintf('Two usage contributors use the "%s" key.', $contributor->getKey()));
            }
            $keys[$contributor->getKey()] = true;
            if ($contributor instanceof AdminUsageCounterInterface) {
                try {
                    $counts = $contributor->countMany($supported);
                } catch (UnprocessableEntityHttpException) {
                    $counts = null; // too large to compute: null for every subject
                }
                foreach ($supported as $subject) {
                    $id = $this->adminSubject->id($subject);
                    $groups[(string) $id][$contributor->getKey()] = null !== $counts ? $counts[$id] ?? 0 : null;
                }
                continue;
            }
            foreach ($supported as $subject) {
                $groups[(string) $this->adminSubject->id($subject)][$contributor->getKey()] = $this->total($contributor, $subject);
            }
        }

        $items = [];
        foreach ($groups as $id => $counts) {
            $items[(string) $id] = [
                'groups' => new \ArrayObject($counts),
                'total' => \in_array(null, $counts, true) ? null : array_sum($counts),
            ];
        }

        return new AdminUsageCounts($user, new \ArrayObject($items));
    }

    /**
     * Total of one subject, null when the group is too large to compute.
     */
    private function total(AdminUsageContributorInterface $contributor, object $subject): ?int
    {
        try {
            return $contributor->getUsage($subject, 0, 0)[1];
        } catch (UnprocessableEntityHttpException) {
            return null;
        }
    }
}
