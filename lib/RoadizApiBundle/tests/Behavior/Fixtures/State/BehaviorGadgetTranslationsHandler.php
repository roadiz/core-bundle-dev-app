<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Behavior\Fixtures\State;

use RZ\Roadiz\ApiBundle\Admin\Translation\AdminTranslationsHandlerInterface;
use RZ\Roadiz\ApiBundle\Tests\Behavior\Fixtures\Entity\BehaviorGadget;

/**
 * Translations stored in BehaviorGadget::$translations, a `title` per locale. Generic: it never flushes nor logs,
 * AdminTranslationsProcessor does.
 */
final class BehaviorGadgetTranslationsHandler implements AdminTranslationsHandlerInterface
{
    #[\Override]
    public function supports(object $subject): bool
    {
        return $subject instanceof BehaviorGadget;
    }

    #[\Override]
    public function getTranslations(object $subject): array
    {
        \assert($subject instanceof BehaviorGadget);
        $translations = [];
        foreach ($subject->translations as $locale => $translation) {
            $translations[] = ['locale' => $locale, ...$translation];
        }

        return $translations;
    }

    #[\Override]
    public function upsert(object $subject, string $locale, array $patch, bool $dryRun): bool
    {
        \assert($subject instanceof BehaviorGadget);
        $created = !isset($subject->translations[$locale]);
        $title = $patch['title'] ?? $subject->translations[$locale]['title'] ?? '';
        if (!$dryRun) {
            $subject->translations = [...$subject->translations, $locale => ['title' => \is_string($title) ? $title : '']];
        }

        return $created;
    }

    #[\Override]
    public function delete(object $subject, string $locale): void
    {
        \assert($subject instanceof BehaviorGadget);
        $translations = $subject->translations;
        unset($translations[$locale]);
        $subject->translations = $translations;
    }
}
