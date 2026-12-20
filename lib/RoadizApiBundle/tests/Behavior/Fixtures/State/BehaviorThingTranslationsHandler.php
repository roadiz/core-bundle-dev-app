<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Behavior\Fixtures\State;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\ApiBundle\Admin\Translation\AdminServiceTranslationsHandlerInterface;
use RZ\Roadiz\ApiBundle\Tests\Behavior\Fixtures\Entity\BehaviorThing;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Translations stored in BehaviorThing::$translations: a non-blank `title` per locale. Service-backed, as a Core
 * manager: it flushes and logs its writes itself (`Thing translation saved|deleted: {locale}`), the processor does not.
 */
final readonly class BehaviorThingTranslationsHandler implements AdminServiceTranslationsHandlerInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private LoggerInterface $logger,
    ) {
    }

    #[\Override]
    public function supports(object $subject): bool
    {
        return $subject instanceof BehaviorThing;
    }

    #[\Override]
    public function getTranslations(object $subject): array
    {
        \assert($subject instanceof BehaviorThing);
        $translations = [];
        foreach ($subject->translations as $locale => $translation) {
            $translations[] = ['locale' => $locale, ...$translation];
        }

        return $translations;
    }

    #[\Override]
    public function upsert(object $subject, string $locale, array $patch, bool $dryRun): bool
    {
        \assert($subject instanceof BehaviorThing);
        $title = \array_key_exists('title', $patch) ? $patch['title'] : ($subject->translations[$locale]['title'] ?? null);
        if (!\is_string($title) || '' === trim($title)) {
            throw new ValidationFailedException($patch, new ConstraintViolationList([new ConstraintViolation('This value should not be blank.', null, [], $patch, 'title', $title)]));
        }
        $created = !isset($subject->translations[$locale]);
        if (!$dryRun) {
            $subject->translations = [...$subject->translations, $locale => ['title' => $title]];
            $this->entityManager->flush();
            $this->logger->info('Thing translation saved: '.$locale, ['entity' => $subject]);
        }

        return $created;
    }

    #[\Override]
    public function delete(object $subject, string $locale): void
    {
        \assert($subject instanceof BehaviorThing);
        $translations = $subject->translations;
        unset($translations[$locale]);
        $subject->translations = $translations;
        $this->entityManager->flush();
        $this->logger->info('Thing translation deleted: '.$locale, ['entity' => $subject]);
    }
}
