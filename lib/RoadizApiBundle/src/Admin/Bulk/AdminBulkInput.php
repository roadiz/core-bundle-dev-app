<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Bulk;

/**
 * Body of `POST /api/admin/{listing}/bulk/{action}`: the selection, `ids` or `filters` (exactly one), and the action
 * parameters.
 */
final class AdminBulkInput
{
    /** Item ids. */
    public mixed $ids = null;
    /** Filters of the listing, as its query parameters (every matching item). */
    public mixed $filters = null;
    /** Action parameters. */
    public mixed $parameters = null;
}
