<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\AbstractField;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use RZ\Roadiz\CoreBundle\Entity\CustomFormFieldAttribute;
use RZ\Roadiz\CoreBundle\Entity\Role;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Exporting custom form answers from the back-office requires the custom forms role.
 */
final class CustomFormExportAccessTest extends WebTestCase
{
    /**
     * @var array<class-string, list<int>>
     */
    private array $existingIds = [];

    protected function setUp(): void
    {
        self::bootKernel();
        foreach ([User::class, CustomForm::class, Role::class] as $class) {
            $this->existingIds[$class] = $this->ids($class);
        }
        self::ensureKernelShutdown();
    }

    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        // Users first (they own the user/role link), then custom forms, then roles created on the fly.
        foreach ([User::class, CustomForm::class, Role::class] as $class) {
            foreach (array_diff($this->ids($class), $this->existingIds[$class]) as $id) {
                $entity = $em->find($class, $id);
                if (null !== $entity) {
                    $em->remove($entity);
                }
            }
            $em->flush();
        }
        parent::tearDown();
    }

    public function testExportIsDeniedWithoutCustomFormsRole(): void
    {
        $client = self::createClient();
        $client->loginUser($this->createUser(['ROLE_BACKEND_USER']), 'main');

        $client->request('GET', '/rz-admin/custom-forms/export/'.$this->createCustomForm()->getId());

        self::assertResponseStatusCodeSame(403);
    }

    public function testExportIsAllowedWithCustomFormsRole(): void
    {
        $client = self::createClient();
        $client->loginUser($this->createUser(['ROLE_BACKEND_USER', 'ROLE_ACCESS_CUSTOMFORMS']), 'main');

        $client->request('GET', '/rz-admin/custom-forms/export/'.$this->createCustomForm()->getId());

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'text/csv; charset=UTF-8');
    }

    /**
     * An empty date is shown and exported empty, not as the current date.
     */
    public function testEmptyDatesStayEmpty(): void
    {
        $client = self::createClient();
        $customForm = $this->createCustomForm();
        $answer = (new CustomFormAnswer())->setCustomForm($customForm)->setIp('127.0.0.1')->setSubmittedAt(new \DateTime());
        $this->em()->persist($answer);
        foreach (['Birth' => AbstractField::DATE_T, 'Meeting' => AbstractField::DATETIME_T] as $label => $type) {
            $field = (new CustomFormField())->setLabel($label)->setType($type);
            $field->setName(strtolower($label));
            $field->setCustomForm($customForm);
            $customForm->addField($field);
            $this->em()->persist($field);
            $attribute = (new CustomFormFieldAttribute())->setCustomFormAnswer($answer)->setCustomFormField($field)->setValue('');
            $answer->addAnswerField($attribute);
            $this->em()->persist($attribute);
            self::assertSame('', $attribute->getValue());
        }
        $this->em()->flush();
        [$customFormId, $answerId] = [$customForm->getId(), $answer->getId()];
        $client->loginUser($this->createUser(['ROLE_BACKEND_USER', 'ROLE_ACCESS_CUSTOMFORMS']), 'main');

        $crawler = $client->request('GET', '/rz-admin/custom-form-answers/fields/'.$answerId);
        self::assertResponseIsSuccessful();
        foreach (['Birth', 'Meeting'] as $label) {
            self::assertSame('', $crawler->filterXPath(sprintf('//tr[td[1][normalize-space()="%s"]]/td[2]', $label))->text());
        }

        $client->request('GET', '/rz-admin/custom-forms/export/'.$customFormId);
        self::assertResponseIsSuccessful();
        self::assertMatchesRegularExpression('/([;,])\\1$/', rtrim((string) $client->getInternalResponse()->getContent()), 'Both dates are the last columns.');
    }

    private function createCustomForm(): CustomForm
    {
        $customForm = new CustomForm();
        $customForm->setName('export-access-'.uniqid());
        $this->em()->persist($customForm);
        $this->em()->flush();

        return $customForm;
    }

    /**
     * @param array<string> $roles
     */
    private function createUser(array $roles): User
    {
        $user = new User();
        $user->setUsername('cf-export-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        foreach ($roles as $role) {
            $user->addRoleEntity($this->em()->getRepository(Role::class)->findOneByName($role));
        }
        $user->setEnabled(true);
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    /**
     * @param class-string $class
     *
     * @return list<int>
     */
    private function ids(string $class): array
    {
        return array_map('intval', $this->em()->createQueryBuilder()
            ->select('e.id')->from($class, 'e')
            ->getQuery()->getSingleColumnResult());
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
