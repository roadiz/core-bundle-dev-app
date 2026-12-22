<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Translation;

use RZ\Roadiz\ApiBundle\Admin\Resource\AdminAttribute;
use RZ\Roadiz\ApiBundle\Admin\State\AdminMergePatch;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Attribute\AttributeInput;
use RZ\Roadiz\CoreBundle\Attribute\AttributeManager;
use RZ\Roadiz\CoreBundle\Attribute\AttributeTranslationInput;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Entity\Attribute;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;

/**
 * Translated `label` and `options` of an attribute (`/api/admin/attributes/{id}/translations`), written by
 * AttributeManager::update(), which votes EDIT, validates, flushes and logs. A translation is deleted as in the
 * back-office, the default one excepted (AdminTranslationsProcessor).
 *
 * @internal
 */
final readonly class AttributeTranslationsHandler implements AdminServiceTranslationsHandlerInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AttributeManager $attributeManager,
        private TranslationRepository $translationRepository,
        private AdminMergePatch $mergePatch,
    ) {
    }

    #[\Override]
    public function supports(object $subject): bool
    {
        return $subject instanceof Attribute;
    }

    #[\Override]
    public function getTranslations(object $subject): array
    {
        \assert($subject instanceof Attribute);

        // As the attribute item reads them.
        return AdminAttribute::fromEntity($subject)->translations;
    }

    #[\Override]
    public function check(object $subject, string $locale, array $patch): CheckResult
    {
        \assert($subject instanceof Attribute);

        return $this->attributeManager->checkUpdate($this->adminAuthentication->getActor(), $subject, $this->input($subject, $locale, $patch)[0]);
    }

    #[\Override]
    public function upsert(object $subject, string $locale, array $patch, bool $dryRun): bool
    {
        \assert($subject instanceof Attribute);
        [$input, $created] = $this->input($subject, $locale, $patch);
        $actor = $this->adminAuthentication->getActor();
        if ($dryRun) {
            $this->attributeManager->checkUpdate($actor, $subject, $input)->throwIfInvalid($input);
        } else {
            $this->attributeManager->update($actor, $subject, $input);
        }

        return $created;
    }

    #[\Override]
    public function delete(object $subject, string $locale): void
    {
        \assert($subject instanceof Attribute);
        $input = AttributeInput::fromAttribute($subject);
        $input->translations = array_values(array_filter($input->translations, fn (AttributeTranslationInput $translation) => $translation->translation?->getLocale() !== $locale));
        $this->attributeManager->update($this->adminAuthentication->getActor(), $subject, $input);
    }

    /**
     * @param array<string, mixed> $patch
     *
     * @return array{AttributeInput, bool} the input of the attribute with the patched translation, and whether the
     *                                     translation is created
     */
    private function input(Attribute $attribute, string $locale, array $patch): array
    {
        $input = AttributeInput::fromAttribute($attribute);
        foreach ($input->translations as $translation) {
            if ($translation->translation?->getLocale() === $locale) {
                $this->mergePatch->apply($translation, $patch, ['label', 'options']);

                return [$input, false];
            }
        }
        // AdminTranslationsProcessor refused unknown and disabled locales.
        $translation = $this->translationRepository->findOneByLocaleAndAvailable($locale) ?? throw new \LogicException('Available locale expected.');
        $input->translations[] = $this->mergePatch->apply(new AttributeTranslationInput($translation), $patch, ['label', 'options']);

        return [$input, true];
    }
}
