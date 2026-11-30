<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Explorer;

/**
 * Optional interface for explorer providers that require a role in the back-office explorer.
 * Providers that do not implement it only require ROLE_BACKEND_USER.
 */
interface RoleAwareExplorerProviderInterface
{
    public function getRequiredRole(): string;
}
