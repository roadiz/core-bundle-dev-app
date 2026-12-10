<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use RZ\Roadiz\ApiBundle\Admin\Listing\AdminListingRegistry;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminViewItem;
use RZ\Roadiz\ApiBundle\Repository\ViewRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\ApiBundle\Security\ViewVoter;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `GET /api/admin/views/{id}/items`: one page of the listing of a view, with its filters, evaluated for the current
 * user. 404 unless ViewVoter::READ is granted, 403 when the listing is no longer registered or not granted to the
 * current user, then the errors of the listing (400, or 404 for a filter on an item the user cannot read).
 *
 * @implements AdminFilteredCollectionProviderInterface<AdminViewItem>
 */
final readonly class ViewItemProvider implements AdminFilteredCollectionProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AuthorizationCheckerInterface $authorizationChecker,
        private ViewRepository $viewRepository,
        private AdminListingRegistry $listings,
        private AdminPagination $pagination,
    ) {
    }

    /**
     * @return TraversablePaginator<AdminViewItem>
     */
    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TraversablePaginator
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $actor = $this->adminAuthentication->getActor();

        $id = AdminQueryFilters::itemId($uriVariables['id'] ?? null);
        $view = null !== $id ? $this->viewRepository->find($id) : null;
        if (null === $view || !$this->authorizationChecker->isGranted(ViewVoter::READ, $view)) {
            throw new NotFoundHttpException('View not found.');
        }
        $listing = $this->listings->get($view->getResourceClass(), $view->getOperation());
        if (null === $listing || !$listing->isGranted($actor)) {
            throw new AccessDeniedHttpException('Access denied to the listing of this view.');
        }
        $filters = $view->getFilters();

        return $this->pagination->paginate(function (int $offset, int $limit) use ($listing, $actor, $filters, $view): array {
            [$items, $total] = $listing->page($actor, $filters, $offset, $limit);

            return [array_map(function (object|array $item) use ($listing, $view): AdminViewItem {
                $row = $listing->row($item);

                return new AdminViewItem($view, $row['id'], $row['label']);
            }, $items), $total];
        }, $operation, $context);
    }
}
