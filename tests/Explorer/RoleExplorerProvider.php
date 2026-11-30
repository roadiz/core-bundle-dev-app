<?php

declare(strict_types=1);

namespace App\Tests\Explorer;

use RZ\Roadiz\CoreBundle\Explorer\RoleAwareExplorerProviderInterface;

/**
 * Explorer provider restricted to users granted with ROLE_ACCESS_SETTINGS.
 */
final class RoleExplorerProvider extends UndeclaredExplorerProvider implements RoleAwareExplorerProviderInterface
{
    #[\Override]
    public function getRequiredRole(): string
    {
        return 'ROLE_ACCESS_SETTINGS';
    }
}
