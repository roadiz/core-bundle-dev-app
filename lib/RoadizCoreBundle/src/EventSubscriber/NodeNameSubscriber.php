<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\EventSubscriber;

use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Event\Node\NodePathChangedEvent;
use RZ\Roadiz\CoreBundle\Event\Node\NodeUpdatedEvent;
use RZ\Roadiz\CoreBundle\Event\NodesSources\NodesSourcesPreUpdatedEvent;
use RZ\Roadiz\CoreBundle\Node\Exception\SameNodeUrlException;
use RZ\Roadiz\CoreBundle\Node\NodeMover;
use RZ\Roadiz\CoreBundle\Node\NodeNamePolicyInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Updates node name against default node-source title is applicable.
 */
final readonly class NodeNameSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private LoggerInterface $logger,
        private NodeNamePolicyInterface $nodeNamePolicy,
        private NodeMover $nodeMover,
    ) {
    }

    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [
            NodesSourcesPreUpdatedEvent::class => ['onBeforeUpdate', 0],
        ];
    }

    public function onBeforeUpdate(
        NodesSourcesPreUpdatedEvent $event,
        string $eventName,
        EventDispatcherInterface $dispatcher,
    ): void {
        $nodeSource = $event->getNodeSource();
        $node = $nodeSource->getNode();
        $nodeName = $this->getNewNodeName($nodeSource);
        if (null === $nodeName) {
            $this->logger->debug('Node name has not be changed.');

            return;
        }

        try {
            if ($nodeSource->isReachable()) {
                $oldPaths = $this->nodeMover->getNodeSourcesUrls($node);
                $oldUpdateAt = $node->getUpdatedAt();
            }
        } catch (SameNodeUrlException) {
            $oldPaths = [];
        }
        $node->setNodeName($nodeName);

        /*
         * Dispatch event
         */
        if (isset($oldPaths) && isset($oldUpdateAt) && count($oldPaths) > 0) {
            $dispatcher->dispatch(new NodePathChangedEvent($node, $oldPaths, $oldUpdateAt));
        }
        $dispatcher->dispatch(new NodeUpdatedEvent($node));
    }

    /**
     * The node name an update of the node-source gives to its node, null when the node keeps its name: only the
     * default translation renames a node, with the dynamic node name option enabled. A name already taken gets a unique
     * suffix, different at each call.
     */
    public function getNewNodeName(NodesSources $nodeSource): ?string
    {
        $node = $nodeSource->getNode();
        if (
            '' == $nodeSource->getTitle()
            || !$node->isDynamicNodeName()
            || !$nodeSource->getTranslation()->isDefaultTranslation()
        ) {
            return null;
        }

        $nodeName = $this->nodeNamePolicy->getCanonicalNodeName($nodeSource);
        // Nor is a node renamed when its name is this one with a unique suffix.
        if (
            $nodeName == $node->getNodeName()
            || !$this->nodeNamePolicy->isNodeNameValid($nodeName)
            || $this->nodeNamePolicy->isNodeNameWithUniqId($nodeName, $node->getNodeName())
        ) {
            return null;
        }

        return $this->nodeNamePolicy->isNodeNameAlreadyUsed($nodeName)
            ? $this->nodeNamePolicy->getSafeNodeName($nodeSource)
            : $nodeName;
    }
}
