<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Security\Fixtures\Resource;

use RZ\Roadiz\ApiBundle\Admin\Resource\AdminResourceInterface;

/**
 * Security meta-test fixture: metadata only (Fixtures/admin_resources/), never served.
 */
abstract class AbstractFixtureResource implements AdminResourceInterface
{
    public ?int $id = null;

    #[\Override]
    public function getEntity(): object
    {
        return new \stdClass();
    }
}
