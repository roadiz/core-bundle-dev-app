<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * A value a relation field accepts (`/api/admin/node_types/{name}/fields/{field}/candidates`):
 * the id to send and a label, as in the back-office explorers.
 *
 * @internal
 */
final readonly class AdminFieldCandidate implements AdminResourceInterface
{
    public function __construct(
        private object $entity,
        /** Id of the related entity (node, user, provider item…). */
        public int|string $id,
        public string $label,
        /** Locale of `label`, null when it is not translated or unknown. */
        public ?string $labelLocale = null,
    ) {
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): object
    {
        return $this->entity;
    }
}
