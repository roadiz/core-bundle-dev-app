<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\RozierBundle\Security\RozierAuthenticator;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * A local user logged in through OpenID (`requires_local_user`) gets its last login recorded,
 * like a user logged in with a password.
 */
final class OpenIdLastLoginTest extends KernelTestCase
{
    public function testOpenIdLoginRecordsLastLogin(): void
    {
        $user = $this->createUser();
        /** @var AuthenticatorInterface $authenticator */
        $authenticator = self::getContainer()->get('roadiz_rozier.open_id.authenticator');

        $this->dispatchLoginSuccess($authenticator, $user);

        self::assertNotNull($this->reloadedLastLogin($user));
    }

    public function testOtherAuthenticatorsAreIgnored(): void
    {
        // RozierAuthenticator records the last login itself, in onAuthenticationSuccess().
        $user = $this->createUser();
        $authenticator = self::getContainer()->get(RozierAuthenticator::class);

        $this->dispatchLoginSuccess($authenticator, $user);

        self::assertNull($this->reloadedLastLogin($user));
    }

    private function dispatchLoginSuccess(AuthenticatorInterface $authenticator, User $user): void
    {
        $passport = new SelfValidatingPassport(new UserBadge($user->getUserIdentifier(), fn () => $user));
        self::getContainer()->get(EventDispatcherInterface::class)->dispatch(new LoginSuccessEvent(
            $authenticator,
            $passport,
            new UsernamePasswordToken($user, 'main', $user->getRoles()),
            new Request(),
            null,
            'main',
        ));
    }

    private function reloadedLastLogin(User $user): ?\DateTime
    {
        $this->em()->clear();

        return $this->em()->find(User::class, $user->getId())?->getLastLogin();
    }

    private function createUser(): User
    {
        $user = new User();
        $user->setUsername('openid-' . uniqid() . '@test.test');
        $user->setEmail($user->getUsername());
        $user->setPlainPassword('Some-Very-Strong-Password-42!');
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
