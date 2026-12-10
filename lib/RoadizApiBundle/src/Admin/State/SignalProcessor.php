<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\DeleteOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminSignal;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\ApiBundle\Security\ViewVoter;
use RZ\Roadiz\ApiBundle\Signal\SignalEvaluator;
use RZ\Roadiz\ApiBundle\Signal\SignalInput;
use RZ\Roadiz\ApiBundle\Signal\SignalManager;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * `PUT|DELETE /api/admin/views/{id}/signal` (SignalManager, `dryRun=1` checks only), and
 * `POST /api/admin/views/{id}/signal/{subscribe,mute,evaluate}` (action from `extraProperties.roadiz_api.signal_action`).
 *
 * @implements ProcessorInterface<SignalInput|AdminSignal, AdminSignal|JsonResponse|null>
 */
final readonly class SignalProcessor implements ProcessorInterface
{
    public const string ACTION = 'roadiz_api.signal_action';

    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private SignalManager $signalManager,
        private SignalEvaluator $signalEvaluator,
        private AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminSignal|JsonResponse|null
    {
        $actor = $this->adminAuthentication->getActor();
        $user = $this->adminAuthentication->getUser();
        $request = $context['request'] ?? null;
        $dryRun = $request instanceof Request && '1' === $request->query->get('dryRun');
        $previous = $context['previous_data'] ?? $data;
        if (!$previous instanceof AdminSignal) {
            throw new \LogicException('Expected the signal of a view.');
        }
        $view = $previous->getEntity();
        $signal = $previous->signal;

        try {
            if ($data instanceof SignalInput) {
                if ($dryRun) {
                    return self::dryRun($this->signalManager->checkSave($actor, $view, $data));
                }

                return AdminSignal::fromEntity($view, $this->signalManager->save($actor, $view, $data), $user, true);
            }
        } catch (ValidationFailedException $exception) {
            throw new ValidationException($exception->getViolations());
        }

        if (null === $signal) {
            throw new \LogicException('Expected an existing signal.');
        }
        if ($operation instanceof DeleteOperationInterface) {
            if ($dryRun) {
                return self::dryRun($this->signalManager->checkDelete($actor, $signal));
            }
            $this->signalManager->delete($actor, $signal);

            return null;
        }

        $count = null;
        match ($operation->getExtraProperties()[self::ACTION] ?? null) {
            'subscribe' => $this->signalManager->subscribe($actor, $signal),
            'mute' => $this->signalManager->mute($actor, $signal),
            'evaluate' => $count = $this->signalEvaluator->evaluateFor($actor, $signal),
            default => throw new \LogicException(\sprintf('Unknown signal action of operation "%s".', $operation->getName())),
        };

        return AdminSignal::fromEntity($view, $signal, $user, $this->authorizationChecker->isGranted(ViewVoter::EDIT, $view), $count);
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
