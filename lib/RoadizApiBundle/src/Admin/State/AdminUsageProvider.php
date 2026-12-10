<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use RZ\Roadiz\ApiBundle\Admin\Node\ReachablePages;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminUsage;
use RZ\Roadiz\ApiBundle\Admin\Usage\AdminUsageContributorInterface;
use RZ\Roadiz\ApiBundle\Admin\Usage\NodeUsageScope;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * `GET /api/admin/{resource}/{id}/usage` of any entity. The operation declares the extra property
 * `roadiz_api.usage: {class: <entity class>, security: <expression>}`: the subject is loaded by
 * its id and must be granted by `security` (default `is_granted('READ', object)`, `object` being
 * the entity), else null (404) before anything else is read (see AdminSubject).
 *
 * Then one group per AdminUsageContributorInterface supporting the subject, each filtered by its
 * contributor (readable items only, totals included), paged by AdminGroupPager: at most
 * `itemsPerPage` (default 50, 1 to 100) items per group, `next` links the next page of a group
 * (`?group={key}&page=`), which returns this group alone. An unknown group is a 400.
 *
 * An item with a `node` id gets its `page` (ReachablePages): the node, or the closest reachable
 * ancestor of a block, null when there is none the actor may read.
 *
 * @implements ProviderInterface<AdminUsage>
 */
final readonly class AdminUsageProvider implements ProviderInterface
{
    public const string EXTRA_PROPERTY = 'roadiz_api.usage';
    public const int ITEMS_PER_GROUP = AdminGroupPager::ITEMS_PER_GROUP;
    public const int MAX_ITEMS_PER_GROUP = AdminGroupPager::MAX_ITEMS_PER_GROUP;

    /**
     * @param iterable<AdminUsageContributorInterface> $contributors
     */
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AdminSubject $adminSubject,
        private AdminGroupPager $groupPager,
        private ReachablePages $reachablePages,
        private NodeUsageScope $nodeUsageScope,
        #[AutowireIterator(AdminUsageContributorInterface::class)]
        private iterable $contributors,
    ) {
    }

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ?AdminUsage
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $this->adminAuthentication->getUser();

        $subject = $this->adminSubject->find($operation, self::EXTRA_PROPERTY, $uriVariables['id'] ?? null);
        if (null === $subject) {
            return null;
        }
        $id = $this->adminSubject->id($subject);

        $contributors = [];
        foreach ($this->contributors as $contributor) {
            if ($contributor->supports($subject)) {
                $contributors[] = $contributor;
            }
        }
        $groups = $this->groupPager->groups(
            $operation,
            $context['filters'] ?? [],
            $contributors,
            fn (AdminUsageContributorInterface $contributor, int $offset, int $limit) => $this->withPages($contributor->getUsage($subject, $offset, $limit)),
            ['id' => $id],
            'usage',
        );

        return new AdminUsage($subject, $id, $groups);
    }

    /**
     * @param array{list<array<string, mixed>>, int} $usage
     *
     * @return array{list<array<string, mixed>>, int}
     */
    private function withPages(array $usage): array
    {
        [$items, $total] = $usage;
        $nodeIds = array_values(array_filter(array_column($items, 'node'), \is_int(...)));
        if ([] === $nodeIds) {
            return $usage;
        }
        $pages = $this->reachablePages->forNodes($nodeIds, $this->nodeUsageScope->nodeIds($this->adminAuthentication->getActor()));

        return [
            array_map(fn (array $item) => \is_int($item['node'] ?? null) ? [...$item, 'page' => $pages[$item['node']] ?? null] : $item, $items),
            $total,
        ];
    }
}
