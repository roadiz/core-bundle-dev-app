<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Put;
use ApiPlatform\State\ProviderInterface;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminSignal;
use RZ\Roadiz\ApiBundle\Repository\ViewRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\ApiBundle\Security\ViewVoter;
use RZ\Roadiz\ApiBundle\Signal\SignalManager;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `/api/admin/views/{id}/signal[/…]`: null (404) unless the current user may read the view (ViewVoter::READ), and,
 * except for PUT (which creates it), unless the view has a signal.
 *
 * @implements ProviderInterface<AdminSignal>
 *
 * @internal
 */
final readonly class SignalProvider implements ProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AuthorizationCheckerInterface $authorizationChecker,
        private ViewRepository $viewRepository,
        private SignalManager $signalManager,
    ) {
    }

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ?AdminSignal
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $user = $this->adminAuthentication->getUser();
        $id = AdminQueryFilters::itemId($uriVariables['id'] ?? null);
        $view = null !== $id ? $this->viewRepository->find($id) : null;
        if (null === $view || !$this->authorizationChecker->isGranted(ViewVoter::READ, $view)) {
            return null;
        }
        $signal = $this->signalManager->find($view);
        if (null === $signal && !$operation instanceof Put) {
            return null;
        }

        return AdminSignal::fromEntity(
            $view,
            $signal,
            $user,
            $this->authorizationChecker->isGranted(ViewVoter::EDIT, $view),
            null !== $signal && $this->signalManager->isReceivedBy($signal, $user),
        );
    }
}
