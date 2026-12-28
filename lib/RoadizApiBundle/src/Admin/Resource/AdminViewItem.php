<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\ApiBundle\Entity\View;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * An item of the listing of a saved view (`GET /api/admin/views/{id}/items`), as described by
 * AdminListingInterface::row().
 *
 * @internal
 */
final readonly class AdminViewItem implements AdminResourceInterface
{
    public function __construct(
        private View $view,
        /** Identifier of the listed entity, e.g. a node id. */
        public int|string $id,
        public string $label,
        /** Locale of `label`, null when it is not translated (name, code…) or unknown. */
        public ?string $labelLocale = null,
    ) {
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): View
    {
        return $this->view;
    }
}
