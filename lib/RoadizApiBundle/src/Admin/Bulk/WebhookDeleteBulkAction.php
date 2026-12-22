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

/**
 * Deletes the webhooks of the `Webhook` listing (`delete`) through WebhookManager::delete(), as the back-office bulk
 * deletion (WebhookVoter::DELETE). Ids are RFC 4122 UUIDs.
 *
 * @extends AbstractDeleteBulkAction<Webhook>
 *
 * @experimental the contract may still change
 *
 * @internal
 */
final readonly class WebhookDeleteBulkAction extends AbstractDeleteBulkAction
{
    public function __construct(
        private WebhookManager $webhookManager,
        TransactionRunner $transactionRunner,
        ActorAuthorizationChecker $authorizationChecker,
        private AdminWebhookRepository $webhookRepository,
    ) {
        parent::__construct($transactionRunner, $authorizationChecker);
    }

    #[\Override]
    public static function getResourceClass(): string
    {
        return Webhook::class;
    }

    #[\Override]
    public function findReadable(Actor $actor, array $ids): array
    {
        return $this->granted($actor, WebhookVoter::READ, $this->webhookRepository->findByIds($ids));
    }

    #[\Override]
    protected function checkDelete(Actor $actor, object $item): CheckResult
    {
        return $this->webhookManager->checkDelete($actor, $item);
    }

    #[\Override]
    protected function delete(Actor $actor, object $item): void
    {
        $this->webhookManager->delete($actor, $item);
    }
}
