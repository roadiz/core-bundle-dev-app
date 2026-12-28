<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of `PUT /api/admin/nodes/{id}/tags` (NodeTagger): the whole tag list of the node, replacing the current one.
 *
 * @internal
 */
final readonly class AdminNodeTagsInput
{
    /**
     * @param list<mixed> $tags validated as positive integers: the serializer does not check collection items
     */
    public function __construct(
        /** Tag ids, in order (a repeated id is kept once); `[]` to remove every tag. */
        #[Assert\All([new Assert\NotNull(), new Assert\Type('integer'), new Assert\Positive()])]
        public array $tags,
    ) {
    }
}
