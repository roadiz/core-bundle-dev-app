<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Version;

use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Security\Actor;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Restores a version of an entity (`POST /api/admin/{resource}/{id}/versions/{version}/revert`, processed by
 * AdminVersionRevertProcessor): the `versions` behaviour generates this operation only for a subject class a
 * reverter supports.
 *
 * Security contract: the provider has already voted on the subject (404), checked the versions right (403) and the
 * operation `security`; vote ROLE_ACCESS_VERSIONS and the edit rights again on behalf of the actor, as a Core service
 * does, and refuse a read-only actor in revert().
 *
 * @experimental
 */
#[AutoconfigureTag]
interface AdminVersionReverterInterface
{
    /**
     * Whether it restores the versions of this entity class (its type, not the actor's rights).
     *
     * @param class-string $class
     */
    public function supports(string $class): bool;

    /**
     * The changes restoring the version would make and the warnings (values skipped), nothing written.
     *
     * @throws AccessDeniedException when the actor may not access versions or make one of the changes
     */
    public function check(Actor $actor, object $subject, int $version): CheckResult;

    /**
     * Restores the version as a new one.
     *
     * @throws AccessDeniedException     when the actor is read-only, may not access versions or make one of the changes
     * @throws ValidationFailedException when a restored value is invalid
     */
    public function revert(Actor $actor, object $subject, int $version): void;
}
