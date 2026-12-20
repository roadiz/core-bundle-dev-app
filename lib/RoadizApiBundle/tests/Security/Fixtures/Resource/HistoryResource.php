<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Security\Fixtures\Resource;

use RZ\Roadiz\ApiBundle\Tests\Security\Fixtures\Entity\UnversionedLoggable;

final class HistoryResource extends AbstractFixtureResource
{
    #[\Override]
    public function getEntity(): UnversionedLoggable
    {
        return new UnversionedLoggable();
    }
}
