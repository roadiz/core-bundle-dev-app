<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Test;

use RZ\Roadiz\ApiBundle\Entity\ApiToken;
use RZ\Roadiz\ApiBundle\Token\ApiTokenIssuer;
use RZ\Roadiz\ApiBundle\Token\ApiTokenOrigin;
use RZ\Roadiz\CoreBundle\Entity\User;

/**
 * Personal API tokens for the functional tests of a bundle or project (KernelTestCase and its subclasses), with the
 * administration surface enabled in the test kernel.
 */
trait AdminApiTokenTrait // @phpstan-ignore trait.unused
{
    /**
     * Issues a token of a persisted, enabled user holding ROLE_BACKEND_USER. Send its secret in the header
     * `Authorization: Bearer <secret>`.
     *
     * @param bool $administration false: the token is never granted `roadiz_api.admin.administration_roles`
     *
     * @return array{token: ApiToken, secret: string}
     */
    protected static function issueAdminApiToken(User $user, bool $readOnly = false, bool $administration = true): array
    {
        $issuer = static::getContainer()->get(ApiTokenIssuer::class);
        \assert($issuer instanceof ApiTokenIssuer);

        return $issuer->issue($user, 'test '.$user->getUserIdentifier(), ApiTokenOrigin::CONSOLE, $readOnly, administration: $administration);
    }
}
