<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Token;

/**
 * Validated authorization request of the browser login flow (RFC 6749 authorization code,
 * RFC 7636 PKCE S256, RFC 8252 loopback redirection for a native client).
 */
final readonly class AuthorizationRequest
{
    public const string DEFAULT_CLIENT_NAME = 'CLI';

    /**
     * Loopback IP literal only (never `localhost`, which a hosts file may resolve elsewhere),
     * plain HTTP on a non-privileged port, fixed path, no query, fragment nor user info.
     */
    private const string REDIRECT_URI_PATTERN = '#^http://(?:127\.0\.0\.1|\[::1\]):([1-9][0-9]{3,4})/callback$#D';

    private function __construct(
        public string $clientName,
        public string $redirectUri,
        public string $codeChallenge,
        public string $state,
        public bool $readOnly,
        public ?int $lifetime,
    ) {
    }

    public static function isLoopbackRedirectUri(string $redirectUri): bool
    {
        return 1 === preg_match(self::REDIRECT_URI_PATTERN, $redirectUri, $matches) && (int) $matches[1] >= 1024 && (int) $matches[1] <= 65535;
    }

    /**
     * @param array<string|int, mixed> $parameters  query (or consent form) parameters
     * @param int                      $maxLifetime in days
     *
     * @throws \InvalidArgumentException with a message safe to display
     */
    public static function fromParameters(array $parameters, int $maxLifetime): self
    {
        $get = static fn (string $name): ?string => \is_string($parameters[$name] ?? null) ? $parameters[$name] : null;

        if ('code' !== $get('response_type')) {
            throw new \InvalidArgumentException('Unsupported response_type: only "code" is supported.');
        }
        if ('S256' !== $get('code_challenge_method')) {
            throw new \InvalidArgumentException('Unsupported code_challenge_method: only "S256" is supported.');
        }
        $codeChallenge = $get('code_challenge') ?? '';
        if (1 !== preg_match('#^[A-Za-z0-9_-]{43}$#D', $codeChallenge)) {
            throw new \InvalidArgumentException('Invalid code_challenge: a base64url-encoded SHA-256 hash is expected.');
        }
        $redirectUri = $get('redirect_uri') ?? '';
        if (!self::isLoopbackRedirectUri($redirectUri)) {
            throw new \InvalidArgumentException('Invalid redirect_uri: only http://127.0.0.1:{port}/callback or http://[::1]:{port}/callback is allowed.');
        }
        $state = $get('state') ?? '';
        if (1 !== preg_match('#^[\x21-\x7E]{1,255}$#D', $state)) {
            throw new \InvalidArgumentException('Invalid state: 1 to 255 printable ASCII characters are expected.');
        }
        $clientName = trim($get('client_name') ?? self::DEFAULT_CLIENT_NAME);
        if (1 !== preg_match('#^[^\p{C}]{1,255}$#Du', $clientName)) {
            throw new \InvalidArgumentException('Invalid client_name: 1 to 255 printable characters are expected.');
        }
        $readOnly = $get('read_only') ?? '0';
        if (!\in_array($readOnly, ['0', '1'], true)) {
            throw new \InvalidArgumentException('Invalid read_only: "0" or "1" is expected.');
        }
        $lifetime = $get('expires_in');
        if (null !== $lifetime && (1 !== preg_match('#^[1-9][0-9]{0,3}$#D', $lifetime) || (int) $lifetime > $maxLifetime)) {
            throw new \InvalidArgumentException(\sprintf('Invalid expires_in: a number of days between 1 and %d is expected.', $maxLifetime));
        }

        return new self($clientName, $redirectUri, $codeChallenge, $state, '1' === $readOnly, null !== $lifetime ? (int) $lifetime : null);
    }

    /**
     * Parameters of this request, to build its URL or the hidden fields of the consent form.
     *
     * @return array<string, string>
     */
    public function toParameters(): array
    {
        return array_filter([
            'response_type' => 'code',
            'client_name' => $this->clientName,
            'redirect_uri' => $this->redirectUri,
            'code_challenge' => $this->codeChallenge,
            'code_challenge_method' => 'S256',
            'state' => $this->state,
            'read_only' => $this->readOnly ? '1' : '0',
            'expires_in' => null !== $this->lifetime ? (string) $this->lifetime : null,
        ], static fn (?string $value): bool => null !== $value);
    }

    public function getPort(): int
    {
        return (int) parse_url($this->redirectUri, \PHP_URL_PORT);
    }

    /**
     * @param array<string, string> $parameters
     */
    public function redirectUrl(array $parameters): string
    {
        return $this->redirectUri.'?'.http_build_query([...$parameters, 'state' => $this->state]);
    }
}
