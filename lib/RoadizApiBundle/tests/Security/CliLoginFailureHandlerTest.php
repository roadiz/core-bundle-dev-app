<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Security;

use PHPUnit\Framework\TestCase;
use RZ\Roadiz\ApiBundle\Security\CliLoginFailureHandler;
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
use Symfony\Component\Translation\IdentityTranslator;

final class CliLoginFailureHandlerTest extends TestCase
{
    /**
     * @return iterable<string, array{AuthenticationException, string, bool}>
     */
    public static function failureProvider(): iterable
    {
        yield 'wrong password' => [new BadCredentialsException('The presented password is invalid.'), 'Invalid credentials.', false];
        yield 'unknown user (hidden by Symfony)' => [new BadCredentialsException('Bad credentials.', 0, new UserNotFoundException()), 'Invalid credentials.', true];
        yield 'disabled, checked after the password' => [new UserNotEnabledException(), 'Invalid credentials.', false];
        yield 'locked, checked after the password' => [new UserLockedException(), 'Invalid credentials.', false];
        yield 'two-factor code required' => [new CustomUserMessageAuthenticationException('Two-factor authentication code required.'), 'Two-factor authentication code required.', false];
        yield 'throttled' => [new TooManyLoginAttemptsAuthenticationException(1), 'Too many failed login attempts, please try again in 1 minute.', false];
    }

    /**
     * @dataProvider failureProvider
     */
    public function testUniformMessageAndEvenedOutTiming(AuthenticationException $exception, string $message, bool $hashes): void
    {
        $hasher = $this->createMock(PasswordHasherInterface::class);
        $hasher->expects($hashes ? self::once() : self::never())->method('hash')->willReturn('hash');
        $factory = $this->createStub(PasswordHasherFactoryInterface::class);
        $factory->method('getPasswordHasher')->willReturn($hasher);

        $response = (new CliLoginFailureHandler(new IdentityTranslator(), $factory))->onAuthenticationFailure(new Request(), $exception);

        self::assertSame(401, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
        self::assertSame(['type' => '/errors/401', 'title' => 'Unauthorized', 'status' => 401, 'detail' => $message], json_decode((string) $response->getContent(), true));
    }
}
