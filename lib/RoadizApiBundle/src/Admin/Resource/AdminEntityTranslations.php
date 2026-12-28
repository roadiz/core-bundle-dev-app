<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Translations of an entity (`/api/admin/{resource}/{id}/translations`), default locale first, as its
 * AdminTranslationsHandlerInterface returns them.
 */
final readonly class AdminEntityTranslations implements AdminResourceInterface
{
    /**
     * @param list<array<string, mixed>> $translations
     */
    public function __construct(
        private object $subject,
        /** Id of the translated entity. */
        public int|string $id,
        /** One entry per translation, each with its `locale`, default locale first. */
        public array $translations,
    ) {
    }

    /**
     * The translation in this locale, null when missing.
     *
     * @return array<string, mixed>|null
     */
    #[Ignore]
    public function get(string $locale): ?array
    {
        foreach ($this->translations as $translation) {
            if ($locale === ($translation['locale'] ?? null)) {
                return $translation;
            }
        }

        return null;
    }

    /**
     * Id as a string, bound to `{id}`: API Platform casts a UUID to an integer for `$id`, an integer or a string.
     */
    #[Ignore]
    public function getSubjectId(): string
    {
        return (string) $this->id;
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): object
    {
        return $this->subject;
    }
}
