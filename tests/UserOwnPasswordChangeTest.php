<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\User\UserInput;
use RZ\Roadiz\RozierBundle\Form\UserType;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Changing your own password must require your current one (asked by the form, checked by UserManager, see
 * UserManagerEditTest), and any password change must notify the account owner by email.
 */
final class UserOwnPasswordChangeTest extends KernelTestCase
{
    use MailerAssertionsTrait;

    private const string NEW_PASSWORD = 'NewPassword123!';

    public function testOwnPasswordChangeAsksCurrentPassword(): void
    {
        $user = $this->createUser();
        $this->login($user);

        self::assertTrue($this->createForm($user)->has('currentPassword'));
    }

    public function testOtherUserPasswordChangeDoesNotAskCurrentPassword(): void
    {
        $this->login($this->createUser());

        self::assertFalse($this->createForm($this->createUser())->has('currentPassword'));
    }

    public function testPasswordChangeNotifiesUser(): void
    {
        $user = $this->createUser();
        $user->setPlainPassword(self::NEW_PASSWORD);
        $this->em()->flush();

        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertNotNull($email);
        self::assertEmailAddressContains($email, 'To', (string) $user->getEmail());
    }

    /**
     * Whether a given password equals the stored one is never observable.
     */
    public function testSamePasswordIsAChangeLikeAnyOther(): void
    {
        $user = $this->createUser();
        $hash = $user->getPassword();
        $user->setPlainPassword('OldPassword123!');
        $this->em()->flush();
        $this->em()->refresh($user);

        self::assertNotSame($hash, $user->getPassword());
        self::assertTrue(password_verify('OldPassword123!', $user->getPassword()));
        self::assertEmailCount(1);
    }

    private function createUser(): User
    {
        $suffix = uniqid();
        $user = new User();
        $user->setUsername('ownpassword_'.$suffix);
        $user->setEmail('ownpassword_'.$suffix.'@example.test');
        $user->setPlainPassword('OldPassword123!');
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

    private function login(User $user): void
    {
        $tokenStorage = self::getContainer()->get(TokenStorageInterface::class);
        self::assertInstanceOf(TokenStorageInterface::class, $tokenStorage);
        $tokenStorage->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }

    private function createForm(User $user): FormInterface
    {
        $formFactory = self::getContainer()->get(FormFactoryInterface::class);
        self::assertInstanceOf(FormFactoryInterface::class, $formFactory);

        return $formFactory->create(UserType::class, UserInput::fromUser($user), ['csrf_protection' => false, 'user' => $user]);
    }
}
