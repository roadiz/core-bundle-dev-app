<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Security;

use PHPUnit\Framework\MockObject\Rule\InvocationOrder;
use PHPUnit\Framework\TestCase;
use RZ\Roadiz\ApiBundle\Security\CliLoginFailureHandler;
use RZ\Roadiz\ApiBundle\Security\CliTokenSuccessHandler;
use RZ\Roadiz\CoreBundle\Security\Exception\UserLockedException;
use RZ\Roadiz\CoreBundle\Security\Exception\UserNotEnabledException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Translation\IdentityTranslator;

final class CliLoginFailureHandlerTest extends TestCase
{
    /**
     * @return iterable<string, array{AuthenticationException, string}>
     */
    public static function failureProvider(): iterable
    {
        yield 'wrong password' => [new BadCredentialsException('The presented password is invalid.'), 'Invalid credentials.'];
        yield 'unknown user (hidden by Symfony)' => [new BadCredentialsException('Bad credentials.', 0, new UserNotFoundException()), 'Invalid credentials.'];
        yield 'disabled, checked after the password' => [new UserNotEnabledException(), 'Invalid credentials.'];
        yield 'locked, checked after the password' => [new UserLockedException(), 'Invalid credentials.'];
        yield 'two-factor code required' => [new CustomUserMessageAuthenticationException('Two-factor authentication code required.'), 'Two-factor authentication code required.'];
        yield 'throttled' => [new TooManyLoginAttemptsAuthenticationException(1), 'Too many failed login attempts, please try again in 1 minute.'];
    }

    /**
     * @dataProvider failureProvider
     */
    public function testUniformMessage(AuthenticationException $exception, string $message): void
    {
        $response = $this->handler(self::never())->onAuthenticationFailure(new Request(), $exception);

        self::assertSame(401, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
        self::assertSame(['type' => '/errors/401', 'title' => 'Unauthorized', 'status' => 401, 'detail' => $message], json_decode((string) $response->getContent(), true));
    }

    /**
     * @return iterable<string, array{?string, string, bool}> stored password (null: unknown user), given one, whether the
     *                                                        password check costs no hash and one is added
     */
    public static function costProvider(): iterable
    {
        yield 'wrong password' => ['$2y$10$hash', 'wrong', false];
        yield 'unknown user' => [null, 'wrong', true];
        yield 'account without password' => ['', 'wrong', true];
        yield 'empty password' => ['$2y$10$hash', '', true];
        yield 'empty password, unknown user' => [null, '', true];
        yield 'password too long to be hashed' => ['$2y$10$hash', str_repeat('a', PasswordHasherInterface::MAX_PASSWORD_LENGTH + 1), true];
    }

    /**
     * @dataProvider costProvider
     */
    public function testEveryFailureCostsOneHash(?string $stored, string $given, bool $hashes): void
    {
        $passport = new Passport(
            new UserBadge('jane', fn () => null !== $stored ? new InMemoryUser('jane', $stored) : throw new UserNotFoundException()),
            new PasswordCredentials($given),
        );

        $this->handler($hashes ? self::once() : self::never())->onLoginFailure($this->failure($passport, new BadCredentialsException()));
    }

    public function testFailuresAfterOrWithoutAPasswordCheckAreNotHashed(): void
    {
        $verified = new PasswordCredentials('right');
        $verified->markResolved();
        $user = new UserBadge('jane', fn () => new InMemoryUser('jane', '$2y$10$hash'));
        $handler = $this->handler(self::never());

        $handler->onLoginFailure($this->failure(new Passport($user, $verified), new UserNotEnabledException()));
        // Throttled before the user is loaded, whoever it is.
        $unknown = new UserBadge('nobody', fn () => throw new UserNotFoundException());
        $handler->onLoginFailure($this->failure(new Passport($unknown, new PasswordCredentials('wrong')), new TooManyLoginAttemptsAuthenticationException(1)));
        $handler->onLoginFailure($this->failure(null, new BadCredentialsException()));
        $handler->onLoginFailure($this->failure(new Passport($unknown, new PasswordCredentials('wrong')), new BadCredentialsException(), 'main'));
    }

    private function failure(?Passport $passport, AuthenticationException $exception, string $firewall = CliTokenSuccessHandler::FIREWALL): LoginFailureEvent
    {
        return new LoginFailureEvent($exception, $this->createStub(AuthenticatorInterface::class), new Request(), null, $firewall, $passport);
    }

    private function handler(InvocationOrder $hashes): CliLoginFailureHandler
    {
        $hasher = $this->createMock(PasswordHasherInterface::class);
        $hasher->expects($hashes)->method('hash')->willReturn('hash');
        $factory = $this->createStub(PasswordHasherFactoryInterface::class);
        $factory->method('getPasswordHasher')->willReturn($hasher);

        return new CliLoginFailureHandler(new IdentityTranslator(), $factory);
    }
}
