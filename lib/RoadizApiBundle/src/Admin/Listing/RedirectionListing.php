<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Listing;

use Doctrine\ORM\QueryBuilder;
use RZ\Roadiz\ApiBundle\Admin\State\AdminQueryFilters;
use RZ\Roadiz\ApiBundle\Admin\Usage\NodeUsageScope;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\ApiBundle\Repository\AdminRedirectionRepository;
use RZ\Roadiz\CoreBundle\Entity\Redirection;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Redirections (ROLE_ACCESS_REDIRECTIONS is the only right RedirectionVoter::READ of Core needs: no per-item
 * restriction, as in the back-office list), sorted by id. Served by `GET /api/admin/redirections`.
 *
 * @experimental the contract may still change
 *
 * @internal
 */
final readonly class RedirectionListing extends AbstractQueryBuilderListing implements AdminFacetedListingInterface
{
    use QueryBuilderFacetsTrait;

    public function __construct(
        private ActorAuthorizationChecker $authorizationChecker,
        private AdminRedirectionRepository $repository,
        private AdminNodeRepository $nodeRepository,
        private TranslationRepository $translationRepository,
        private NodeUsageScope $nodeScope,
    ) {
    }

    #[\Override]
    public static function getResourceClass(): string
    {
        return Redirection::class;
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Redirections';
    }

    #[\Override]
    public function getDescription(): string
    {
        return 'Redirections, sorted by id.';
    }

    #[\Override]
    public function getFilters(): array
    {
        return [
            new AdminListingFilter('search', 'string', 'Query or redirect URI.'),
            new AdminListingFilter('node', 'id', 'Node id: redirections to one of its node-sources.'),
            new AdminListingFilter('locale', 'locale', 'Language of the target node-source, among those of readable nodes.'),
            new AdminListingFilter('type', 'enum', 'HTTP status of the redirection.', values: ['301', '302']),
            new AdminListingFilter('order', 'map', 'Sort, `asc` or `desc` (then by id).', values: AdminRedirectionRepository::ORDER_FIELDS),
        ];
    }

    #[\Override]
    public function isGranted(Actor $actor): bool
    {
        return $this->authorizationChecker->isGranted($actor, 'ROLE_ACCESS_REDIRECTIONS');
    }

    #[\Override]
    public function row(object|array $item): array
    {
        \assert($item instanceof Redirection);

        return ['id' => (int) $item->getId(), 'label' => $item->getQuery()];
    }

    private function facetItem(): string
    {
        return 'r.id';
    }

    private function facetExpressions(): array
    {
        return [
            'type' => ['value' => 'r.type', 'cast' => strval(...)],
        ];
    }

    #[\Override]
    protected function createQueryBuilder(Actor $actor, array $query): QueryBuilder
    {
        $filters = [];
        if (null !== $search = AdminQueryFilters::string($query, 'search')) {
            $filters['search'] = $search;
        }
        if (null !== $nodeId = AdminQueryFilters::string($query, 'node')) {
            $node = $this->nodeRepository->find(AdminQueryFilters::id($nodeId));
            if (null === $node || !$this->authorizationChecker->isGranted($actor, NodeVoter::READ, $node)) {
                throw new NotFoundHttpException('Node not found.');
            }
            $filters['node'] = (int) $node->getId();
        }
        if (null !== $translationId = AdminQueryFilters::translationId($query, 'locale', $this->translationRepository)) {
            $filters['translation'] = $translationId;
            // The language of an unreadable target is not exposed: not filterable either.
            $filters['readableNodes'] = $this->nodeScope->nodeIds($actor);
        }
        if (null !== $type = AdminQueryFilters::string($query, 'type')) {
            $filters['type'] = \in_array($type, ['301', '302'], true)
                ? (int) $type
                : throw new BadRequestHttpException('"type" must be 301 or 302.');
        }

        return $this->repository->createAdminListQueryBuilder($filters, AdminQueryFilters::order($query, AdminRedirectionRepository::ORDER_FIELDS, 'Redirections'));
    }
}
