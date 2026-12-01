<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Log;

use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;

/**
 * The history of a node holds the logs of its node-sources, as the back-office node history.
 */
final readonly class NodeSourcesLogScope implements AdminLogScopeInterface
{
    #[\Override]
    public function supports(object $subject): bool
    {
        return $subject instanceof Node;
    }

    #[\Override]
    public function getLogEntities(object $subject): array
    {
        \assert($subject instanceof Node);
        $ids = [];
        foreach ($subject->getNodeSources() as $source) {
            $ids[] = (int) $source->getId();
        }

        return [NodesSources::class => $ids];
    }
}
