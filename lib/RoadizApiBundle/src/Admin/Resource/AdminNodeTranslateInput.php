<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of `POST /api/admin/nodes/{id}/translate` (NodeTranslatorService).
 *
 * @internal
 */
final readonly class AdminNodeTranslateInput
{
    public function __construct(
        /** Locale to translate into, see `/api/admin/translations`. */
        #[Assert\NotBlank]
        public string $to,
        /** Locale of the node-source to copy; absent or `null`: the default translation one. */
        public ?string $from = null,
        /** Also translate the descendants, skipping those already translated (resumes an interrupted translation). */
        public bool $offspring = false,
        /** Also translate the blocks of the page, not its sub-pages, skipping those already translated; `offspring` wins. */
        public bool $blocks = false,
    ) {
    }
}
