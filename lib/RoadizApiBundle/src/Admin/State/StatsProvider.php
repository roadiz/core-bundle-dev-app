<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminStats;
use RZ\Roadiz\ApiBundle\Repository\AdminDocumentRepository;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Node\NodeOffspringResolverInterface;
use RZ\Roadiz\CoreBundle\Security\Authorization\Chroot\NodeChrootResolver;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `GET /api/admin/stats[?under={id}]`: aggregates counted in the query with the same filtering
 * as the collections, so that they only count what the actor may list. Nodes (NodeVoter::SEARCH,
 * i.e. ROLE_ACCESS_NODES) are restricted to the actor's chroot, or to the subtree of `under`
 * (404 unless NodeVoter::READ is granted on it, so inside the chroot), deleted nodes excluded;
 * documents (ROLE_ACCESS_DOCUMENTS) are filtered as `/api/admin/documents`. A section is null
 * without its role.
 *
 * @implements AdminFilteredCollectionProviderInterface<AdminStats>
 */
final readonly class StatsProvider implements AdminFilteredCollectionProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AuthorizationCheckerInterface $authorizationChecker,
        private NodeChrootResolver $chrootResolver,
        private NodeOffspringResolverInterface $offspringResolver,
        private AdminNodeRepository $nodeRepository,
        private AdminDocumentRepository $documentRepository,
    ) {
    }

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): AdminStats
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $user = $this->adminAuthentication->getUser();

        $under = null;
        if (null !== $underId = AdminQueryFilters::string($context['filters'] ?? [], 'under')) {
            $under = $this->nodeRepository->find(AdminQueryFilters::id($underId));
            if (null === $under || !$this->authorizationChecker->isGranted(NodeVoter::READ, $under)) {
                throw new NotFoundHttpException('Node not found.');
            }
        }

        $nodes = null;
        if ($this->authorizationChecker->isGranted(NodeVoter::SEARCH)) {
            // A readable `under` is inside the chroot: its subtree is a subset of the chroot scope.
            $root = $under ?? $this->chrootResolver->getChroot($user);
            $scope = null !== $root ? $this->offspringResolver->getAllOffspringIds($root) : null;
            $byStatus = $this->nodeRepository->countByStatus($scope);
            $nodes = [
                'total' => array_sum($byStatus),
                'byNodeType' => self::rows($this->nodeRepository->countByNodeType($scope), 'nodeType'),
                'byStatus' => self::rows($byStatus, 'status'),
                'sourcesByLocale' => self::rows($this->nodeRepository->countSourcesByLocale($scope), 'locale'),
            ];
        }

        $documents = null;
        if ($this->authorizationChecker->isGranted('ROLE_ACCESS_DOCUMENTS')) {
            // CustomFormAnswerVoter::READ of Core only needs this role, for every answer.
            $byMimeType = $this->documentRepository->countByMimeType($this->authorizationChecker->isGranted('ROLE_ACCESS_CUSTOMFORMS'));
            $documents = [
                'total' => array_sum($byMimeType),
                'byMimeType' => self::rows($byMimeType, 'mimeType'),
            ];
        }

        return new AdminStats($user, $under?->getId(), $nodes, $documents);
    }

    /**
     * @template K of string
     *
     * @param array<array-key, int> $counts
     * @param K                     $key
     *
     * @return list<array<K|'count', string|int>>
     */
    private static function rows(array $counts, string $key): array
    {
        return array_map(fn (int|string $value, int $count) => [$key => (string) $value, 'count' => $count], array_keys($counts), array_values($counts));
    }
}
