<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Log;

use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;

/**
 * The history of a node holds the logs of its node-sources, as the back-office node history. Node-source logs are
 * stored under NodesSources, not under the node-type class of the subject.
 *
 * @internal
 */
final readonly class NodeSourcesLogScope implements AdminLogScopeInterface
{
    #[\Override]
    public function supports(object $subject): bool
    {
        return $subject instanceof Node || $subject instanceof NodesSources;
    }

    #[\Override]
    public function getLogEntities(object $subject): array
    {
        if ($subject instanceof NodesSources) {
            return [NodesSources::class => [(int) $subject->getId()]];
        }
        \assert($subject instanceof Node);
        $ids = [];
        foreach ($subject->getNodeSources() as $source) {
            $ids[] = (int) $source->getId();
        }

        return [NodesSources::class => $ids];
    }
}
