<?php

declare(strict_types=1);

namespace RZ\Roadiz\UserBundle\Tests\Notifier;

use PHPUnit\Framework\TestCase;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Message\UserPasswordResetLinkNotifyMessage;
use RZ\Roadiz\UserBundle\Notifier\PasswordResetLinkNotifier;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;

final class PasswordResetLinkNotifierTest extends TestCase
{
    public function testMissingRouteIsNeverMailedAsALink(): void
    {
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');

        $this->expectException(RouteNotFoundException::class);
        $this->expectExceptionMessage('USER_PASSWORD_RESET_URL');
        $this->notify($bus, 'loginResetPage');
    }

    public function testAbsoluteUrlGetsTheToken(): void
    {
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')->willReturnCallback(function (UserPasswordResetLinkNotifyMessage $message): Envelope {
            self::assertSame('https://front.test/reset?token=secret&_locale=fr', $message->getResetLink());

            return new Envelope($message);
        });

        $this->notify($bus, 'https://front.test/reset');
    }

    private function notify(MessageBusInterface $bus, string $url): void
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(1);
        $user->method('getConfirmationToken')->willReturn('secret');

        (new PasswordResetLinkNotifier($bus, new UrlGenerator(new RouteCollection(), new RequestContext()), $url))
            ->notify($user, 'fr', 'subject', 'html', 'text');
    }
}
