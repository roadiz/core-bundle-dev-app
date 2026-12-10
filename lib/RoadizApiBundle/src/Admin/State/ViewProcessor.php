<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\DeleteOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminView;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\ApiBundle\View\ViewInput;
use RZ\Roadiz\ApiBundle\View\ViewManager;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * `POST /api/admin/views`, `PUT|DELETE /api/admin/views/{id}` (ViewManager). With `dryRun=1`, only the check
 * runs: a 422 with its violations, or a 200 with the planned `changes` and `warnings`.
 *
 * @implements ProcessorInterface<ViewInput|AdminView, AdminView|JsonResponse|null>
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
        $request = $context['request'] ?? null;
        $dryRun = $request instanceof Request && '1' === $request->query->get('dryRun');
        $previous = $context['previous_data'] ?? null;
        $view = $previous instanceof AdminView ? $previous->getEntity() : null;

        try {
            if ($operation instanceof DeleteOperationInterface) {
                if (null === $view) {
                    throw new \LogicException('Expected the view to delete.');
                }
                if ($dryRun) {
                    return self::dryRun($this->viewManager->checkDelete($actor, $view));
                }
                $this->viewManager->delete($actor, $view);

                return null;
            }

            if (!$data instanceof ViewInput) {
                throw new \LogicException(\sprintf('Expected %s.', ViewInput::class));
            }
            if (null === $view) {
                return $dryRun
                    ? self::dryRun($this->viewManager->checkCreate($actor, $data))
                    : AdminView::fromEntity($this->viewManager->create($actor, $data), $userId);
            }

            return $dryRun
                ? self::dryRun($this->viewManager->checkUpdate($actor, $view, $data))
                : AdminView::fromEntity($this->viewManager->update($actor, $view, $data), $userId);
        } catch (ValidationFailedException $exception) {
            throw new ValidationException($exception->getViolations());
        }
    }

    /**
     * @throws ValidationFailedException when the check has violations
     */
    private static function dryRun(CheckResult $result): JsonResponse
    {
        $result->throwIfInvalid(null);

        return new JsonResponse(['changes' => (object) $result->changes, 'warnings' => $result->warnings]);
    }
}
