<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of `POST /api/admin/nodes` and `POST /api/admin/nodes/{id}/children` (NodeCreator).
 *
 * @internal
 */
final readonly class AdminNodeCreationInput
{
    public function __construct(
        /** Node-type name, see `/api/admin/node_types`. */
        #[Assert\NotBlank]
        public string $nodeType,
        /** Locale of the first node-source (default: the default translation), see `/api/admin/translations`. */
        public ?string $locale = null,
        /** Title of the first node-source (default: the node-type name and a unique suffix). */
        #[Assert\Length(max: 250)]
        public ?string $title = null,
        /** Default: the node-type `nodesVisibleByDefault`; another value needs the status right. */
        public ?bool $visible = null,
        /** `true` needs the status right. */
        public ?bool $hideChildren = null,
        /** `true` needs the status right. */
        public ?bool $locked = null,
        /** Default: last. */
        #[Assert\Valid]
        public ?AdminPlacementInput $placement = null,
    ) {
    }
}
