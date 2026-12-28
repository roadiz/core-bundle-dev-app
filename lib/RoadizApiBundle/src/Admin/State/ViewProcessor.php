<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\DeleteOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminView;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\ApiBundle\View\ViewInput;
use RZ\Roadiz\ApiBundle\View\ViewManager;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * `POST /api/admin/views`, `PUT|DELETE /api/admin/views/{id}` (ViewManager). See AdminDryRun.
 *
 * @implements ProcessorInterface<ViewInput|AdminView, AdminView|JsonResponse|null>
 *
 * @internal
 */
final readonly class ViewProcessor implements ProcessorInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private ViewManager $viewManager,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminView|JsonResponse|null
    {
        $actor = $this->adminAuthentication->getActor();
        $userId = $this->adminAuthentication->getUser()->getId() ?? throw new \LogicException('Only persisted users write views.');
        $previous = $context['previous_data'] ?? null;
        $view = $previous instanceof AdminView ? $previous->getEntity() : null;

        if ($operation instanceof DeleteOperationInterface) {
            if (null === $view) {
                throw new \LogicException('Expected the view to delete.');
            }

            return AdminDryRun::run($context, fn () => $this->viewManager->checkDelete($actor, $view), function () use ($actor, $view): null {
                $this->viewManager->delete($actor, $view);

                return null;
            });
        }

        if (!$data instanceof ViewInput) {
            throw new \LogicException(\sprintf('Expected %s.', ViewInput::class));
        }
        if (null === $view) {
            return AdminDryRun::run(
                $context,
                fn () => $this->viewManager->checkCreate($actor, $data),
                fn () => AdminView::fromEntity($this->viewManager->create($actor, $data), $userId),
            );
        }

        return AdminDryRun::run(
            $context,
            fn () => $this->viewManager->checkUpdate($actor, $view, $data),
            fn () => AdminView::fromEntity($this->viewManager->update($actor, $view, $data), $userId),
        );
    }
}
