<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Translation;

use RZ\Roadiz\ApiBundle\Admin\State\AdminMergePatch;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\Core\AbstractEntities\TranslationInterface;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\FolderTranslation;
use RZ\Roadiz\CoreBundle\Folder\FolderManager;
use RZ\Roadiz\CoreBundle\Folder\FolderTranslationInput;
use RZ\Roadiz\CoreBundle\Repository\FolderTranslationRepository;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;

/**
 * Translated `name` of a folder (`/api/admin/folders/{id}/translations`), written by FolderManager, which votes EDIT,
 * validates, flushes and logs. In the default translation, the folder name follows the label (see
 * FolderManager::checkTranslation()). Translations are not deleted (`delete: false`).
 *
 * @internal
 */
final readonly class FolderTranslationsHandler implements AdminServiceTranslationsHandlerInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private FolderManager $folderManager,
        private FolderTranslationRepository $folderTranslationRepository,
        private TranslationRepository $translationRepository,
        private AdminMergePatch $mergePatch,
    ) {
    }

    #[\Override]
    public function supports(object $subject): bool
    {
        return $subject instanceof Folder;
    }

    #[\Override]
    public function getTranslations(object $subject): array
    {
        \assert($subject instanceof Folder);

        return array_values(array_map(
            fn (FolderTranslation $translation) => ['locale' => $translation->getTranslation()->getLocale(), 'name' => $translation->getName()],
            $subject->getTranslatedFolders()->toArray(),
        ));
    }

    #[\Override]
    public function check(object $subject, string $locale, array $patch): CheckResult
    {
        \assert($subject instanceof Folder);
        [$translation, , $input] = $this->input($subject, $locale, $patch);

        return $this->folderManager->checkTranslation($this->adminAuthentication->getActor(), $subject, $translation, $input);
    }

    #[\Override]
    public function upsert(object $subject, string $locale, array $patch, bool $dryRun): bool
    {
        \assert($subject instanceof Folder);
        [$translation, $current, $input] = $this->input($subject, $locale, $patch);
        $actor = $this->adminAuthentication->getActor();
        if ($dryRun) {
            $this->folderManager->checkTranslation($actor, $subject, $translation, $input)->throwIfInvalid($input);
        } else {
            $this->folderManager->updateTranslation($actor, $subject, $translation, $input);
        }

        return null === $current;
    }

    /**
     * @param array<string, mixed> $patch
     *
     * @return array{TranslationInterface, FolderTranslation|null, FolderTranslationInput} the locale, the current
     *                                                                                     translation and the patched input
     */
    private function input(Folder $folder, string $locale, array $patch): array
    {
        // AdminTranslationsProcessor refused unknown and disabled locales.
        $translation = $this->translationRepository->findOneByLocaleAndAvailable($locale) ?? throw new \LogicException('Available locale expected.');
        $current = $this->folderTranslationRepository->findOneByFolderAndTranslation($folder, $translation);

        return [$translation, $current, $this->mergePatch->apply(FolderTranslationInput::fromTranslation($current), $patch, ['name'])];
    }

    #[\Override]
    public function delete(object $subject, string $locale): void
    {
        throw new \LogicException('Folder translations are deleted with their folder only.');
    }
}
