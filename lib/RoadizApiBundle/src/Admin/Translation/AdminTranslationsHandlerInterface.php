<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Translation;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Reads and writes the translations of an entity declaring the `translations` behaviour
 * (`roadiz_api.behaviors: {translations: ~}`, see AdminBehaviorResourceExtractor), served by AdminTranslationsProvider
 * and AdminTranslationsProcessor, which load and vote on the entity, check the locale, run `dryRun`, flush, log and
 * answer (a handler whose service flushes and logs implements AdminServiceTranslationsHandlerInterface instead).
 *
 * Security contract: the operation has already voted on the entity (READ to list, EDIT to write by default); do not
 * expose values the entity item does not.
 *
 * @experimental the translation write convention may still change before the core resources adopt it
 */
#[AutoconfigureTag]
interface AdminTranslationsHandlerInterface
{
    /**
     * Whether the handler translates this entity (its type, not the actor's rights).
     */
    public function supports(object $subject): bool;

    /**
     * @return list<array<string, mixed>> one entry per translation, each with its `locale`, in any order
     */
    public function getTranslations(object $subject): array;

    /**
     * Applies a merge-patch (an absent property is unchanged) to the translation in an available locale, created
     * when missing. With $dryRun, only validates: nothing changes. Never flushes.
     *
     * @param array<string, mixed> $patch
     *
     * @return bool whether the translation is created
     *
     * @throws ValidationFailedException for invalid values (422)
     */
    public function upsert(object $subject, string $locale, array $patch, bool $dryRun): bool;

    /**
     * Removes the existing translation in a locale other than the default one. Never flushes.
     */
    public function delete(object $subject, string $locale): void;
}
