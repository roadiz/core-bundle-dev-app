<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminSearch;
use RZ\Roadiz\ApiBundle\Admin\Search\AdminSearchContributorInterface;
use RZ\Roadiz\ApiBundle\Admin\Search\AdminSearchQuery;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `GET /api/admin/search?search=`: one group per AdminSearchContributorInterface, each filtered
 * by its contributor in the query (readable items and viewable fields only, totals included),
 * paged by AdminGroupPager (`itemsPerPage`, `?group={key}&page=`).
 *
 * `search` is required (at least MIN_LENGTH characters, else 400). Node filters: `nodeType[]`,
 * `locale`, `status[]` and `under` (node id, 404 unless NodeVoter::READ is granted on it, so
 * inside the chroot).
 *
 * @implements AdminFilteredCollectionProviderInterface<AdminSearch>
 */
final readonly class AdminSearchProvider implements AdminFilteredCollectionProviderInterface
{
    public const int MIN_LENGTH = 2;

    /**
     * @param iterable<AdminSearchContributorInterface> $contributors
     */
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AuthorizationCheckerInterface $authorizationChecker,
        private AdminNodeRepository $nodeRepository,
        private AdminGroupPager $groupPager,
        #[AutowireIterator(AdminSearchContributorInterface::class)]
        private iterable $contributors,
    ) {
    }

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): AdminSearch
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $user = $this->adminAuthentication->getUser();

        $filters = $context['filters'] ?? [];
        $search = AdminQueryFilters::string($filters, 'search');
        if (null === $search || mb_strlen($search) < self::MIN_LENGTH) {
            throw new BadRequestHttpException(\sprintf('"search" must have at least %d characters.', self::MIN_LENGTH));
        }
        $under = null;
        if (null !== $underId = AdminQueryFilters::string($filters, 'under')) {
            $under = $this->nodeRepository->find(AdminQueryFilters::id($underId));
            if (null === $under || !$this->authorizationChecker->isGranted(NodeVoter::READ, $under)) {
                throw new NotFoundHttpException('Node not found.');
            }
        }
        $query = new AdminSearchQuery(
            $search,
            AdminQueryFilters::strings($filters, 'nodeType'),
            AdminQueryFilters::string($filters, 'locale'),
            $under,
            AdminQueryFilters::nodeStatuses($filters),
        );

        $groups = $this->groupPager->groups(
            $operation,
            $filters,
            $this->contributors,
            fn (AdminSearchContributorInterface $contributor, int $offset, int $limit) => $contributor->search($query, $offset, $limit),
            [
                'search' => $search,
                'nodeType' => $query->nodeTypes,
                'locale' => $query->locale,
                'status' => null !== $query->statuses ? array_map(fn (NodeStatus $status) => $status->getLabel(), $query->statuses) : null,
                'under' => $under?->getId(),
            ],
            'search',
        );

        return new AdminSearch($user, $search, $groups);
    }
}
