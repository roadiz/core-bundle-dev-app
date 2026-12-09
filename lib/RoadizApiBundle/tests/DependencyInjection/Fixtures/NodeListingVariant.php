<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\DependencyInjection\Fixtures;

final class NodeListingVariant extends PlainNodeListing
{
    #[\Override]
    public static function getOperation(): string
    {
        return 'variant';
    }
}
