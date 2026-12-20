<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Webhook;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\Core\Handlers\HandlerFactoryInterface;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Webhook;
use RZ\Roadiz\CoreBundle\EntityHandler\NodeHandler;
use RZ\Roadiz\CoreBundle\Webhook\Exception\TooManyWebhookTriggeredException;

/**
 * Triggers the automatic webhooks after a content change. Core calls it from AutomaticWebhookSubscriber;
 * a bundle calls it from a listener of its own events, so that a change of its entities rebuilds a
 * static front-end too.
 */
final readonly class AutomaticWebhookDispatcher
{
    public function __construct(
        private WebhookDispatcher $webhookDispatcher,
        private ManagerRegistry $managerRegistry,
        private HandlerFactoryInterface $handlerFactory,
    ) {
    }

    /**
     * Without a subject node, triggers every automatic webhook. With a subject node, skips the webhooks
     * whose root node does not contain it. Throttled webhooks are skipped silently.
     */
    public function dispatch(?Node $subjectNode = null): void
    {
        foreach ($this->managerRegistry->getRepository(Webhook::class)->findAutomatic() as $webhook) {
            if (null !== $subjectNode && !$this->isInRootNode($subjectNode, $webhook->getRootNode())) {
                continue;
            }
            try {
                $this->webhookDispatcher->dispatch($webhook);
            } catch (TooManyWebhookTriggeredException) {
                // do nothing
            }
        }
    }

    private function isInRootNode(Node $subject, ?Node $rootNode): bool
    {
        if (null === $rootNode) {
            return true;
        }
        $handler = $this->handlerFactory->getHandler($subject);

        return $handler instanceof NodeHandler && $handler->isRelatedToNode($rootNode);
    }
}
