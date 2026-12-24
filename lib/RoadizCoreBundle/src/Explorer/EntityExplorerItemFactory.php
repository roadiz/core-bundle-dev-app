<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Explorer;

use RZ\Roadiz\Core\AbstractEntities\PersistableInterface;

/**
 * Used by explorer providers when RoadizRozierBundle, which has its own factory, is not installed.
 */
final readonly class EntityExplorerItemFactory implements ExplorerItemFactoryInterface
{
    #[\Override]
    public function createForEntity(mixed $entity, array $configuration = []): ExplorerItemInterface
    {
        if (!$entity instanceof PersistableInterface) {
            throw new \InvalidArgumentException(sprintf('No explorer item for "%s".', get_debug_type($entity)));
        }

        return new EntityExplorerItem($entity, $configuration);
    }
}
