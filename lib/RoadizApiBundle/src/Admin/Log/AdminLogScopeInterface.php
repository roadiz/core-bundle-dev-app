<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Log;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Other entities whose logs belong to the history of a subject (`GET /api/admin/{resource}/{id}/logs`,
 * served by AdminLogProvider), e.g. the node-sources of a node. The subject's own logs are always
 * listed.
 *
 * Security contract: the logs of these entities are shown to whoever may read the logs of the
 * subject, without any other vote. Only return entities that are part of the subject.
 */
#[AutoconfigureTag]
interface AdminLogScopeInterface
{
    /**
     * Whether the subject has such entities (its type, not the actor's rights).
     */
    public function supports(object $subject): bool;

    /**
     * Ids of the entities by class, as stored by the Doctrine log handler (`entity_class`, without
     * Doctrine proxy prefix).
     *
     * @return array<class-string, list<int|string>>
     */
    public function getLogEntities(object $subject): array;
}
