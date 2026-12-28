<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Security\Fixtures\State;

use ApiPlatform\Metadata\Operation;
use RZ\Roadiz\ApiBundle\Admin\State\AdminFilteredCollectionProviderInterface;

/**
 * Security meta-test fixture: never called.
 *
 * @implements AdminFilteredCollectionProviderInterface<object>
 */
final class FilteredCollectionProvider implements AdminFilteredCollectionProviderInterface
{
    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): array
    {
        return [];
    }
}
