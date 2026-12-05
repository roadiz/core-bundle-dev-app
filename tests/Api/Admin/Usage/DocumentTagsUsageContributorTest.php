<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin\Usage;

use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use RZ\Roadiz\ApiBundle\Admin\Usage\AdminUsageContributorInterface;
use RZ\Roadiz\ApiBundle\Admin\Usage\DocumentTagsUsageContributor;
use RZ\Roadiz\ApiBundle\Tests\Admin\Usage\AdminUsageContributorTestCase;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\TagTranslation;
use RZ\Roadiz\CoreBundle\Entity\TagTranslationDocuments;
use RZ\Roadiz\CoreBundle\Entity\User;

/**
 * Tags whose translations hold a document: TagVoter::READ (ROLE_ACCESS_TAGS).
 */
final class DocumentTagsUsageContributorTest extends AdminUsageContributorTestCase
{
    use PersonaClientTrait;
    use UsageFixturesTrait;

    #[\Override]
    protected function getContributor(): AdminUsageContributorInterface
    {
        return static::getContainer()->get(DocumentTagsUsageContributor::class);
    }

    #[\Override]
    protected function createSubject(): Document
    {
        $em = $this->getEntityManager();
        $document = $this->createDocument('tags.pdf');
        foreach (['backend', 'frontend'] as $tagName) {
            $tagTranslation = $em->getRepository(TagTranslation::class)->findOneBy([
                'tag' => $em->getRepository(Tag::class)->findOneBy(['tagName' => $tagName]),
                'translation' => $this->defaultTranslation(),
            ]);
            self::assertInstanceOf(TagTranslation::class, $tagTranslation);
            $em->persist((new TagTranslationDocuments($tagTranslation, $document))->setPosition(99));
        }

        return $document;
    }

    #[\Override]
    protected function getUnprivilegedUser(): User
    {
        return self::persona(Persona::BACKEND_MINIMAL);
    }

    #[\Override]
    protected function getPrivilegedUser(): User
    {
        return self::persona(Persona::EDITOR);
    }
}
