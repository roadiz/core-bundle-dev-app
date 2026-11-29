<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Exporting custom form answers from the back-office requires the custom forms role.
 */
final class CustomFormExportAccessTest extends WebTestCase
{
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
        $user->setUserRoles($roles);
        $user->setEnabled(true);
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
