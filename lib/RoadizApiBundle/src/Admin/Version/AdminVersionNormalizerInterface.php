<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Version;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Serializes the `data` of a version (`GET /api/admin/{resource}/{id}/versions/{version}`, served
 * by AdminVersionProvider), e.g. node-source values as node item fields. Without a supporting
 * normalizer, `data` is the raw Gedmo state: versioned property values by property name,
 * associations as their identifiers (`['id' => …]`).
 *
 * Security contract: the provider has already voted on the subject and checked the versions
 * right; filter out the values the current actor may not view, as the current entity serializer
 * does.
 */
#[AutoconfigureTag]
interface AdminVersionNormalizerInterface
{
    /**
     * Whether the normalizer serializes the versions of this subject (its type, not the actor's rights).
     */
    public function supports(object $subject): bool;

    /**
     * @param array<string, mixed> $data versioned property values at this version, by property name
     *
     * @return array<string, mixed>
     */
    public function normalize(object $subject, array $data): array;
}
