<?php

declare(strict_types=1);

namespace App\Tests\Explorer;

use RZ\Roadiz\CoreBundle\Explorer\ExplorerItemInterface;
use RZ\Roadiz\CoreBundle\Explorer\ExplorerProviderInterface;

/**
 * Third-party explorer provider that does not declare any required role.
 */
class UndeclaredExplorerProvider implements ExplorerProviderInterface
{
    #[\Override]
    public function toExplorerItem(mixed $item): ?ExplorerItemInterface
    {
        return null;
    }

    #[\Override]
    public function getItems(array $options = []): array
    {
        return [];
    }

    #[\Override]
    public function getFilters(array $options = []): array
    {
        return [];
    }

    #[\Override]
    public function getItemsById(array $ids = []): array
    {
        return [];
    }

    #[\Override]
    public function supports(mixed $item): bool
    {
        return false;
    }
}
