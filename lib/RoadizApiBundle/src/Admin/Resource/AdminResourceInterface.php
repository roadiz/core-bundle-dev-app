<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

/**
 * Implemented by every administration resource class (DTO served under `/api/admin/`).
 *
 * Voters only know Core entities: item operations vote on the entity, e.g.
 * `security: "is_granted('READ', object.getEntity())"`.
 */
interface AdminResourceInterface
{
    public function getEntity(): object;
}
