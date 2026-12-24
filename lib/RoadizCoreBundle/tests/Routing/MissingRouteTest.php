<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Routing;

use Doctrine\Persistence\ManagerRegistry;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Event\User\UserPasswordChangedEvent;
use RZ\Roadiz\CoreBundle\EventSubscriber\UserPasswordChangedNotificationSubscriber;
use RZ\Roadiz\CoreBundle\Notifier\ResetPasswordNotification;
use RZ\Roadiz\CoreBundle\Routing\LinkTarget;
use RZ\Roadiz\CoreBundle\Security\Authentication\BackofficeAuthenticationSuccessHandler;
use RZ\Roadiz\CoreBundle\Security\LoginLink\LoginLinkSenderInterface;
use RZ\Roadiz\CoreBundle\Security\User\UserViewer;
use Symfony\Bridge\Twig\Mime\NotificationEmail;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\NotifierInterface;
use Symfony\Component\Notifier\Recipient\Recipient;
use Symfony\Component\Notifier\Recipient\RecipientInterface;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Translation\IdentityTranslator;

/**
 * Core links to pages of optional bundles: their routes may not exist.
 */
final class MissingRouteTest extends TestCase
{
    /** @var list<Notification> */
    private array $sent = [];
    private TestHandler $logs;

    protected function setUp(): void
    {
        $this->sent = [];
        $this->logs = new TestHandler();
    }

    public function testTargetIsARouteOrAnAbsoluteUrl(): void
    {
        $urlGenerator = $this->urlGenerator('reset', '/reset');

        self::assertSame('http://localhost/reset?token=abc', LinkTarget::resolve($urlGenerator, 'reset', ['token' => 'abc']));
        self::assertSame('/reset', LinkTarget::resolve($urlGenerator, 'reset', [], UrlGeneratorInterface::ABSOLUTE_PATH));
        self::assertSame('https://front.test/reset?token=a%26b', LinkTarget::resolve($urlGenerator, 'https://front.test/reset', ['token' => 'a&b']));
        self::assertSame('https://front.test/?p=1&token=abc', LinkTarget::resolve($urlGenerator, 'https://front.test/?p=1', ['token' => 'abc']));
        self::assertSame('https://front.test/reset', LinkTarget::resolve($urlGenerator, 'https://front.test/reset'));
        foreach (['missing', '/relative', 'javascript:alert(1)', '', null] as $target) {
            self::assertNull(LinkTarget::resolve($urlGenerator, $target));
        }
    }

    public function testPasswordChangedEmailIsSentWithoutLink(): void
    {
        $this->passwordChangedSubscriber('loginRequestPage')->onUserPasswordChanged(new UserPasswordChangedEvent($this->user()));

        self::assertNull($this->sentEmail()->getContext()['resetLink']);
        self::assertNull($this->sentEmail()->getContext()['action_url']);
        self::assertTrue($this->logs->hasWarningThatContains('roadiz_core.passwordRequestUrl'));
    }

    public function testPasswordChangedEmailLinksTheConfiguredUrl(): void
    {
        $this->passwordChangedSubscriber('https://front.test/forgot')->onUserPasswordChanged(new UserPasswordChangedEvent($this->user()));

        self::assertSame('https://front.test/forgot', $this->sentEmail()->getContext()['resetLink']);
        self::assertSame([], $this->logs->getRecords());
    }

    public function testResetEmailIsNotSentWithoutLink(): void
    {
        self::assertFalse($this->userViewer('loginResetPage')->sendPasswordResetLink($this->user()));

        self::assertSame([], $this->sent);
        self::assertTrue($this->logs->hasErrorThatContains('roadiz_core.passwordResetUrl'));

        $this->expectException(RouteNotFoundException::class);
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(1);
        $this->userViewer('loginResetPage')->sendPasswordResetLinkAsync($user);
    }

    public function testResetEmailLinksTheConfiguredUrl(): void
    {
        self::assertTrue($this->userViewer('https://front.test/reset')->sendPasswordResetLink($this->user()));

        self::assertSame('https://front.test/reset?token=secret', $this->sentEmail()->getContext()['resetLink']);
    }

    public function testLoginLinkSuccessFallsBackToTheSiteRoot(): void
    {
        $request = Request::create('/rz-admin/login_link_check?_target_path=https://evil.test');
        $token = new UsernamePasswordToken(new InMemoryUser('user', null), 'main');
        foreach ([
            [$this->urlGenerator(), 'adminHomePage', '/'],
            [$this->urlGenerator('adminHomePage', '/rz-admin'), 'adminHomePage', '/rz-admin'],
            [$this->urlGenerator(), 'https://admin.test/', 'https://admin.test/'],
        ] as [$urlGenerator, $home, $expected]) {
            $handler = new BackofficeAuthenticationSuccessHandler($urlGenerator, $this->createStub(ManagerRegistry::class), $home);
            $response = $handler->onAuthenticationSuccess($request, $token);
            self::assertInstanceOf(RedirectResponse::class, $response);
            self::assertSame($expected, $response->getTargetUrl());
        }
    }

    private function urlGenerator(?string $name = null, string $path = '/'): UrlGeneratorInterface
    {
        $routes = new RouteCollection();
        if (null !== $name) {
            $routes->add($name, new Route($path));
        }

        return new UrlGenerator($routes, new RequestContext());
    }

    private function user(): User
    {
        $user = new User();
        $user->setUsername('user');
        $user->setEmail('user@example.test');
        $user->setConfirmationToken('secret');

        return $user;
    }

    private function passwordChangedSubscriber(string $url): UserPasswordChangedNotificationSubscriber
    {
        return new UserPasswordChangedNotificationSubscriber(
            $this->notifier(),
            $this->urlGenerator(),
            new IdentityTranslator(),
            new Logger('test', [$this->logs]),
            passwordRequestUrl: $url,
        );
    }

    private function userViewer(string $url): UserViewer
    {
        return new UserViewer(
            $this->notifier(),
            $this->urlGenerator(),
            new IdentityTranslator(),
            new Logger('test', [$this->logs]),
            $this->createStub(LoginLinkSenderInterface::class),
            $this->createStub(MessageBusInterface::class),
            $url,
        );
    }

    private function notifier(): NotifierInterface
    {
        $notifier = $this->createStub(NotifierInterface::class);
        $notifier->method('send')->willReturnCallback(function (Notification $notification, RecipientInterface ...$recipients): void {
            $this->sent[] = $notification;
        });

        return $notifier;
    }

    private function sentEmail(): NotificationEmail
    {
        self::assertCount(1, $this->sent);
        self::assertInstanceOf(ResetPasswordNotification::class, $this->sent[0]);
        $email = $this->sent[0]->asEmailMessage(new Recipient('user@example.test'))->getMessage();
        self::assertInstanceOf(NotificationEmail::class, $email);

        return $email;
    }
}
