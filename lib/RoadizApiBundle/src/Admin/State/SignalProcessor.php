<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\DeleteOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminSignal;
use RZ\Roadiz\ApiBundle\Entity\Signal;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\ApiBundle\Security\ViewVoter;
use RZ\Roadiz\ApiBundle\Signal\SignalEvaluator;
use RZ\Roadiz\ApiBundle\Signal\SignalInput;
use RZ\Roadiz\ApiBundle\Signal\SignalManager;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * `PUT|DELETE /api/admin/views/{id}/signal` (SignalManager, `dryRun=1` checks only), and
 * `POST /api/admin/views/{id}/signal/{subscribe,mute,evaluate}` (action from `extraProperties.roadiz_api.signal_action`).
 * An evaluation counts the view for the current user: besides the write limit, it consumes the
 * `roadiz_api_signal_evaluate` limiter of the user (10 per minute by default, prepended by RoadizApiExtension and
 * tunable in `framework.rate_limiter`), `429` with `Retry-After` once exhausted. No limiter: no limit.
 *
 * @implements ProcessorInterface<SignalInput|AdminSignal, AdminSignal|JsonResponse|null>
 */
final readonly class SignalProcessor implements ProcessorInterface
{
    public const string ACTION = 'roadiz_api.signal_action';
    public const string EVALUATE_LIMITER = 'roadiz_api_signal_evaluate';

    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private SignalManager $signalManager,
        private SignalEvaluator $signalEvaluator,
        private AuthorizationCheckerInterface $authorizationChecker,
        private ?RateLimiterFactoryInterface $evaluateLimiter = null,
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

                $signal = $this->signalManager->save($actor, $view, $data);

                return AdminSignal::fromEntity($view, $signal, $user, true, $this->signalManager->isReceivedBy($signal, $user));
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
            'evaluate' => $count = $this->evaluate($actor, $user, $signal),
            default => throw new \LogicException(\sprintf('Unknown signal action of operation "%s".', $operation->getName())),
        };

        return AdminSignal::fromEntity(
            $view,
            $signal,
            $user,
            $this->authorizationChecker->isGranted(ViewVoter::EDIT, $view),
            $this->signalManager->isReceivedBy($signal, $user),
            $count,
        );
    }

    /**
     * @throws ReadOnlyActorException       when the token is read-only
     * @throws TooManyRequestsHttpException when the user exhausted their evaluations
     */
    private function evaluate(Actor $actor, User $user, Signal $signal): ?int
    {
        // Refuse read-only tokens before consuming: they must not drain the user's budget.
        if ($actor->readOnly) {
            throw new ReadOnlyActorException();
        }
        $limit = $this->evaluateLimiter?->create('user_'.$user->getUserIdentifier())->consume();
        if (null !== $limit && !$limit->isAccepted()) {
            throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - time()), 'Too many signal evaluations, retry later.');
        }

        return $this->signalEvaluator->evaluateFor($actor, $signal);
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
