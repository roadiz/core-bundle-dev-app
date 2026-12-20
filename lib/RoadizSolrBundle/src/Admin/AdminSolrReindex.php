<?php

declare(strict_types=1);

namespace RZ\Roadiz\SolrBundle\Admin;

use RZ\Roadiz\ApiBundle\Admin\Resource\AdminResourceInterface;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Full Solr reindex queued from the administration API (`POST /api/admin/solr/reindex`, AdminSolrReindexProcessor).
 * Only mapped when RoadizApiBundle enables its administration surface (RoadizSolrExtension::prepend()).
 */
final readonly class AdminSolrReindex implements AdminResourceInterface
{
    public function __construct(
        private User $user,
    ) {
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): User
    {
        return $this->user;
    }
}
