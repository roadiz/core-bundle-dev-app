<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Report;

use RZ\Roadiz\ApiBundle\Admin\State\AdminQueryFilters;
use RZ\Roadiz\ApiBundle\Admin\Usage\NodeUsageScope;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Nodes a node report may list, as `/api/admin/nodes`: NodeVoter::READ (ROLE_ACCESS_NODES, inside
 * the actor's chroot), restricted by the common parameters `under` and `nodeType[]`.
 */
final readonly class NodeReportScope
{
    public const array PARAMETERS = [
        ['name' => 'under', 'required' => false, 'description' => 'Node id: only its subtree, the node included (404 unless readable).'],
        ['name' => 'nodeType[]', 'required' => false, 'description' => 'Node-type names.'],
    ];

    public function __construct(
        private NodeUsageScope $scope,
        private AdminNodeRepository $nodeRepository,
        private ActorAuthorizationChecker $authorizationChecker,
    ) {
    }

    public function isGranted(Actor $actor): bool
    {
        return $this->authorizationChecker->isGranted($actor, NodeVoter::SEARCH);
    }

    /**
     * Ids of the readable nodes (null for every node, an empty list for none) and the node-types
     * of `nodeType[]` (null for every node-type).
     *
     * @param array<string, mixed> $filters query parameters
     *
     * @return array{list<int>|null, non-empty-list<string>|null}
     */
    public function resolve(Actor $actor, array $filters): array
    {
        $under = null;
        if (null !== $underId = AdminQueryFilters::string($filters, 'under')) {
            $under = $this->nodeRepository->find(AdminQueryFilters::id($underId));
            if (null === $under || !$this->authorizationChecker->isGranted($actor, NodeVoter::READ, $under)) {
                throw new NotFoundHttpException('Node not found.');
            }
        }

        return [$this->scope->nodeIds($actor, $under), AdminQueryFilters::strings($filters, 'nodeType')];
    }
}
