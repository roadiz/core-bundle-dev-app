<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Node;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Event\NodesSources\NodesSourcesCreatedEvent;
use RZ\Roadiz\CoreBundle\Repository\AllStatusesNodesSourcesRepository;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final readonly class NodeTranslator
{
    public function __construct(
        private ManagerRegistry $managerRegistry,
        private AllStatusesNodesSourcesRepository $allStatusesNodesSourcesRepository,
        private EventDispatcherInterface $dispatcher,
    ) {
    }

    /**
     * @deprecated since 2.8, will be removed in 3.0: dispatches NodesSourcesCreatedEvent before the flush, use
     *             NodeTranslatorService::translate() instead
     */
    public function translateNode(
        ?Translation $sourceTranslation,
        Translation $destinationTranslation,
        Node $node,
        bool $translateChildren = false,
    ): Node {
        trigger_deprecation('roadiz/core-bundle', '2.8.0', 'Method "%s()" is deprecated and will be removed in 3.0, use "%s::translate()" instead.', __METHOD__, NodeTranslatorService::class);

        return $this->doTranslateNode($sourceTranslation, $destinationTranslation, $node, $translateChildren);
    }

    /**
     * The node-source to copy: the one in $sourceTranslation, else the default translation one, else the first one.
     */
    public function findBaseSource(Node $node, ?Translation $sourceTranslation): ?NodesSources
    {
        $baseSource = (null !== $sourceTranslation ? $node->getNodeSourcesByTranslation($sourceTranslation)->first() : false)
            ?: $node->getNodeSources()->filter(fn (NodesSources $nodesSources) => $nodesSources->getTranslation()->isDefaultTranslation())->first()
            ?: $node->getNodeSources()->first();

        return $baseSource instanceof NodesSources ? $baseSource : null;
    }

    /**
     * Persists a copy of $baseSource in $destinationTranslation, documents included. Neither checks that the
     * translation does not exist yet, nor dispatches events, nor flushes.
     */
    public function createSource(NodesSources $baseSource, Translation $destinationTranslation): NodesSources
    {
        $source = clone $baseSource;
        $this->managerRegistry->getManager()->persist($source);

        foreach ($source->getDocumentsByFields() as $document) {
            $this->managerRegistry->getManager()->persist($document);
        }
        $source->setTranslation($destinationTranslation);
        $source->setNode($baseSource->getNode());

        return $source;
    }

    private function doTranslateNode(
        ?Translation $sourceTranslation,
        Translation $destinationTranslation,
        Node $node,
        bool $translateChildren,
    ): Node {
        $this->translateSingleNode($sourceTranslation, $destinationTranslation, $node);

        if ($translateChildren) {
            /** @var Node $child */
            foreach ($node->getChildren() as $child) {
                $this->doTranslateNode($sourceTranslation, $destinationTranslation, $child, $translateChildren);
            }
        }

        return $node;
    }

    private function translateSingleNode(
        ?Translation $sourceTranslation,
        Translation $destinationTranslation,
        Node $node,
    ): NodesSources {
        /** @var NodesSources|null $existing */
        $existing = $this->allStatusesNodesSourcesRepository->findOneByNodeAndTranslation($node, $destinationTranslation);

        if (null !== $existing) {
            return $existing;
        }

        $baseSource = $this->findBaseSource($node, $sourceTranslation);
        if (null === $baseSource) {
            throw new \RuntimeException('Cannot translate a Node without any NodesSources');
        }
        $source = $this->createSource($baseSource, $destinationTranslation);

        /*
         * Dispatch event
         */
        $this->dispatcher->dispatch(new NodesSourcesCreatedEvent($source));

        return $source;
    }
}
