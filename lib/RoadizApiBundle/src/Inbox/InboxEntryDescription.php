<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Inbox;

/**
 * Label and link of an inbox entry, computed by its producer for the reader. Never item data.
 */
final readonly class InboxEntryDescription
{
    public function __construct(
        public string $label,
        /** API path of the source, e.g. `/api/admin/views/12`. */
        public ?string $href = null,
    ) {
    }
}
