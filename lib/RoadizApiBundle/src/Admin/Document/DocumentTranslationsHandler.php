<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Document;

use RZ\Roadiz\ApiBundle\Admin\State\AdminMergePatch;
use RZ\Roadiz\ApiBundle\Admin\Translation\AdminServiceTranslationsHandlerInterface;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\Core\AbstractEntities\TranslationInterface;
use RZ\Roadiz\CoreBundle\Document\DocumentTranslationInput;
use RZ\Roadiz\CoreBundle\Document\DocumentUpdater;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\DocumentTranslation;
use RZ\Roadiz\CoreBundle\Repository\DocumentTranslationRepository;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;

/**
 * Translated metadata of a document (`name`, `description`, `copyright`, `externalUrl`), written through
 * DocumentUpdater, which votes EDIT and READ, validates, saves and logs. Translations are not deleted
 * (`translations: {delete: false}`), as in the back-office.
 *
 * @internal
 */
final readonly class DocumentTranslationsHandler implements AdminServiceTranslationsHandlerInterface
{
    private const array FIELDS = ['name', 'description', 'copyright', 'externalUrl'];

    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AdminMergePatch $mergePatch,
        private DocumentUpdater $documentUpdater,
        private DocumentTranslationRepository $documentTranslationRepository,
        private TranslationRepository $translationRepository,
    ) {
    }

    #[\Override]
    public function supports(object $subject): bool
    {
        return $subject instanceof Document;
    }

    #[\Override]
    public function getTranslations(object $subject): array
    {
        \assert($subject instanceof Document);

        return array_values(array_map(fn (DocumentTranslation $translation) => [
            'id' => (int) $translation->getId(),
            'locale' => $translation->getTranslation()->getLocale(),
            'name' => $translation->getName(),
            'description' => $translation->getDescription(),
            'copyright' => $translation->getCopyright(),
            'externalUrl' => $translation->getExternalUrl(),
        ], $subject->getDocumentTranslations()->toArray()));
    }

    #[\Override]
    public function check(object $subject, string $locale, array $patch): CheckResult
    {
        \assert($subject instanceof Document);
        [$translation, , $input] = $this->input($subject, $locale, $patch);

        return $this->documentUpdater->checkTranslation($this->adminAuthentication->getActor(), $subject, $translation, $input);
    }

    #[\Override]
    public function upsert(object $subject, string $locale, array $patch, bool $dryRun): bool
    {
        \assert($subject instanceof Document);
        [$translation, $current, $input] = $this->input($subject, $locale, $patch);
        $actor = $this->adminAuthentication->getActor();
        if ($dryRun) {
            $this->documentUpdater->checkTranslation($actor, $subject, $translation, $input)->throwIfInvalid($input);
        } else {
            $this->documentUpdater->updateTranslation($actor, $subject, $translation, $input);
        }

        return null === $current;
    }

    /**
     * @param array<string, mixed> $patch
     *
     * @return array{TranslationInterface, DocumentTranslation|null, DocumentTranslationInput} the locale, the current
     *                                                                                         translation and the patched input
     */
    private function input(object $subject, string $locale, array $patch): array
    {
        \assert($subject instanceof Document);
        // AdminTranslationsProcessor already refused unknown and disabled locales.
        $translation = $this->translationRepository->findOneByLocaleAndAvailable($locale)
            ?? throw new \LogicException(\sprintf('Unavailable locale "%s".', $locale));
        $current = $this->documentTranslationRepository->findOneByDocumentAndTranslation($subject, $translation);

        return [$translation, $current, $this->mergePatch->apply(DocumentTranslationInput::fromTranslation($current), $patch, self::FIELDS)];
    }

    #[\Override]
    public function delete(object $subject, string $locale): void
    {
        throw new \LogicException('Document translations are not deleted (translations: {delete: false}).');
    }
}
