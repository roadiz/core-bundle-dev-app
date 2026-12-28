<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\Redirection;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Body of `POST /api/admin/redirections` (RedirectionManager::create, which validates the values as the back-office
 * form does).
 *
 * @internal
 */
final class AdminRedirectionInput
{
    public function __construct(
        /** Path to redirect: not blank, at most 255 characters, unique. */
        public string $query = '',
        /** Target URI, at most 2048 characters. */
        public ?string $redirectUri = null,
        /** HTTP status: 301 (permanent) or 302 (temporary). */
        public int $type = 301,
        /** Target node-source id (`id` of a node `sources`), whose node must be readable. */
        public ?int $redirectNodeSource = null,
    ) {
    }

    /**
     * The redirection to create, not persisted: the subject of the CREATE vote.
     */
    #[Ignore]
    public function getEntity(): Redirection
    {
        return (new Redirection())->setQuery($this->query)->setType($this->type);
    }
}
