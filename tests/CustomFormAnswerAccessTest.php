<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Helper\DoctrineTrait;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use RZ\Roadiz\CoreBundle\Entity\CustomFormFieldAttribute;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Back-office custom form answer pages (list, detail, export and deletion) grant and deny access
 * from the custom forms roles: each page keeps the exact roles it required before going through
 * CustomFormAnswerVoter.
 */
final class CustomFormAnswerAccessTest extends WebTestCase
{
    use DoctrineTrait;

    private const string CUSTOMFORMS = 'ROLE_ACCESS_CUSTOMFORMS';
    private const string DELETE = 'ROLE_ACCESS_CUSTOMFORMS_DELETE';

    private const array ROLE_SETS = [
        'backend user only' => [],
        'custom forms' => [self::CUSTOMFORMS],
        'custom forms delete' => [self::DELETE],
        'custom forms + delete' => [self::CUSTOMFORMS, self::DELETE],
        'superadmin' => ['ROLE_SUPERADMIN'],
    ];

    private KernelBrowser $client;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        // Answers are deleted in cascade with their custom form.
        foreach (array_reverse($this->created) as [$class, $id]) {
            $entity = $em->find($class, $id);
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function pageProvider(): iterable
    {
        yield 'answer list' => ['/rz-admin/custom-form-answers/{form}', self::CUSTOMFORMS];
        yield 'answer detail' => ['/rz-admin/custom-form-answers/fields/{answer}', self::CUSTOMFORMS];
        yield 'answer delete' => ['/rz-admin/custom-form-answers/delete/{answer}', self::DELETE];
    }

    /**
     * @dataProvider pageProvider
     */
    public function testPageIsGrantedFromRequiredRoleOnly(string $page, string $role): void
    {
        $answer = $this->createAnswer($this->createCustomForm());
        $url = strtr($page, [
            '{form}' => (string) $answer->getCustomForm()->getId(),
            '{answer}' => (string) $answer->getId(),
        ]);

        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $this->client->request('GET', $url);

            self::assertSame(
                $this->isGranted($roles, $role) ? 200 : 403,
                $this->client->getResponse()->getStatusCode(),
                $label
            );
        }
    }

    public function testExportIsGrantedFromCustomFormsRoleOnly(): void
    {
        $answer = $this->createAnswer($this->createCustomForm());
        $url = '/rz-admin/custom-forms/export/'.$answer->getCustomForm()->getId();

        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $this->client->request('GET', $url);

            if (!$this->isGranted($roles, self::CUSTOMFORMS)) {
                self::assertResponseStatusCodeSame(403, $label);
                continue;
            }
            self::assertResponseIsSuccessful($label);
            self::assertResponseHeaderSame('Content-Type', 'text/csv; charset=UTF-8', $label);
            self::assertStringContainsString($answer->getIp(), (string) $this->client->getInternalResponse()->getContent(), $label);
        }
    }

    /**
     * An empty date is shown and exported empty, not as the current date.
     */
    public function testEmptyDatesStayEmpty(): void
    {
        $customForm = $this->createCustomForm();
        $answer = $this->createAnswer($customForm);
        $customForm = $answer->getCustomForm();
        foreach (['Birth' => FieldType::DATE_T, 'Meeting' => FieldType::DATETIME_T] as $label => $type) {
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
        $this->client->loginUser($this->createUser([self::CUSTOMFORMS]), 'main');

        $crawler = $this->client->request('GET', '/rz-admin/custom-form-answers/fields/'.$answer->getId());
        self::assertResponseIsSuccessful();
        foreach (['Birth', 'Meeting'] as $label) {
            self::assertSame('', $crawler->filterXPath(sprintf('//tr[td[1][normalize-space()="%s"]]/td[2]', $label))->text());
        }

        $this->client->request('GET', '/rz-admin/custom-forms/export/'.$customForm->getId());
        self::assertResponseIsSuccessful();
        self::assertStringEndsWith(';;', rtrim((string) $this->client->getInternalResponse()->getContent()), 'Both dates are the last columns.');
    }

    public function testExportOfUnknownCustomFormChecksRoleFirst(): void
    {
        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $this->client->request('GET', '/rz-admin/custom-forms/export/999999999');

            self::assertResponseStatusCodeSame($this->isGranted($roles, self::CUSTOMFORMS) ? 404 : 403, $label);
        }
    }

    public function testDetailOfUnknownAnswerChecksRoleFirst(): void
    {
        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $this->client->request('GET', '/rz-admin/custom-form-answers/fields/999999999');

            self::assertResponseStatusCodeSame($this->isGranted($roles, self::CUSTOMFORMS) ? 404 : 403, $label);
        }
    }

    public function testDeleteIsGrantedFromDeleteRoleOnly(): void
    {
        foreach (self::ROLE_SETS as $label => $roles) {
            $answer = $this->createAnswer($this->createCustomForm());
            $answerId = (int) $answer->getId();
            $url = '/rz-admin/custom-form-answers/delete/'.$answerId;
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', $url);

            if (!$this->isGranted($roles, self::DELETE)) {
                self::assertResponseStatusCodeSame(403, $label);
                $this->client->request('POST', $url, ['form' => ['customFormAnswerId' => $answerId]]);
                self::assertResponseStatusCodeSame(403, $label);
                self::assertNotNull($this->findAnswer($answerId), $label);
                continue;
            }
            $this->client->submit($crawler->filter('form[name="form"]')->form());

            self::assertResponseRedirects('/rz-admin/custom-form-answers/'.$answer->getCustomForm()->getId(), 302, $label);
            self::assertNull($this->findAnswer($answerId), $label);
        }
    }

    public function testDeleteOfUnknownAnswerIsDeniedWithoutDeleteRole(): void
    {
        foreach (self::ROLE_SETS as $label => $roles) {
            if ($this->isGranted($roles, self::DELETE)) {
                continue;
            }
            $this->client->loginUser($this->createUser($roles), 'main');
            $this->client->request('GET', '/rz-admin/custom-form-answers/delete/999999999');

            self::assertResponseStatusCodeSame(403, $label);
        }
    }

    /**
     * @param list<string> $roles
     */
    private function isGranted(array $roles, string $role): bool
    {
        return \in_array('ROLE_SUPERADMIN', $roles, true) || \in_array($role, $roles, true);
    }

    private function findAnswer(int $id): ?CustomFormAnswer
    {
        $this->em()->clear();

        return $this->em()->find(CustomFormAnswer::class, $id);
    }

    private function createCustomForm(): CustomForm
    {
        $customForm = new CustomForm();
        $customForm->setDisplayName('cfa-access-'.uniqid());
        $this->em()->persist($customForm);
        $this->em()->flush();
        $this->created[] = [CustomForm::class, (int) $customForm->getId()];

        return $customForm;
    }

    private function createAnswer(CustomForm $customForm): CustomFormAnswer
    {
        $answer = new CustomFormAnswer();
        $answer->setCustomForm($this->em()->find(CustomForm::class, $customForm->getId()) ?? $customForm);
        $answer->setIp('192.0.2.'.random_int(1, 254));
        $answer->setSubmittedAt(new \DateTime());
        $this->em()->persist($answer);
        $this->em()->flush();

        return $answer;
    }

    /**
     * @param list<string> $roles
     */
    private function createUser(array $roles): User
    {
        $this->em()->clear();
        $user = new User();
        $user->setUsername('cfa-access-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_BACKEND_USER', ...$roles]);
        $user->setEnabled(true);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = [User::class, (int) $user->getId()];

        return $user;
    }
}
