<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Form\DataTransformer;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Persistence\ObjectManager;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\TagTranslation;
use RZ\Roadiz\CoreBundle\Entity\TagTranslationDocuments;
use RZ\Roadiz\CoreBundle\Tag\TagManager;
use Symfony\Component\Form\DataTransformerInterface;
use Symfony\Component\Form\Exception\TransformationFailedException;

/**
 * @deprecated since 2.8, will be removed in 3.0, bind a TagTranslationInput with DocumentCollectionType and save it with
 *             TagManager::updateTranslation() instead
 */
final readonly class TagTranslationDocumentsTransformer implements DataTransformerInterface
{
    public function __construct(private ObjectManager $manager, private TagTranslation $tagTranslation)
    {
        trigger_deprecation('roadiz/core-bundle', '2.8', 'Class "%s" is deprecated, use "%s::updateTranslation()" instead.', self::class, TagManager::class);
    }

    /**
     * Transform TagTranslationDocuments join entities
     * to Document entities for displaying in document VueJS component.
     *
     * @param TagTranslationDocuments[]|null $value
     *
     * @return Document[]
     */
    #[\Override]
    public function transform(mixed $value): array
    {
        if (empty($value)) {
            return [];
        }
        $documents = [];
        foreach ($value as $tagTranslationDocument) {
            $documents[] = $tagTranslationDocument->getDocument();
        }

        return $documents;
    }

    /**
     * @param array<int> $value
     */
    #[\Override]
    public function reverseTransform(mixed $value): ArrayCollection
    {
        if (!$value) {
            return new ArrayCollection();
        }

        $documents = new ArrayCollection();
        $position = 0;
        foreach ($value as $documentId) {
            $document = $this->manager
                ->getRepository(Document::class)
                ->find($documentId)
            ;
            if (null === $document) {
                throw new TransformationFailedException(sprintf('A document with id "%s" does not exist!', $documentId));
            }

            $ttd = new TagTranslationDocuments($this->tagTranslation, $document);
            $ttd->setPosition($position);
            $this->manager->persist($ttd);
            $documents->add($ttd);

            ++$position;
        }

        return $documents;
    }
}
