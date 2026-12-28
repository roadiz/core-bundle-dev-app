<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Token;

use PHPUnit\Framework\TestCase;
use RZ\Roadiz\ApiBundle\Token\AuthorizationCodeService;
use RZ\Roadiz\ApiBundle\Token\AuthorizationRequest;

final class AuthorizationCodeServiceTest extends TestCase
{
    // RFC 7636, appendix B.
    private const string VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    private const string CHALLENGE = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';

    public function testS256Verifier(): void
    {
        self::assertTrue(AuthorizationCodeService::verifierMatches(self::VERIFIER, self::CHALLENGE));
        self::assertFalse(AuthorizationCodeService::verifierMatches(strrev(self::VERIFIER), self::CHALLENGE));
        // "plain" method: the challenge itself is never accepted as a verifier.
        self::assertFalse(AuthorizationCodeService::verifierMatches(self::CHALLENGE, self::CHALLENGE));
        // Too short, too long, outside the unreserved characters.
        self::assertFalse(AuthorizationCodeService::verifierMatches(substr(self::VERIFIER, 0, 42), self::CHALLENGE));
        self::assertFalse(AuthorizationCodeService::verifierMatches(str_repeat('a', 129), self::CHALLENGE));
        self::assertFalse(AuthorizationCodeService::verifierMatches(self::VERIFIER.'+', self::CHALLENGE));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function redirectUriProvider(): iterable
    {
        yield 'IPv4 loopback' => ['http://127.0.0.1:53682/callback', true];
        yield 'IPv6 loopback' => ['http://[::1]:1024/callback', true];
        yield 'highest port' => ['http://127.0.0.1:65535/callback', true];
        yield 'port above range' => ['http://127.0.0.1:65536/callback', false];
        yield 'privileged port' => ['http://127.0.0.1:1023/callback', false];
        yield 'leading zero port' => ['http://127.0.0.1:01024/callback', false];
        yield 'localhost' => ['http://localhost:53682/callback', false];
        yield 'https' => ['https://127.0.0.1:53682/callback', false];
        yield 'other loopback address' => ['http://127.0.0.2:53682/callback', false];
        yield 'trailing slash' => ['http://127.0.0.1:53682/callback/', false];
        yield 'upper case scheme' => ['HTTP://127.0.0.1:53682/callback', false];
        yield 'trailing new line' => ["http://127.0.0.1:53682/callback\n", false];
    }

    /**
     * @dataProvider redirectUriProvider
     */
    public function testLoopbackRedirectUri(string $redirectUri, bool $allowed): void
    {
        self::assertSame($allowed, AuthorizationRequest::isLoopbackRedirectUri($redirectUri));
    }

    public function testRequestRoundTrip(): void
    {
        $parameters = [
            'response_type' => 'code',
            'client_name' => ' laptop ',
            'redirect_uri' => 'http://[::1]:53682/callback',
            'code_challenge' => self::CHALLENGE,
            'code_challenge_method' => 'S256',
            'state' => 'abc',
            'read_only' => '1',
            'expires_in' => '7',
        ];
        $request = AuthorizationRequest::fromParameters($parameters, 90);

        self::assertSame('laptop', $request->clientName);
        self::assertTrue($request->readOnly);
        self::assertSame(7, $request->lifetime);
        self::assertSame(53682, $request->getPort());
        self::assertSame([...$parameters, 'client_name' => 'laptop'], $request->toParameters());
        self::assertSame('http://[::1]:53682/callback?code=c0de&state=abc', $request->redirectUrl(['code' => 'c0de']));

        $defaults = AuthorizationRequest::fromParameters(array_diff_key($parameters, ['client_name' => 1, 'read_only' => 1, 'expires_in' => 1]), 90);
        self::assertSame(AuthorizationRequest::DEFAULT_CLIENT_NAME, $defaults->clientName);
        self::assertFalse($defaults->readOnly);
        self::assertNull($defaults->lifetime);
        // Administration is granted unless refused, and only a refusal travels in the parameters.
        self::assertTrue($defaults->administration);
        self::assertArrayNotHasKey('administration', $defaults->toParameters());
        $refused = AuthorizationRequest::fromParameters(['administration' => '0'] + $parameters, 90);
        self::assertFalse($refused->administration);
        self::assertSame('0', $refused->toParameters()['administration'] ?? null);
        try {
            AuthorizationRequest::fromParameters(['administration' => 'no'] + $parameters, 90);
            self::fail('administration=no must be refused.');
        } catch (\InvalidArgumentException) {
        }

        $this->expectException(\InvalidArgumentException::class);
        AuthorizationRequest::fromParameters(['expires_in' => '8'] + $parameters, 7);
    }

    public function testWebRequestMatchesDeclaredRedirectUriExactly(): void
    {
        $parameters = [
            'response_type' => 'code',
            'redirect_uri' => 'https://admin.example.com/auth/callback',
            'code_challenge' => self::CHALLENGE,
            'code_challenge_method' => 'S256',
            'state' => 'abc',
        ];
        $declared = ['https://admin.example.com/auth/callback'];

        $request = AuthorizationRequest::fromParameters($parameters, 90, $declared);
        self::assertTrue($request->web);
        self::assertNull($request->lifetime);
        self::assertSame('https://admin.example.com', $request->getOrigin());
        self::assertFalse(AuthorizationRequest::fromParameters(['redirect_uri' => 'http://127.0.0.1:53682/callback'] + $parameters, 90, $declared)->web);

        foreach (['https://admin.example.com/auth/callback/', 'https://admin.example.com/auth/callback?a=b', 'https://Admin.example.com/auth/callback'] as $redirectUri) {
            try {
                AuthorizationRequest::fromParameters(['redirect_uri' => $redirectUri] + $parameters, 90, $declared);
                self::fail($redirectUri.' must be refused.');
            } catch (\InvalidArgumentException) {
            }
        }

        // The site sets the lifetime of a browser application token.
        $this->expectException(\InvalidArgumentException::class);
        AuthorizationRequest::fromParameters(['expires_in' => '1'] + $parameters, 90, $declared);
    }
}
