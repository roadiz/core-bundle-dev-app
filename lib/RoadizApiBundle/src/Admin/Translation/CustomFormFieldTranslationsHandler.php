<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Translation;

use RZ\Roadiz\ApiBundle\Admin\Resource\AdminCustomFormField;
use RZ\Roadiz\ApiBundle\Admin\State\AdminMergePatch;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\Core\AbstractEntities\TranslationInterface;
use RZ\Roadiz\CoreBundle\CustomForm\CustomFormFieldTranslationInput;
use RZ\Roadiz\CoreBundle\CustomForm\CustomFormManager;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;

/**
 * Values of a custom form field in a non-default translation (`/api/admin/custom_form_fields/{id}/translations`),
 * written by CustomFormManager::updateFieldTranslation(), which votes EDIT, validates, flushes and logs. The default
 * translation values are the field own values: writing them is a 422. A translation left without any value is deleted.
 *
 * @internal
 */
final readonly class CustomFormFieldTranslationsHandler implements AdminServiceTranslationsHandlerInterface
{
    private const array FIELDS = ['label', 'description', 'placeholder', 'choiceLabels'];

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
        return $subject instanceof CustomFormField;
    }

    #[\Override]
    public function getTranslations(object $subject): array
    {
        \assert($subject instanceof CustomFormField);

        // As the field item reads them.
        return AdminCustomFormField::translationsOf($subject);
    }

    #[\Override]
    public function check(object $subject, string $locale, array $patch): CheckResult
    {
        \assert($subject instanceof CustomFormField);
        $translation = $this->translation($locale);

        return $this->customFormManager->checkFieldTranslation($this->adminAuthentication->getActor(), $subject, $translation, $this->input($subject, $translation, $patch));
    }

    #[\Override]
    public function upsert(object $subject, string $locale, array $patch, bool $dryRun): bool
    {
        \assert($subject instanceof CustomFormField);
        $translation = $this->translation($locale);
        $input = $this->input($subject, $translation, $patch);
        $actor = $this->adminAuthentication->getActor();
        $created = null === $subject->getTranslationFor($translation);
        if ($dryRun) {
            $this->customFormManager->checkFieldTranslation($actor, $subject, $translation, $input)->throwIfInvalid($input);
        } else {
            $this->customFormManager->updateFieldTranslation($actor, $subject, $translation, $input);
        }

        return $created;
    }

    #[\Override]
    public function delete(object $subject, string $locale): void
    {
        \assert($subject instanceof CustomFormField);
        foreach ($subject->getTranslations() as $translation) {
            if ($translation->getTranslation()->getLocale() === $locale) {
                // A translation without any value is deleted.
                $this->customFormManager->updateFieldTranslation($this->adminAuthentication->getActor(), $subject, $translation->getTranslation(), new CustomFormFieldTranslationInput());

                return;
            }
        }
    }

    /**
     * @param array<string, mixed> $patch
     */
    private function input(CustomFormField $field, TranslationInterface $translation, array $patch): CustomFormFieldTranslationInput
    {
        return $this->mergePatch->apply(CustomFormFieldTranslationInput::fromTranslation($field->getTranslationFor($translation)), $patch, self::FIELDS);
    }

    private function translation(string $locale): TranslationInterface
    {
        // AdminTranslationsProcessor refused unknown and disabled locales.
        return $this->translationRepository->findOneByLocaleAndAvailable($locale) ?? throw new \LogicException('Available locale expected.');
    }
}
