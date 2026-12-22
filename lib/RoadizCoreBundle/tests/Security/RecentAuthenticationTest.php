<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Security;

use PHPUnit\Framework\TestCase;
use RZ\Roadiz\CoreBundle\Security\RecentAuthentication;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Bundle\SecurityBundle\Security\FirewallConfig;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Authenticator\RememberMeAuthenticator;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

final class RecentAuthenticationTest extends TestCase
{
    private function recentAuthentication(bool $stateless = false): RecentAuthentication
    {
        $security = $this->createStub(Security::class);
        $security->method('getFirewallConfig')->willReturn(new FirewallConfig('main', 'user_checker', stateless: $stateless));

        return new RecentAuthentication($security);
    }

    private function login(AuthenticatorInterface $authenticator, bool $stateless = false): Request
    {
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));
        $user = new InMemoryUser('user', null);
        $this->recentAuthentication($stateless)(new LoginSuccessEvent(
            $authenticator,
            new SelfValidatingPassport(new UserBadge('user', fn () => $user)),
            new UsernamePasswordToken($user, 'main'),
            $request,
            null,
            'main',
        ));

        return $request;
    }

    public function testInteractiveLoginIsRecorded(): void
    {
        $request = $this->login($this->createStub(AuthenticatorInterface::class));

        self::assertEqualsWithDelta(time(), $request->getSession()->get(RecentAuthentication::SESSION_KEY), 2);
        self::assertTrue($this->recentAuthentication()->isRecent($request, 60));
    }

    public function testRememberMeAndStatelessLoginsAreNotRecorded(): void
    {
        $rememberMe = $this->login($this->createStub(RememberMeAuthenticator::class));
        $stateless = $this->login($this->createStub(AuthenticatorInterface::class), true);

        foreach ([$rememberMe, $stateless] as $request) {
            self::assertFalse($request->getSession()->has(RecentAuthentication::SESSION_KEY));
            self::assertFalse($this->recentAuthentication()->isRecent($request, 60));
        }
    }

    public function testAge(): void
    {
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));
        $recent = $this->recentAuthentication();

        $request->getSession()->set(RecentAuthentication::SESSION_KEY, time() - 60);
        self::assertTrue($recent->isRecent($request, 61));
        self::assertFalse($recent->isRecent($request, 60));
        $request->getSession()->set(RecentAuthentication::SESSION_KEY, time() + 60);
        self::assertFalse($recent->isRecent($request, 3600));
        $request->getSession()->set(RecentAuthentication::SESSION_KEY, (string) time());
        self::assertFalse($recent->isRecent($request, 3600));
        self::assertFalse($recent->isRecent(new Request(), 3600));

        $request->getSession()->set(RecentAuthentication::SESSION_KEY, time());
        self::assertTrue($recent->isRecent($request, 60));
        self::assertFalse($this->recentAuthentication(stateless: true)->isRecent($request, 60));
    }
}
