<?php

declare(strict_types=1);

namespace App\Story;

use App\GeneratedEntity\NSArticle;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\TagTranslation;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use Zenstruck\Foundry\Story;

final class TagStory extends Story
{
    private const string CHILDREN_COLOR = '#1f7a8c';

    public function __construct(
        private readonly EntityManagerInterface $manager,
    ) {
    }

    #[\Override]
    public function build(): void
    {
        $translation = AbstractNodeStory::expect(TranslationsStory::get('defaultTranslation'), Translation::class);
        $frenchTranslation = AbstractNodeStory::expect(TranslationsStory::get('frenchTranslation'), Translation::class);
        $manager = $this->manager;

        // Fixtures are loaded inside the fixtures loader transaction: entities are built directly.
        $parentTag = $this->createTag('themes', $translation, null, 1);
        $children = [];
        foreach (['backend', 'frontend', 'api', 'devops'] as $i => $name) {
            $children[] = $this->createTag($name, $translation, $parentTag, $i + 1);
        }
        $manager->flush();

        foreach ([
            [$parentTag, 'Themes'],
            [$children[0], 'Backend'],
            [$children[1], 'Frontend'],
            [$children[2], 'API'],
            [$children[3], 'DevOps'],
        ] as [$tag, $name]) {
            $manager->persist(
                (new TagTranslation($tag, $frenchTranslation))
                    ->setName($name)
            );
        }

        $articles = ArticleStory::getPool('articles');
        AbstractNodeStory::expect($articles[0] ?? null, NSArticle::class)->getNode()->addTag($children[0])->addTag($children[2]);
        AbstractNodeStory::expect($articles[1] ?? null, NSArticle::class)->getNode()->addTag($children[1]);
        AbstractNodeStory::expect($articles[2] ?? null, NSArticle::class)->getNode()->addTag($children[3]);

        $manager->flush();
    }

    private function createTag(string $name, Translation $translation, ?Tag $parent, int $position): Tag
    {
        $tag = (new Tag())
            ->setTagName($name)
            ->setParent($parent)
            ->setVisible(true)
            ->setColor(self::CHILDREN_COLOR);
        $tag->setPosition($position);
        $this->manager->persist($tag);
        $this->manager->persist((new TagTranslation($tag, $translation))->setName($name));

        return $tag;
    }
}
