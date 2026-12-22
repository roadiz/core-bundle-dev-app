<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Webhook;

use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Webhook;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\WebhookVoter;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use RZ\Roadiz\CoreBundle\Webhook\Exception\TooManyWebhookTriggeredException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Creates, updates, deletes and manually triggers webhooks on behalf of an actor.
 *
 * Votes WebhookVoter (CREATE on the new webhook, EDIT on the webhook before and after the change, DELETE, TRIGGER),
 * and NodeVoter::READ on a newly set root node. Values are validated on a detached copy (entity constraints, and a
 * message type among the configured ones). The secret is write-only (see WebhookInput): a check result only tells
 * whether a secret is set, and reports a given secret as a change, equal to the stored one or not. Changes are saved
 * in one transaction; no event is dispatched. A triggered webhook message is sent after the commit.
 */
final readonly class WebhookManager
{
    /**
     * @param array<string, string> $webhookMessageTypes message type classes, by label
     */
    public function __construct(
        private ValidatorInterface $validator,
        private ManagerRegistry $managerRegistry,
        private ActorAuthorizationChecker $authorizationChecker,
        private TransactionRunner $transactionRunner,
        private WebhookDispatcher $webhookDispatcher,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
        private array $webhookMessageTypes,
    ) {
    }

    /**
     * @throws AccessDeniedException when the actor may not create the webhook or read its root node
     */
    public function checkCreate(Actor $actor, WebhookInput $input): CheckResult
    {
        return $this->plan($actor, null, $input)[0];
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not create the webhook or read its root node
     * @throws ValidationFailedException when a value is invalid
     */
    public function create(Actor $actor, WebhookInput $input): Webhook
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        [$result, $webhook] = $this->plan($actor, null, $input);
        $result->throwIfInvalid($input);

        return $this->transactionRunner->run(function () use ($actor, $webhook): Webhook {
            $this->manager()->persist($webhook);
            $this->manager()->flush();
            $this->log($actor, 'webhook.%item%.created', $webhook);

            return $webhook;
        });
    }

    /**
     * @throws AccessDeniedException when the actor may not change the webhook or read its new root node
     */
    public function checkUpdate(Actor $actor, Webhook $webhook, WebhookInput $input): CheckResult
    {
        return $this->plan($actor, $webhook, $input)[0];
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not change the webhook or read its new root node
     * @throws ValidationFailedException when a value is invalid
     */
    public function update(Actor $actor, Webhook $webhook, WebhookInput $input): Webhook
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        [$result] = $this->plan($actor, $webhook, $input);
        $result->throwIfInvalid($input);
        if ([] === $result->changes) {
            return $webhook;
        }

        return $this->transactionRunner->run(function () use ($actor, $webhook, $input): Webhook {
            self::apply($webhook, $input);
            $this->log($actor, 'webhook.%item%.updated', $webhook);

            return $webhook;
        });
    }

    /**
     * @throws AccessDeniedException when the actor may not delete the webhook
     */
    public function checkDelete(Actor $actor, Webhook $webhook): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, WebhookVoter::DELETE, $webhook);

        return new CheckResult(changes: [
            self::path($webhook).'uri' => ['from' => $webhook->getUri(), 'to' => null],
        ]);
    }

    /**
     * @throws ReadOnlyActorException when the actor is read-only
     * @throws AccessDeniedException  when the actor may not delete the webhook
     */
    public function delete(Actor $actor, Webhook $webhook): void
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkDelete($actor, $webhook);

        $this->transactionRunner->run(function () use ($actor, $webhook): void {
            $this->log($actor, 'webhook.%item%.deleted', $webhook);
            $this->manager()->remove($webhook);
        });
    }

    /**
     * Only looks at the throttle delay since the last trigger: the rate limiter is consumed by trigger() alone.
     *
     * @throws AccessDeniedException when the actor may not trigger the webhook
     */
    public function checkTrigger(Actor $actor, Webhook $webhook): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, WebhookVoter::TRIGGER, $webhook);
        $now = new \DateTime();
        $violations = new ConstraintViolationList();
        $doNotTriggerBefore = $webhook->doNotTriggerBefore();
        if (null !== $doNotTriggerBefore && $doNotTriggerBefore > $now) {
            $violations->add($this->tooEarly($webhook, $doNotTriggerBefore));
        }

        return new CheckResult($violations, [
            self::path($webhook).'lastTriggeredAt' => [
                'from' => $webhook->getLastTriggeredAt()?->format(\DateTimeInterface::ATOM),
                'to' => $now->format(\DateTimeInterface::ATOM),
            ],
        ]);
    }

    /**
     * Throttles the webhook and sets its last trigger date now; its message is sent after the commit.
     *
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not trigger the webhook
     * @throws ValidationFailedException when the webhook was triggered too recently
     */
    public function trigger(Actor $actor, Webhook $webhook): Webhook
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkTrigger($actor, $webhook)->throwIfInvalid($webhook);

        // A refused trigger changes nothing: it is reported once the empty transaction is over.
        $refused = $this->transactionRunner->run(function () use ($actor, $webhook): ?TooManyWebhookTriggeredException {
            try {
                $this->webhookDispatcher->dispatch($webhook);
            } catch (TooManyWebhookTriggeredException $exception) {
                return $exception;
            }
            $this->log($actor, 'webhook.%item%.triggered', $webhook);

            return null;
        });
        if (null !== $refused) {
            throw new ValidationFailedException($webhook, new ConstraintViolationList([$this->tooEarly($webhook, $refused->getDoNotTriggerBefore())]));
        }

        return $webhook;
    }

    /**
     * @return array{CheckResult, Webhook} the check result and the detached webhook holding the new values
     */
    private function plan(Actor $actor, ?Webhook $webhook, WebhookInput $input): array
    {
        $copy = self::apply(new Webhook(), $input, $webhook?->getSecret());
        if (null === $webhook) {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, WebhookVoter::CREATE, $copy);
        } else {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, WebhookVoter::EDIT, $webhook);
            $this->authorizationChecker->denyAccessUnlessGranted($actor, WebhookVoter::EDIT, $copy);
        }
        $rootNode = $copy->getRootNode();
        if (null !== $rootNode && $rootNode !== $webhook?->getRootNode()) {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeVoter::READ, $rootNode);
        }

        $violations = new ConstraintViolationList();
        $violations->addAll($this->validator->validate($copy));
        if (!\in_array($copy->getMessageType(), $this->webhookMessageTypes, true)) {
            $violations->add($this->violation($copy, 'The value you selected is not a valid choice.', 'messageType', $copy->getMessageType()));
        }

        $from = null !== $webhook ? self::values($webhook) : [];
        $changes = CheckResult::diff(self::path($webhook), $from, self::values($copy));
        // A stored root node the actor may not read is replaced or removed without telling its id.
        $storedRootNode = $webhook?->getRootNode();
        $rootNodePath = self::path($webhook).'rootNode';
        if (isset($changes[$rootNodePath]) && null !== $storedRootNode && !$this->authorizationChecker->isGranted($actor, NodeVoter::READ, $storedRootNode)) {
            $changes[$rootNodePath]['from'] = null;
        }
        // The secret is never part of a check result, nor whether one is stored: a given secret is always a change,
        // without values, so whether it equals the stored one is never told.
        if (null !== $input->secret || $copy->getSecret() !== $webhook?->getSecret()) {
            $changes[self::path($webhook).'secret'] = ['from' => null, 'to' => null];
        }

        return [new CheckResult($violations, $changes), $copy];
    }

    private static function apply(Webhook $webhook, WebhookInput $input, #[\SensitiveParameter] ?string $currentSecret = null): Webhook
    {
        return $webhook
            ->setMessageType($input->messageType)
            ->setDescription($input->description)
            ->setUri($input->uri)
            ->setPayload($input->payload)
            ->setSecret(match ($input->secret) {
                null => $currentSecret ?? $webhook->getSecret(),
                '' => null,
                default => $input->secret,
            })
            ->setThrottleSeconds($input->throttleSeconds)
            ->setAutomatic($input->automatic)
            ->setRootNode($input->rootNode);
    }

    /**
     * @return array<string, mixed> the values compared by a check, the secret aside
     */
    private static function values(Webhook $webhook): array
    {
        return [
            'messageType' => $webhook->getMessageType(),
            'description' => $webhook->getDescription(),
            'uri' => $webhook->getUri(),
            'payload' => $webhook->getPayload(),
            'throttleSeconds' => $webhook->getThrottleSeconds(),
            'automatic' => $webhook->isAutomatic(),
            'rootNode' => $webhook->getRootNode()?->getId(),
        ];
    }

    private static function path(?Webhook $webhook): string
    {
        return sprintf('webhooks/%s/', $webhook?->getId() ?? 'new');
    }

    private function tooEarly(Webhook $webhook, \DateTimeInterface $doNotTriggerBefore): ConstraintViolation
    {
        $parameters = ['%time%' => $doNotTriggerBefore->format('H:i:s')];

        return new ConstraintViolation(
            $this->translator->trans('webhook.too_many_triggered_in_period', $parameters),
            'webhook.too_many_triggered_in_period',
            $parameters,
            $webhook,
            '',
            $webhook->getLastTriggeredAt()?->format(\DateTimeInterface::ATOM),
        );
    }

    private function log(Actor $actor, string $message, Webhook $webhook): void
    {
        $this->logger->info($this->translator->trans($message, ['%item%' => $webhook->getDescription()]), $actor->logContext($webhook));
    }

    private function violation(mixed $root, string $message, string $path, mixed $invalidValue): ConstraintViolation
    {
        return new ConstraintViolation($this->translator->trans($message, [], 'validators'), $message, [], $root, $path, $invalidValue);
    }

    private function manager(): ObjectManager
    {
        return $this->managerRegistry->getManagerForClass(Webhook::class)
            ?? throw new \LogicException('No entity manager for webhooks.');
    }
}
