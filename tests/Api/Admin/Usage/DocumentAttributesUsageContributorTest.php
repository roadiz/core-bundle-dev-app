<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin\Usage;

use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use RZ\Roadiz\ApiBundle\Admin\Usage\AdminUsageContributorInterface;
use RZ\Roadiz\ApiBundle\Admin\Usage\DocumentAttributesUsageContributor;
use RZ\Roadiz\ApiBundle\Tests\Admin\Usage\AdminUsageContributorTestCase;
use RZ\Roadiz\CoreBundle\Entity\Attribute;
use RZ\Roadiz\CoreBundle\Entity\AttributeDocuments;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\User;

/**
 * Attributes holding a document: ROLE_ACCESS_ATTRIBUTES (`editor` has not).
 */
final class DocumentAttributesUsageContributorTest extends AdminUsageContributorTestCase
{
    use PersonaClientTrait;
    use UsageFixturesTrait;

    #[\Override]
    protected function getContributor(): AdminUsageContributorInterface
    {
        return static::getContainer()->get(DocumentAttributesUsageContributor::class);
    }

    #[\Override]
    protected function createSubject(): Document
    {
        $em = $this->getEntityManager();
        $document = $this->createDocument('attributes.pdf');
        foreach (['usage_a', 'usage_b'] as $code) {
            $attribute = (new Attribute())->setCode($code.uniqid());
            $em->persist($attribute);
            $em->persist((new AttributeDocuments($attribute, $document))->setPosition(1));
        }

        return $document;
    }

    #[\Override]
    protected function getUnprivilegedUser(): User
    {
        return self::persona(Persona::EDITOR);
    }

    #[\Override]
    protected function getPrivilegedUser(): User
    {
        return self::persona(Persona::ADMIN);
    }
}
