<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Bulk;

use RZ\Roadiz\ApiBundle\Repository\AdminWebhookRepository;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Webhook;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\WebhookVoter;
use RZ\Roadiz\CoreBundle\Webhook\WebhookManager;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * Deletes the webhooks of the `Webhook` listing (`delete`) through WebhookManager::delete(), as the back-office bulk
 * deletion (WebhookVoter::DELETE). Ids are RFC 4122 UUIDs.
 *
 * @experimental the contract may still change
 */
final readonly class WebhookDeleteBulkAction implements AdminBulkActionInterface
{
    public function __construct(
        private WebhookManager $webhookManager,
        private TransactionRunner $transactionRunner,
        private ActorAuthorizationChecker $authorizationChecker,
        private AdminWebhookRepository $webhookRepository,
    ) {
    }

    #[\Override]
    public static function getResourceClass(): string
    {
        return Webhook::class;
    }

    #[\Override]
    public static function getOperation(): ?string
    {
        return null;
    }

    #[\Override]
    public static function getNames(): array
    {
        return ['delete'];
    }

    #[\Override]
    public function resolveParameters(Actor $actor, string $name, array $parameters): array
    {
        return [];
    }

    #[\Override]
    public function findReadable(Actor $actor, array $ids): array
    {
        return array_values(array_filter(
            $this->webhookRepository->findByIds($ids),
            fn (Webhook $webhook) => $this->authorizationChecker->isGranted($actor, WebhookVoter::READ, $webhook),
        ));
    }

    #[\Override]
    public function isGranted(Actor $actor, object $item, array $parameters): bool
    {
        \assert($item instanceof Webhook);
        try {
            return $this->webhookManager->checkDelete($actor, $item)->isValid();
        } catch (AccessDeniedException) {
            return false;
        }
    }

    #[\Override]
    public function check(Actor $actor, array $items, array $parameters): CheckResult
    {
        $violations = new ConstraintViolationList();
        $changes = [];
        $warnings = [];
        foreach (self::webhooks($items) as $webhook) {
            $check = $this->webhookManager->checkDelete($actor, $webhook);
            $violations->addAll($check->violations);
            $changes = [...$changes, ...$check->changes];
            $warnings = [...$warnings, ...$check->warnings];
        }

        return new CheckResult($violations, $changes, $warnings);
    }

    #[\Override]
    public function apply(Actor $actor, array $items, array $parameters): void
    {
        $this->transactionRunner->run(function () use ($actor, $items): void {
            foreach (self::webhooks($items) as $webhook) {
                $this->webhookManager->delete($actor, $webhook);
            }
        });
    }

    /**
     * @param list<object> $items
     *
     * @return list<Webhook>
     */
    private static function webhooks(array $items): array
    {
        return array_map(fn (object $item) => $item instanceof Webhook ? $item : throw new \LogicException('Not a webhook.'), $items);
    }
}
