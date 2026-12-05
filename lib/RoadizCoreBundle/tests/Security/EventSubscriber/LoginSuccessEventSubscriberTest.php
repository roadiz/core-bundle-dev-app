<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Security\EventSubscriber;

use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Security\EventSubscriber\LoginSuccessEventSubscriber;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Http\AccessToken\AccessTokenExtractorInterface;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\AccessTokenAuthenticator;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Stateless token authentications (each request) are not logged: with the dev Doctrine log
 * handler, every access token request would write a log row.
 */
final class LoginSuccessEventSubscriberTest extends TestCase
{
    private function dispatch(AuthenticatorInterface $authenticator, int $expectedLogs): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::exactly($expectedLogs))->method('info');
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);
        $user = new InMemoryUser('test', null);

        (new LoginSuccessEventSubscriber($logger, $translator))->onLoginSuccess(new LoginSuccessEvent(
            $authenticator,
            new SelfValidatingPassport(new UserBadge('test', fn () => $user)),
            new PostAuthenticationToken($user, 'api_admin', []),
            new Request(),
            null,
            'api_admin',
        ));
    }

    public function testAccessTokenAuthenticationIsNotLogged(): void
    {
        $this->dispatch(new AccessTokenAuthenticator(
            $this->createStub(AccessTokenHandlerInterface::class),
            $this->createStub(AccessTokenExtractorInterface::class),
        ), 0);
    }

    public function testInteractiveAuthenticationIsLogged(): void
    {
        $this->dispatch($this->createStub(AuthenticatorInterface::class), 1);
    }
}
