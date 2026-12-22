<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of `PUT /api/admin/users/{id}/chroot` (UserManager::updateChroot). `chroot` is required (the operation sets
 * `require_all_properties`): a missing or misspelt key never clears the chroot.
 *
 * @internal
 */
final readonly class AdminUserChrootInput
{
    public function __construct(
        /** Node id: only this node and its descendants are readable to the user; null for no chroot. */
        #[Assert\Positive]
        public ?int $chroot,
    ) {
    }
}
