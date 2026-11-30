<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\Core\AbstractEntities\AbstractField;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use RZ\Roadiz\CoreBundle\Entity\CustomFormFieldAttribute;
use RZ\Roadiz\CoreBundle\Entity\Role;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Back-office CSV exports escape cells that a spreadsheet would read as formulas.
 */
final class CsvExportFormulaEscapingTest extends WebTestCase
{
    /** @var list<array{class-string, int}> */
    private array $created = [];

    protected function tearDown(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        // Reverse order: users first, then children before parents.
        foreach (array_reverse($this->created) as [$class, $id]) {
            $entity = $em->find($class, $id);
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }

        parent::tearDown();
    }

    public function testCustomFormExportEscapesFormulas(): void
    {
        $client = self::createClient();
        $customForm = $this->createCustomFormWithAnswer('=1+2');
        $client->loginUser($this->createUser(['ROLE_BACKEND_USER', 'ROLE_ACCESS_CUSTOMFORMS']), 'main');

        $client->request('GET', '/rz-admin/custom-forms/export/' . $customForm->getId());

        self::assertResponseIsSuccessful();
        $content = (string) $client->getInternalResponse()->getContent();
        self::assertStringContainsString("'=1+2", $content);
    }

    private function createCustomFormWithAnswer(string $value): CustomForm
    {
        $customForm = new CustomForm();
        $customForm->setName('csv-formula-' . uniqid());
        $this->em()->persist($customForm);

        $field = new CustomFormField();
        $field->setCustomForm($customForm);
        $field->setName('name');
        $field->setLabel('Name');
        $field->setType(AbstractField::STRING_T);
        $customForm->addField($field);
        $this->em()->persist($field);

        $answer = new CustomFormAnswer();
        $answer->setCustomForm($customForm);
        $answer->setIp('127.0.0.1');
        $answer->setSubmittedAt(new \DateTime());
        $this->em()->persist($answer);

        $attribute = new CustomFormFieldAttribute();
        $attribute->setCustomFormAnswer($answer);
        $attribute->setCustomFormField($field);
        $attribute->setValue($value);
        $answer->addAnswerField($attribute);
        $this->em()->persist($attribute);
        $this->em()->flush();
        $this->created[] = [CustomForm::class, (int) $customForm->getId()];

        return $customForm;
    }

    /**
     * @param array<string> $roles
     */
    private function createUser(array $roles): User
    {
        $user = new User();
        $user->setUsername('csv-export-' . uniqid() . '@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        foreach ($roles as $role) {
            $user->addRoleEntity($this->em()->getRepository(Role::class)->findOneByName($role));
        }
        $user->setEnabled(true);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = [User::class, (int) $user->getId()];

        return $user;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
