<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\RozierBundle\Security\RozierAuthenticator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;

/**
 * A failed login logs the submitted user name as one short readable line.
 */
final class FailedLoginLogTest extends TestCase
{
    /**
     * @dataProvider usernameProvider
     */
    public function testLoggedUsername(string $submitted, string $expected): void
    {
        $request = Request::create('/rz-admin/login', 'POST', ['username' => $submitted, 'password' => 'wrong']);
        $request->setSession(new Session(new MockArraySessionStorage()));
        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturn('/rz-admin/login');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(
            'Bad credentials.',
            self::callback(static fn (array $context): bool => $context['username'] === $expected)
        );

        (new RozierAuthenticator($urlGenerator, $this->createMock(ManagerRegistry::class), $logger))
            ->onAuthenticationFailure($request, new BadCredentialsException('Bad credentials.'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function usernameProvider(): iterable
    {
        yield 'e-mail' => ['jane.doe+admin@example.test', 'jane.doe+admin@example.test'];
        yield 'accents' => ['Zoé Müller', 'Zoé Müller'];
        yield 'control characters' => ["\tjane\r\n\x00\u{202E}\u{200B}doe\x1b[31m ", 'jane doe [31m'];
        yield 'invalid UTF-8' => ["jane\xff", 'jane?'];
        yield 'long value' => [str_repeat('a', 4000), str_repeat('a', 199) . '…'];
    }
}
