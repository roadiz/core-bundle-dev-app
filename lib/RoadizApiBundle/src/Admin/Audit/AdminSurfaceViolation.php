<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Audit;

/**
 * A rule of the administration surface broken by an operation, a route or an entity (AdminSurfaceAuditor).
 */
final readonly class AdminSurfaceViolation
{
    /**
     * @param string      $rule      e.g. `security`, `listing`, `read_only`, `logs_coverage`, `route`, `audit`
     * @param string|null $class     resource class of the operation, entity class, or class of the route
     *                               (`_api_resource_class` or controller); null for a route without one
     * @param string|null $operation operation name (`<generated NotExposed>` for the operation API Platform adds),
     *                               route name, or null for an entity
     */
    public function __construct(
        public string $rule,
        public ?string $class,
        public ?string $operation,
        public string $message,
    ) {
    }
}
