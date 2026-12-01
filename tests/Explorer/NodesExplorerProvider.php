<?php

declare(strict_types=1);

namespace App\Tests\Explorer;

use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Explorer\AbstractExplorerItem;
use RZ\Roadiz\CoreBundle\Explorer\ExplorerItemInterface;

/**
 * Third-party explorer provider listing nodes (the test sets them), labelled by node name.
 */
final class NodesExplorerProvider extends UndeclaredExplorerProvider
{
    /** @var list<Node> */
    public static array $nodes = [];

    #[\Override]
    public function toExplorerItem(mixed $item): ?ExplorerItemInterface
    {
        if (!$item instanceof Node) {
            return null;
        }

        return new class($item) extends AbstractExplorerItem {
            public function __construct(private readonly Node $node)
            {
            }

            #[\Override]
            public function getId(): int
            {
                return (int) $this->node->getId();
            }

            #[\Override]
            public function getAlternativeDisplayable(): ?string
            {
                return null;
            }

            #[\Override]
            public function getDisplayable(): string
            {
                return $this->node->getNodeName();
            }

            #[\Override]
            public function getOriginal(): Node
            {
                return $this->node;
            }
        };
    }

    #[\Override]
    public function getItems(array $options = []): array
    {
        return array_values(array_filter(array_map($this->toExplorerItem(...), self::$nodes)));
    }

    #[\Override]
    public function getFilters(array $options = []): array
    {
        return ['itemCount' => \count(self::$nodes)];
    }

    #[\Override]
    public function supports(mixed $item): bool
    {
        return $item instanceof Node;
    }
}
