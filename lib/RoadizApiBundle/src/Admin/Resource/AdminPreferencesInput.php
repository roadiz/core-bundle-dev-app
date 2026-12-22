<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

/**
 * Body of `PUT /api/admin/me/preferences`: the whole preferences document, replacing the stored one.
 *
 * @internal
 */
final readonly class AdminPreferencesInput
{
    /**
     * @param array<mixed> $preferences
     */
    public function __construct(
        /** Opaque JSON object, `{}` to clear the preferences. */
        public array $preferences,
    ) {
    }
}
