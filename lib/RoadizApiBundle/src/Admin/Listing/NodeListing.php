<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Listing;

use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use RZ\Roadiz\ApiBundle\Admin\State\AdminQueryFilters;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Node\NodeOffspringResolverInterface;
use RZ\Roadiz\CoreBundle\Repository\NotPublishedNodesSourcesRepository;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Chroot\NodeChrootResolver;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Nodes inside the actor's chroot (chroot included, as NodeVoter::READ), all statuses but
 * deleted by default, filtered in the query so that totals only count readable nodes. A `parent`
 * outside the chroot is a 404. Served by `GET /api/admin/nodes`.
 *
 * @experimental the contract may still change
 */
final readonly class NodeListing implements AdminListingInterface
{
    public function __construct(
        private ActorAuthorizationChecker $authorizationChecker,
        private NodeChrootResolver $chrootResolver,
        private NodeOffspringResolverInterface $offspringResolver,
        private AdminNodeRepository $nodeRepository,
        private TranslationRepository $translationRepository,
        private NotPublishedNodesSourcesRepository $nodesSourcesRepository,
    ) {
    }

    #[\Override]
    public static function getResourceClass(): string
    {
        return Node::class;
    }

    #[\Override]
    public static function getOperation(): ?string
    {
        return null;
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Nodes';
    }

    #[\Override]
    public function getDescription(): string
    {
        return 'Nodes the user may read, all statuses but deleted by default, sorted by id.';
    }

    #[\Override]
    public function getFilters(): array
    {
        return [
            new AdminListingFilter('search', 'string', 'Titles and node names.'),
            new AdminListingFilter('nodeType', 'strings', 'Node-type names.'),
            new AdminListingFilter('status', 'enums', 'Statuses (all but deleted by default).', values: array_keys(NodeStatus::allLabelsAndValues())),
            new AdminListingFilter('parent', 'id', 'Parent node id (404 when not readable).'),
            new AdminListingFilter('tags', 'ids', 'Tag ids (any of them).'),
            new AdminListingFilter('nodeName', 'string', 'Exact node name.'),
            new AdminListingFilter('path', 'string', 'Path as in public URLs (`/en/about`, `/` for the home), drafts included.'),
            new AdminListingFilter('visible', 'boolean', 'Visible nodes.'),
            new AdminListingFilter('locked', 'boolean', 'Locked nodes.'),
            new AdminListingFilter('shadow', 'boolean', 'Shadow nodes.'),
            new AdminListingFilter('container', 'boolean', 'Container nodes (children hidden from the tree, listed by `parent`).'),
            new AdminListingFilter('createdAt', 'dateRange', 'Creation date.'),
            new AdminListingFilter('updatedAt', 'dateRange', 'Last update date.'),
            new AdminListingFilter('order', 'map', 'Sort, `asc` or `desc` (then by id).', values: AdminNodeRepository::ORDER_FIELDS),
        ];
    }

    #[\Override]
    public function isGranted(Actor $actor): bool
    {
        return $this->authorizationChecker->isGranted($actor, NodeVoter::SEARCH);
    }

    #[\Override]
    public function count(Actor $actor, array $filters): int
    {
        $queryBuilder = $this->createQueryBuilder($actor, $filters);

        return null === $queryBuilder ? 0 : \count(new Paginator($queryBuilder->getQuery(), false));
    }

    #[\Override]
    public function page(Actor $actor, array $filters, int $offset, int $limit): array
    {
        $queryBuilder = $this->createQueryBuilder($actor, $filters);
        if (null === $queryBuilder) {
            return [[], 0];
        }
        $paginator = new Paginator($queryBuilder->setFirstResult($offset)->setMaxResults($limit)->getQuery(), false);

        return [iterator_to_array($paginator, false), \count($paginator)];
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return QueryBuilder|null null when no node can match (unknown path)
     */
    private function createQueryBuilder(Actor $actor, array $query): ?QueryBuilder
    {
        $chroot = $this->chrootResolver->getChroot($actor->token?->getUser());
        $scope = null !== $chroot ? $this->offspringResolver->getAllOffspringIds($chroot) : null;

        $filters = [];
        foreach (['search', 'nodeName'] as $name) {
            if (null !== $value = AdminQueryFilters::string($query, $name)) {
                $filters[$name] = $value;
            }
        }
        if (null !== $nodeTypes = AdminQueryFilters::strings($query, 'nodeType')) {
            $filters['nodeTypes'] = $nodeTypes;
        }
        if (null !== $statuses = AdminQueryFilters::nodeStatuses($query)) {
            $filters['statuses'] = $statuses;
        }
        if (null !== $tags = AdminQueryFilters::strings($query, 'tags')) {
            $filters['tags'] = array_map(AdminQueryFilters::id(...), $tags);
        }
        if (null !== $parent = AdminQueryFilters::string($query, 'parent')) {
            $parentNode = $this->nodeRepository->find(AdminQueryFilters::id($parent));
            if (null === $parentNode || !$this->authorizationChecker->isGranted($actor, NodeVoter::READ, $parentNode)) {
                throw new NotFoundHttpException('Parent node not found.');
            }
            $filters['parent'] = (int) $parentNode->getId();
        }
        foreach (['visible', 'locked', 'shadow', 'container'] as $name) {
            if (null !== $value = AdminQueryFilters::boolean($query, $name)) {
                $filters[$name] = $value;
            }
        }
        foreach (['createdAt' => 'created', 'updatedAt' => 'updated'] as $name => $prefix) {
            foreach (AdminQueryFilters::map($query, $name) as $bound => $value) {
                if (!\in_array($bound, ['after', 'before'], true) || !\is_string($value)) {
                    throw new BadRequestHttpException(\sprintf('"%s" accepts "after" and "before" dates.', $name));
                }
                try {
                    $filters[$prefix.ucfirst($bound)] = new \DateTimeImmutable($value);
                } catch (\Exception) {
                    throw new BadRequestHttpException(\sprintf('"%s[%s]" must be a date.', $name, $bound));
                }
            }
        }
        $order = AdminQueryFilters::order($query, AdminNodeRepository::ORDER_FIELDS, 'Nodes');
        if (null !== $path = AdminQueryFilters::string($query, 'path')) {
            $nodeId = $this->resolvePath($path);
            if (null === $nodeId) {
                return null;
            }
            $filters['id'] = $nodeId;
        }

        return $this->nodeRepository->createAdminListQueryBuilder($scope, false, $filters, $order);
    }

    /**
     * Node of a path as in public URLs (`/{locale}/{nodeName or URL alias}`, `/` for the home),
     * whatever its publication status (archived and deleted nodes excepted).
     */
    private function resolvePath(string $path): ?int
    {
        $tokens = array_values(array_filter(explode('/', $path), fn (string $token) => '' !== $token));
        $translation = isset($tokens[0]) ? $this->translationRepository->findOneByLocaleOrOverrideLocale(mb_strtolower($tokens[0])) : null;
        if (null !== $translation) {
            array_shift($tokens);
        }
        $translation ??= $this->translationRepository->findDefault();
        if (null === $translation) {
            return null;
        }

        $source = [] === $tokens
            ? $this->nodesSourcesRepository->findOneHomeByTranslation($translation)
            : $this->nodesSourcesRepository->findOneByIdentifierAndTranslation(mb_strtolower($tokens[\count($tokens) - 1]), $translation);

        return $source?->getNode()->getId();
    }
}
