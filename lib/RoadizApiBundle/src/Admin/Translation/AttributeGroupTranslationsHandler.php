<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Translation;

use RZ\Roadiz\ApiBundle\Admin\Resource\AdminAttributeGroup;
use RZ\Roadiz\ApiBundle\Admin\State\AdminMergePatch;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Attribute\AttributeGroupInput;
use RZ\Roadiz\CoreBundle\Attribute\AttributeGroupTranslationInput;
use RZ\Roadiz\CoreBundle\Attribute\AttributeManager;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Entity\AttributeGroup;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;

/**
 * Translated `name` of an attribute group (`/api/admin/attribute_groups/{id}/translations`), unique by locale, written
 * by AttributeManager::updateGroup(), which votes EDIT, validates, flushes and logs. A translation is deleted as in the
 * back-office, the default one excepted (AdminTranslationsProcessor).
 *
 * @internal
 */
final readonly class AttributeGroupTranslationsHandler implements AdminServiceTranslationsHandlerInterface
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
        return $subject instanceof AttributeGroup;
    }

    #[\Override]
    public function getTranslations(object $subject): array
    {
        \assert($subject instanceof AttributeGroup);

        return AdminAttributeGroup::fromEntity($subject)->translations;
    }

    #[\Override]
    public function check(object $subject, string $locale, array $patch): CheckResult
    {
        \assert($subject instanceof AttributeGroup);

        return $this->attributeManager->checkUpdateGroup($this->adminAuthentication->getActor(), $subject, $this->input($subject, $locale, $patch)[0]);
    }

    #[\Override]
    public function upsert(object $subject, string $locale, array $patch, bool $dryRun): bool
    {
        \assert($subject instanceof AttributeGroup);
        [$input, $created] = $this->input($subject, $locale, $patch);
        $actor = $this->adminAuthentication->getActor();
        if ($dryRun) {
            $this->attributeManager->checkUpdateGroup($actor, $subject, $input)->throwIfInvalid($input);
        } else {
            $this->attributeManager->updateGroup($actor, $subject, $input);
        }

        return $created;
    }

    #[\Override]
    public function delete(object $subject, string $locale): void
    {
        \assert($subject instanceof AttributeGroup);
        $input = AttributeGroupInput::fromGroup($subject);
        $input->translations = array_values(array_filter($input->translations, fn (AttributeGroupTranslationInput $translation) => $translation->translation?->getLocale() !== $locale));
        $this->attributeManager->updateGroup($this->adminAuthentication->getActor(), $subject, $input);
    }

    /**
     * @param array<string, mixed> $patch
     *
     * @return array{AttributeGroupInput, bool} the input of the group with the patched translation, and whether the
     *                                          translation is created
     */
    private function input(AttributeGroup $group, string $locale, array $patch): array
    {
        $input = AttributeGroupInput::fromGroup($group);
        foreach ($input->translations as $translation) {
            if ($translation->translation?->getLocale() === $locale) {
                $this->mergePatch->apply($translation, $patch, ['name']);

                return [$input, false];
            }
        }
        // AdminTranslationsProcessor refused unknown and disabled locales.
        $translation = $this->translationRepository->findOneByLocaleAndAvailable($locale) ?? throw new \LogicException('Available locale expected.');
        $input->translations[] = $this->mergePatch->apply(new AttributeGroupTranslationInput($translation), $patch, ['name']);

        return [$input, true];
    }
}
