<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;

/**
 * Changing a user email must warn the previous address owner.
 */
final class UserEmailChangeNotificationTest extends KernelTestCase
{
    use MailerAssertionsTrait;

    public function testEmailChangeNotifiesPreviousAddress(): void
    {
        $user = $this->createUser();
        $oldEmail = (string) $user->getEmail();
        $newEmail = 'changed_'.uniqid().'@example.test';
        $user->setEmail($newEmail);
        $this->em()->flush();

        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertNotNull($email);
        self::assertEmailAddressContains($email, 'To', $oldEmail);
        self::assertEmailNotHasHeader($email, 'Cc');
        self::assertEmailTextBodyContains($email, (string) $user->getUsername());
        self::assertEmailHtmlBodyContains($email, (string) $user->getUsername());
        self::assertEmailTextBodyNotContains($email, $newEmail);
        self::assertEmailHtmlBodyNotContains($email, $newEmail);
    }

    public function testEmailAndUsernameChangedTogetherDoNotLeakNewAddress(): void
    {
        // Signup accounts use their email as username: both may change in one save.
        $user = $this->createUser();
        $oldEmail = (string) $user->getEmail();
        $user->setUsername($oldEmail);
        $this->em()->flush();
        $newEmail = 'changed_'.uniqid().'@example.test';
        $user->setEmail($newEmail);
        $user->setUsername($newEmail);
        $this->em()->flush();

        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertNotNull($email);
        self::assertEmailAddressContains($email, 'To', $oldEmail);
        self::assertEmailTextBodyNotContains($email, $newEmail);
        self::assertEmailHtmlBodyNotContains($email, $newEmail);
    }

    public function testUnchangedEmailIsNotNotified(): void
    {
        $user = $this->createUser();
        $user->setEmail($user->getEmail());
        $user->setFirstName('Changed');
        $this->em()->flush();

        self::assertEmailCount(0);
    }

    public function testUserCreationIsNotNotified(): void
    {
        $this->createUser();

        self::assertEmailCount(0);
    }

    private function createUser(): User
    {
        $suffix = uniqid();
        $user = new User();
        $user->setUsername('emailchange_'.$suffix);
        $user->setEmail('emailchange_'.$suffix.'@example.test');
        $user->setPlainPassword('Password123!');
        $user->setEnabled(true);

        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    private function em(): EntityManagerInterface
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }
}
