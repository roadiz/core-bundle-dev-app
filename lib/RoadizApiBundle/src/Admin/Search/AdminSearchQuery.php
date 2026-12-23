<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Search;

use RZ\Roadiz\Core\AbstractEntities\TranslationInterface;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;

/**
 * Parameters of an administration search, validated by AdminSearchProvider.
 */
final readonly class AdminSearchQuery
{
    /**
     * @param string                          $search    searched text, at least AdminSearchProvider::MIN_LENGTH characters
     * @param non-empty-list<string>|null     $nodeTypes node-type names (`nodeType[]`)
     * @param string|null                     $locale    translation locale (`locale`)
     * @param Node|null                       $under     readable node whose subtree (itself included) is searched (`under`)
     * @param non-empty-list<NodeStatus>|null $statuses  node statuses (`status[]`), null for every status but deleted
     */
    public function __construct(
        public string $search,
        public ?array $nodeTypes = null,
        public ?string $locale = null,
        public ?Node $under = null,
        public ?array $statuses = null,
    ) {
    }

    /**
     * Locale of the first translation holding the searched text (the default one first), null when none does: the text
     * was found in an untranslated value, or only matches with the collation of the database (accents).
     *
     * @template T of object
     *
     * @param iterable<T>                    $translations entities with a `getTranslation()`
     * @param callable(T): list<string|null> $texts        searched texts of a translation
     */
    public function matchLocale(iterable $translations, callable $texts): ?string
    {
        $match = null;
        foreach ($translations as $item) {
            $translation = method_exists($item, 'getTranslation') ? $item->getTranslation() : null;
            if (
                $translation instanceof TranslationInterface
                && (null === $match || $translation->isDefaultTranslation())
                && array_any($texts($item), fn (?string $text) => str_contains(mb_strtolower($text ?? ''), mb_strtolower($this->search)))
            ) {
                $match = $translation->getLocale();
            }
        }

        return $match;
    }
}
