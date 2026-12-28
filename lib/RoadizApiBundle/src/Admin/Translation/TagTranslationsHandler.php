<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Translation;

use RZ\Roadiz\ApiBundle\Admin\Document\AdminDocumentNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Document\AdminDocumentReferences;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminTag;
use RZ\Roadiz\ApiBundle\Admin\State\AdminMergePatch;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\Core\AbstractEntities\TranslationInterface;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\TagTranslation;
use RZ\Roadiz\CoreBundle\Repository\TagTranslationRepository;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Tag\TagManager;
use RZ\Roadiz\CoreBundle\Tag\TagTranslationInput;

/**
 * Translated `name`, `description` and ordered `documents` (ids) of a tag (`/api/admin/tags/{id}/translations`),
 * written by TagManager, which votes EDIT (and DocumentVoter::ATTACH on each added document), validates, flushes and
 * logs. Documents already in the translation are kept, readable or not; an added one must exist and be readable
 * (else a 404). In the default translation, the tag name follows the name (see TagManager::checkTranslation()).
 * Translations are not deleted (`delete: false`), as in the back-office.
 *
 * @internal
 */
final readonly class TagTranslationsHandler implements AdminServiceTranslationsHandlerInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private TagManager $tagManager,
        private TagTranslationRepository $tagTranslationRepository,
        private TranslationRepository $translationRepository,
        private AdminDocumentReferences $documentReferences,
        private AdminDocumentNormalizer $documentNormalizer,
        private AdminMergePatch $mergePatch,
    ) {
    }

    #[\Override]
    public function supports(object $subject): bool
    {
        return $subject instanceof Tag;
    }

    #[\Override]
    public function getTranslations(object $subject): array
    {
        \assert($subject instanceof Tag);

        // As the tag item reads them.
        return AdminTag::fromEntity($subject, $this->documentNormalizer)->translations;
    }

    #[\Override]
    public function check(object $subject, string $locale, array $patch): CheckResult
    {
        \assert($subject instanceof Tag);
        [$translation, , $input] = $this->input($subject, $locale, $patch);

        return $this->tagManager->checkTranslation($this->adminAuthentication->getActor(), $subject, $translation, $input);
    }

    #[\Override]
    public function upsert(object $subject, string $locale, array $patch, bool $dryRun): bool
    {
        \assert($subject instanceof Tag);
        [$translation, $current, $input] = $this->input($subject, $locale, $patch);
        $actor = $this->adminAuthentication->getActor();
        if ($dryRun) {
            $this->tagManager->checkTranslation($actor, $subject, $translation, $input)->throwIfInvalid($input);
        } else {
            $this->tagManager->updateTranslation($actor, $subject, $translation, $input);
        }

        return null === $current;
    }

    /**
     * @param array<string, mixed> $patch
     *
     * @return array{TranslationInterface, TagTranslation|null, TagTranslationInput} the locale, the current translation
     *                                                                               and the patched input
     */
    private function input(Tag $tag, string $locale, array $patch): array
    {
        // AdminTranslationsProcessor refused unknown and disabled locales.
        $translation = $this->translationRepository->findOneByLocaleAndAvailable($locale) ?? throw new \LogicException('Available locale expected.');
        $current = $this->tagTranslationRepository->findOneByTagAndTranslation($tag, $translation);
        $input = $this->mergePatch->apply(null !== $current ? TagTranslationInput::fromTranslation($current) : new TagTranslationInput(), $patch, ['name', 'description']);
        if (\array_key_exists('documents', $patch)) {
            $input->documents = $this->documentReferences->list($patch['documents'], $input->documents);
        }

        return [$translation, $current, $input];
    }

    #[\Override]
    public function delete(object $subject, string $locale): void
    {
        throw new \LogicException('Tag translations are deleted with their tag only.');
    }
}
