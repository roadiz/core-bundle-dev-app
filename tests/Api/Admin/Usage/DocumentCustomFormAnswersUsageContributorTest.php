<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin\Usage;

use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use RZ\Roadiz\ApiBundle\Admin\Usage\AdminUsageContributorInterface;
use RZ\Roadiz\ApiBundle\Admin\Usage\DocumentCustomFormAnswersUsageContributor;
use RZ\Roadiz\ApiBundle\Tests\Admin\Usage\AdminUsageContributorTestCase;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use RZ\Roadiz\CoreBundle\Entity\CustomFormFieldAttribute;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Enum\FieldType;

/**
 * Custom form answers a document is linked to: CustomFormAnswerVoter::READ (ROLE_ACCESS_CUSTOMFORMS).
 */
final class DocumentCustomFormAnswersUsageContributorTest extends AdminUsageContributorTestCase
{
    use PersonaClientTrait;
    use UsageFixturesTrait;

    #[\Override]
    protected function getContributor(): AdminUsageContributorInterface
    {
        return static::getContainer()->get(DocumentCustomFormAnswersUsageContributor::class);
    }

    #[\Override]
    protected function createSubject(): Document
    {
        $em = $this->getEntityManager();
        // A public document: not an attachment for DocumentVoter, still used by the answers.
        $document = $this->createDocument('answers.pdf');
        $customForm = (new CustomForm())->setDisplayName('Usage answers '.uniqid());
        $em->persist($customForm);
        $field = new CustomFormField();
        $field->setCustomForm($customForm);
        $field->setName('file');
        $field->setLabel('File');
        $field->setType(FieldType::DOCUMENTS_T);
        $customForm->addField($field);
        $em->persist($field);
        foreach ([1, 2] as $ignored) {
            $answer = new CustomFormAnswer();
            $answer->setCustomForm($customForm);
            $answer->setIp('127.0.0.1');
            $answer->setSubmittedAt(new \DateTime());
            $em->persist($answer);
            $attribute = new CustomFormFieldAttribute();
            $attribute->setCustomFormAnswer($answer);
            $attribute->setCustomFormField($field);
            $attribute->getDocuments()->add($document);
            $em->persist($attribute);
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
