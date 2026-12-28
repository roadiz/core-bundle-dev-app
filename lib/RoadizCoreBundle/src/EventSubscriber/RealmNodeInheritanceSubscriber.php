<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\EventSubscriber;

use RZ\Roadiz\CoreBundle\Effect\DeferredEffects;
use RZ\Roadiz\CoreBundle\Event\FilterNodeEvent;
use RZ\Roadiz\CoreBundle\Event\Node\NodeCreatedEvent;
use RZ\Roadiz\CoreBundle\Event\Node\NodeUpdatedEvent;
use RZ\Roadiz\CoreBundle\Event\Realm\AbstractRealmNodeEvent;
use RZ\Roadiz\CoreBundle\Event\Realm\NodeJoinedRealmEvent;
use RZ\Roadiz\CoreBundle\Event\Realm\NodeLeftRealmEvent;
use RZ\Roadiz\CoreBundle\Message\ApplyRealmNodeInheritanceMessage;
use RZ\Roadiz\CoreBundle\Message\CleanRealmNodeInheritanceMessage;
use RZ\Roadiz\CoreBundle\Message\SearchRealmNodeInheritanceMessage;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final readonly class RealmNodeInheritanceSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private MessageBusInterface $bus,
        private ?DeferredEffects $deferredEffects = null,
    ) {
    }

    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [
            NodeJoinedRealmEvent::class => 'onNodeJoinedRealm',
            NodeLeftRealmEvent::class => 'onNodeLeftRealm',
            NodeUpdatedEvent::class => 'onNodeUpdated',
            NodeCreatedEvent::class => 'onNodeUpdated',
        ];
    }

    public function onNodeUpdated(FilterNodeEvent $event): void
    {
        /*
         * Do not store objects in async operations to avoid issues with Doctrine Object manager
         */
        $nodeId = $event->getNode()->getId();
        $this->dispatch(new SearchRealmNodeInheritanceMessage($nodeId), $nodeId);
    }

    public function onNodeJoinedRealm(AbstractRealmNodeEvent $event): void
    {
        /*
         * Do not store objects in async operations to avoid issues with Doctrine Object manager
         */
        $nodeId = $event->getRealmNode()->getNode()->getId();
        $realmId = $event->getRealmNode()->getRealm()->getId();
        $this->dispatch(new ApplyRealmNodeInheritanceMessage($nodeId, $realmId), $nodeId, $realmId);
    }

    public function onNodeLeftRealm(AbstractRealmNodeEvent $event): void
    {
        /*
         * Do not store objects in async operations to avoid issues with Doctrine Object manager
         */
        $nodeId = $event->getRealmNode()->getNode()->getId();
        $realmId = $event->getRealmNode()->getRealm()->getId();
        $this->dispatch(new CleanRealmNodeInheritanceMessage($nodeId, $realmId), $nodeId, $realmId);
    }

    /**
     * Sent once the node changes are committed: the worker reads them from the database.
     */
    private function dispatch(object $message, int|string|null ...$ids): void
    {
        $send = fn () => $this->bus->dispatch(new Envelope($message));
        if (null === $this->deferredEffects) {
            $send();

            return;
        }
        $key = \in_array(null, $ids, true) ? null : $message::class.':'.implode(':', $ids);
        $this->deferredEffects->defer($send, $key);
    }
}
