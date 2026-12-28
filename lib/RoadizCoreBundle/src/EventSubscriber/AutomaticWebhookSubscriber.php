<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\EventSubscriber;

use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Event\Document\DocumentTranslationUpdatedEvent;
use RZ\Roadiz\CoreBundle\Event\Node\NodeDeletedEvent;
use RZ\Roadiz\CoreBundle\Event\Node\NodeTaggedEvent;
use RZ\Roadiz\CoreBundle\Event\Node\NodeUpdatedEvent;
use RZ\Roadiz\CoreBundle\Event\Node\NodeVisibilityChangedEvent;
use RZ\Roadiz\CoreBundle\Event\NodesSources\NodesSourcesDeletedEvent;
use RZ\Roadiz\CoreBundle\Event\NodesSources\NodesSourcesPreUpdatedEvent;
use RZ\Roadiz\CoreBundle\Event\Tag\TagUpdatedEvent;
use RZ\Roadiz\CoreBundle\Webhook\AutomaticWebhookDispatcher;
use RZ\Roadiz\Documents\Events\DocumentUpdatedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Workflow\Event\Event;

final readonly class AutomaticWebhookSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private AutomaticWebhookDispatcher $automaticWebhookDispatcher,
    ) {
    }

    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [
            'workflow.node.completed' => 'onAutomaticWebhook',
            NodeVisibilityChangedEvent::class => 'onAutomaticWebhook',
            NodesSourcesPreUpdatedEvent::class => 'onAutomaticWebhook',
            NodesSourcesDeletedEvent::class => 'onAutomaticWebhook',
            NodeUpdatedEvent::class => 'onAutomaticWebhook',
            NodeDeletedEvent::class => 'onAutomaticWebhook',
            NodeTaggedEvent::class => 'onAutomaticWebhook',
            TagUpdatedEvent::class => 'onAutomaticWebhook',
            DocumentTranslationUpdatedEvent::class => 'onAutomaticWebhook',
            DocumentUpdatedEvent::class => 'onAutomaticWebhook',
        ];
    }

    /**
     * Node events trigger the automatic webhooks whose root node contains the node, the other events
     * all of them.
     *
     * @param Event|NodeVisibilityChangedEvent|NodesSourcesPreUpdatedEvent|NodesSourcesDeletedEvent|NodeUpdatedEvent|NodeDeletedEvent|NodeTaggedEvent|TagUpdatedEvent|DocumentTranslationUpdatedEvent|DocumentUpdatedEvent $event
     */
    public function onAutomaticWebhook(mixed $event): void
    {
        if ($event instanceof Event) {
            // The node workflow only handles nodes.
            $subject = $event->getSubject();
            if ($subject instanceof Node) {
                $this->automaticWebhookDispatcher->dispatch($subject);
            }

            return;
        }
        $subjectNode = match (true) {
            $event instanceof NodeUpdatedEvent,
            $event instanceof NodeDeletedEvent,
            $event instanceof NodeTaggedEvent,
            $event instanceof NodeVisibilityChangedEvent => $event->getNode(),
            $event instanceof NodesSourcesPreUpdatedEvent,
            $event instanceof NodesSourcesDeletedEvent => $event->getNodeSource()->getNode(),
            default => null,
        };
        $this->automaticWebhookDispatcher->dispatch($subjectNode);
    }
}
