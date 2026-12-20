<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Translation;

use RZ\Roadiz\ApiBundle\Admin\Document\AdminDocumentNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminTag;
use RZ\Roadiz\ApiBundle\Admin\State\AdminMergePatch;
use RZ\Roadiz\ApiBundle\Repository\AdminDocumentRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\Core\AbstractEntities\TranslationInterface;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\TagTranslation;
use RZ\Roadiz\CoreBundle\Repository\TagTranslationRepository;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Tag\TagManager;
use RZ\Roadiz\CoreBundle\Tag\TagTranslationInput;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Translated `name`, `description` and ordered `documents` (ids) of a tag (`/api/admin/tags/{id}/translations`),
 * written by TagManager, which votes EDIT (and DocumentVoter::ATTACH on each added document), validates, flushes and
 * logs. Documents already in the translation are kept, readable or not; an added one must exist and be readable
 * (else a 404). In the default translation, the tag name follows the name (see TagManager::checkTranslation()).
 * Translations are not deleted (`delete: false`), as in the back-office.
 */
final readonly class TagTranslationsHandler implements AdminServiceTranslationsHandlerInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private TagManager $tagManager,
        private TagTranslationRepository $tagTranslationRepository,
        private TranslationRepository $translationRepository,
        private AdminDocumentRepository $documentRepository,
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
            $input->documents = $this->documents($patch['documents'], $input->documents);
        }

        return [$translation, $current, $input];
    }

    /**
     * @param list<Document> $current documents of the translation
     *
     * @return list<Document> the documents of these ids, in their order
     *
     * @throws UnprocessableEntityHttpException when the value is not a list of ids
     * @throws NotFoundHttpException            when an added document does not exist or is not readable
     */
    private function documents(mixed $ids, array $current): array
    {
        if (!\is_array($ids) || !array_is_list($ids)) {
            throw new UnprocessableEntityHttpException('"documents" must be a list of document ids.');
        }
        $linked = [];
        foreach ($current as $document) {
            $linked[(int) $document->getId()] = $document;
        }
        $documents = [];
        foreach ($ids as $id) {
            if (!\is_int($id)) {
                throw new UnprocessableEntityHttpException('"documents" must be a list of document ids.');
            }
            $document = $linked[$id] ?? $this->documentRepository->findOneById($id);
            if (null === $document || (!isset($linked[$id]) && !$this->documentNormalizer->canRead($document))) {
                throw new NotFoundHttpException(\sprintf('Document %d not found.', $id));
            }
            $documents[] = $document;
        }

        return $documents;
    }

    #[\Override]
    public function delete(object $subject, string $locale): void
    {
        throw new \LogicException('Tag translations are deleted with their tag only.');
    }
}
