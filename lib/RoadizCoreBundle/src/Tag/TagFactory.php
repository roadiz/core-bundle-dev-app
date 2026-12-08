<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tag;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\Core\AbstractEntities\TranslationInterface;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\TagTranslation;
use RZ\Roadiz\CoreBundle\Repository\TagRepository;
use RZ\Roadiz\Utils\StringHandler;

final readonly class TagFactory
{
    public function __construct(private ManagerRegistry $managerRegistry)
    {
    }

    /**
     * @deprecated since 2.8, will be removed in 3.0, use TagManager::create() or TagManager::createMany() instead: this
     *             method creates tags without any access check nor event, and returns an existing tag with the same name
     */
    public function create(string $name, ?TranslationInterface $translation = null, ?Tag $parent = null, int|float $latestPosition = 0): Tag
    {
        trigger_deprecation('roadiz/core-bundle', '2.8', 'Method "%s()" is deprecated, use "%s::create()" instead.', __METHOD__, TagManager::class);
        $name = strip_tags(trim($name));
        $tagName = StringHandler::slugify($name);
        if (empty($tagName)) {
            throw new \RuntimeException('Tag name is empty.');
        }
        if (\mb_strlen($tagName) > 250) {
            throw new \InvalidArgumentException(sprintf('Tag name "%s" is too long.', $tagName));
        }

        /** @var TagRepository $repository */
        $repository = $this->managerRegistry->getRepository(Tag::class);

        if (null !== $tag = $repository->findOneByTagName($tagName)) {
            return $tag;
        }

        $translation ??= $this->managerRegistry->getRepository(TranslationInterface::class)->findDefault();

        if ($latestPosition <= 0) {
            /*
             * Get latest position to add tags after.
             * Warning: need to flush between calls
             */
            $latestPosition = $repository->findLatestPositionInParent($parent);
        }

        $manager = $this->managerRegistry->getManagerForClass(Tag::class);
        if (null === $manager) {
            throw new \RuntimeException('No entity manager found for Tag class.');
        }

        $tag = new Tag();
        $tag->setTagName($name);
        $tag->setParent($parent);
        $tag->setPosition(++$latestPosition);
        $tag->setVisible(true);
        $manager->persist($tag);

        $translatedTag = new TagTranslation($tag, $translation);
        $translatedTag->setName($name);
        $manager->persist($translatedTag);

        return $tag;
    }
}
