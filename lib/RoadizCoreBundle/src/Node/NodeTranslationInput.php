<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Node;

use RZ\Roadiz\CoreBundle\Entity\Translation;

/**
 * Translate a node into $to, copying its $from node-source (null for the default translation one) and, with
 * $offspring, translate its descendants too (sub-pages included), or with $blocks its own blocks only
 * (PageBlockResolver::findTranslatableBlockIds()). $offspring wins over $blocks.
 */
final readonly class NodeTranslationInput
{
    public function __construct(
        public ?Translation $from,
        public Translation $to,
        public bool $offspring = false,
        public bool $blocks = false,
    ) {
    }
}
