<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminView;
use RZ\Roadiz\ApiBundle\Entity\View;
use RZ\Roadiz\ApiBundle\Repository\ViewRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\ApiBundle\Security\ViewVoter;
use RZ\Roadiz\ApiBundle\Signal\SignalManager;
use RZ\Roadiz\ApiBundle\View\ViewManager;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `GET /api/admin/views[/{id}]`: the views the current user may read (ViewVoter::READ): their own, and the shared
 * views of the listings they may read, sorted by name then id. Filters: `resourceClass`, `operation`, `shared`, and
 * `signal` (`true`: with a signal, `false`: without, `open`: the current user's signal entry is open).
 * The item is null (404) unless READ is granted; read with GET, it is evaluated for the current user (`status`,
 * `count`), never for its owner. Reads carry the state of the signal for the current user (SignalManager::readerStates()).
 *
 * @implements AdminFilteredCollectionProviderInterface<AdminView>
 *
 * @internal
 */
final readonly class ViewProvider implements AdminFilteredCollectionProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AuthorizationCheckerInterface $authorizationChecker,
        private ViewRepository $viewRepository,
        private ViewManager $viewManager,
        private AdminPagination $pagination,
        private SignalManager $signalManager,
    ) {
    }

    /**
     * @return TraversablePaginator<AdminView>|AdminView|null
     */
    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TraversablePaginator|AdminView|null
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $user = $this->adminAuthentication->getUser();
        $userId = $user->getId() ?? throw new \LogicException('Only persisted users read views.');

        if (!$operation instanceof CollectionOperationInterface) {
            $id = AdminQueryFilters::itemId($uriVariables['id'] ?? null);
            $view = null !== $id ? $this->viewRepository->find($id) : null;
            if (null === $view || !$this->authorizationChecker->isGranted(ViewVoter::READ, $view)) {
                return null;
            }
            if (!$operation instanceof Get) {
                return AdminView::fromEntity($view, $userId);
            }
            $actor = $this->adminAuthentication->getActor();
            $count = $this->viewManager->count($actor, $view);
            $signals = $this->signalManager->readerStates($actor, [$view]);

            return AdminView::fromEntity($view, $userId, null !== $count ? AdminView::STATUS_AVAILABLE : AdminView::STATUS_UNAVAILABLE, $count, $signals[(int) $view->getId()] ?? null);
        }

        $filters = $context['filters'] ?? [];
        $signalFilter = AdminQueryFilters::string($filters, 'signal');
        if (null !== $signalFilter && !\in_array($signalFilter, ['true', 'false', 'open'], true)) {
            throw new BadRequestHttpException('"signal" must be "true", "false" or "open".');
        }
        $views = $this->viewRepository->findOwnedOrShared(
            $user,
            AdminQueryFilters::string($filters, 'resourceClass'),
            AdminQueryFilters::string($filters, 'operation'),
            AdminQueryFilters::boolean($filters, 'shared'),
        );

        $views = array_values(array_filter($views, fn (View $view) => $this->authorizationChecker->isGranted(ViewVoter::READ, $view)));
        // Views are few per user and already all loaded: their signal states are read at once, then filtered.
        $signals = $this->signalManager->readerStates($this->adminAuthentication->getActor(), $views);
        if (null !== $signalFilter) {
            $views = array_values(array_filter($views, fn (View $view) => match ($signalFilter) {
                'true' => isset($signals[(int) $view->getId()]),
                'false' => !isset($signals[(int) $view->getId()]),
                default => $signals[(int) $view->getId()]['open'] ?? false,
            }));
        }

        return $this->pagination->paginateArray(
            $views,
            fn (View $view) => AdminView::fromEntity($view, $userId, signal: $signals[(int) $view->getId()] ?? null),
            $operation,
            $context,
        );
    }
}
