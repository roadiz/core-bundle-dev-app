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
    public function toExplorerItem(mixed $item): ?ExplorerItemInterface
    {
        return null;
    }

    public function getItems(array $options = []): array
    {
        return [];
    }

    public function getFilters(array $options = []): array
    {
        return [];
    }

    public function getItemsById(array $ids = []): array
    {
        return [];
    }

    public function supports(mixed $item): bool
    {
        return false;
    }
}
