<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Outcome of a cache clear (`POST /api/admin/cache/clear`): what each purge subscriber reported.
 *
 * @internal
 */
final readonly class AdminCacheClear implements AdminResourceInterface
{
    /**
     * @param list<array{message: string, description: string|null}> $messages
     * @param list<array{message: string, description: string|null}> $errors
     */
    public function __construct(
        private User $user,
        /** Caches cleared by a purge subscriber (OPcache, reverse proxies, Cloudflare…). */
        public array $messages,
        /** Caches a purge subscriber could not clear: the other caches are cleared anyway. */
        public array $errors,
    ) {
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): User
    {
        return $this->user;
    }
}
