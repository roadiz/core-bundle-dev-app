<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\State\ProviderInterface;

/**
 * Marks an administration collection or aggregate provider that applies the actor's
 * chroot and the per-item READ vote inside its query, so that only authorized items
 * (and totals) are returned. Required on every admin collection operation.
 *
 * @template T of object
 *
 * @extends ProviderInterface<T>
 */
interface AdminFilteredCollectionProviderInterface extends ProviderInterface
{
}
