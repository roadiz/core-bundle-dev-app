<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Reference;

/**
 * A declared reference: entities of `$source` reference entities of `$target` through their
 * association `$association` (class names as mapped by Doctrine).
 */
final readonly class EntityReference
{
    /**
     * @param class-string $source
     * @param class-string $target
     */
    public function __construct(
        public string $source,
        public string $association,
        public string $target,
    ) {
    }
}
