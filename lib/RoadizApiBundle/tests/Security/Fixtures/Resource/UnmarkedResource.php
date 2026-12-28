<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Security\Fixtures\Resource;

/**
 * Security meta-test fixture: served under /api/admin/ without implementing AdminResourceInterface.
 */
final class UnmarkedResource
{
    public ?int $id = null;
}
