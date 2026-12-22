<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Translation;

use RZ\Roadiz\ApiBundle\Admin\Resource\AdminCustomForm;
use RZ\Roadiz\ApiBundle\Admin\State\AdminMergePatch;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\Core\AbstractEntities\TranslationInterface;
use RZ\Roadiz\CoreBundle\CustomForm\CustomFormManager;
use RZ\Roadiz\CoreBundle\CustomForm\CustomFormTranslationInput;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;

/**
 * Values of a custom form in a non-default translation (`/api/admin/custom_forms/{id}/translations`), written by
 * CustomFormManager::updateTranslation(), which votes EDIT, validates, flushes and logs. The default translation values
 * are the custom form own values: writing them is a 422. A translation left without any value is deleted.
 *
 * @internal
 */
final readonly class CustomFormTranslationsHandler implements AdminServiceTranslationsHandlerInterface
{
    private const array FIELDS = ['displayName', 'description', 'email', 'groupLabels', 'successMessage', 'confirmationEmailSubject'];

    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private CustomFormManager $customFormManager,
        private TranslationRepository $translationRepository,
        private AdminMergePatch $mergePatch,
    ) {
    }

    #[\Override]
    public function supports(object $subject): bool
    {
        return $subject instanceof CustomForm;
    }

    #[\Override]
    public function getTranslations(object $subject): array
    {
        \assert($subject instanceof CustomForm);

        // As the custom form item reads them.
        return AdminCustomForm::translationsOf($subject);
    }

    #[\Override]
    public function check(object $subject, string $locale, array $patch): CheckResult
    {
        \assert($subject instanceof CustomForm);
        $translation = $this->translation($locale);

        return $this->customFormManager->checkTranslation($this->adminAuthentication->getActor(), $subject, $translation, $this->input($subject, $translation, $patch));
    }

    #[\Override]
    public function upsert(object $subject, string $locale, array $patch, bool $dryRun): bool
    {
        \assert($subject instanceof CustomForm);
        $translation = $this->translation($locale);
        $input = $this->input($subject, $translation, $patch);
        $actor = $this->adminAuthentication->getActor();
        $created = null === $subject->getTranslationFor($translation);
        if ($dryRun) {
            $this->customFormManager->checkTranslation($actor, $subject, $translation, $input)->throwIfInvalid($input);
        } else {
            $this->customFormManager->updateTranslation($actor, $subject, $translation, $input);
        }

        return $created;
    }

    #[\Override]
    public function delete(object $subject, string $locale): void
    {
        \assert($subject instanceof CustomForm);
        foreach ($subject->getTranslations() as $translation) {
            if ($translation->getTranslation()->getLocale() === $locale) {
                // A translation without any value is deleted.
                $this->customFormManager->updateTranslation($this->adminAuthentication->getActor(), $subject, $translation->getTranslation(), new CustomFormTranslationInput());

                return;
            }
        }
    }

    /**
     * @param array<string, mixed> $patch
     */
    private function input(CustomForm $customForm, TranslationInterface $translation, array $patch): CustomFormTranslationInput
    {
        return $this->mergePatch->apply(CustomFormTranslationInput::fromTranslation($customForm->getTranslationFor($translation)), $patch, self::FIELDS);
    }

    private function translation(string $locale): TranslationInterface
    {
        // AdminTranslationsProcessor refused unknown and disabled locales.
        return $this->translationRepository->findOneByLocaleAndAvailable($locale) ?? throw new \LogicException('Available locale expected.');
    }
}
