<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Token;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;

/**
 * Cookie carrying the refresh token of a browser application declared in `roadiz_api.admin.web_cookie_redirect_uris`:
 * out of reach of its scripts, and only sent to `POST /api/cli/token/refresh` by a page of the same site.
 *
 * One cookie per application origin: two applications of the same API never share a session.
 *
 * @internal
 */
final readonly class RefreshCookie
{
    public const string PATH = '/api/cli/token/refresh';

    /** @var list<string> */
    private array $origins;

    /**
     * @param list<string> $redirectUris
     */
    public function __construct(
        #[Autowire('%roadiz_api.admin.web_cookie_redirect_uris%')]
        private array $redirectUris,
    ) {
        $this->origins = array_values(array_unique(array_map(AuthorizationRequest::originOf(...), $redirectUris)));
    }

    /**
     * Whether the application of this redirect URI renews its token with the cookie.
     */
    public function isUsedBy(string $redirectUri): bool
    {
        return \in_array($redirectUri, $this->redirectUris, true);
    }

    /**
     * Origin of the application sending the request, null when it is not a declared one of the same site. SameSite is
     * not enough: any other subdomain is the same site, and a cross-site form may still set a cookie.
     */
    public function trustedOrigin(Request $request): ?string
    {
        $origin = $request->headers->get('Origin');

        return null !== $origin && \in_array($origin, $this->origins, true) && 'cross-site' !== $request->headers->get('Sec-Fetch-Site')
            ? $origin
            : null;
    }

    public function read(Request $request, string $origin): ?string
    {
        $secret = $request->cookies->all()[self::name($origin)] ?? null;

        return \is_string($secret) ? $secret : null;
    }

    public function create(Request $request, string $origin, #[\SensitiveParameter] string $secret, \DateTimeImmutable $expiresAt): Cookie
    {
        return new Cookie(
            self::name($origin),
            $secret,
            $expiresAt,
            $request->getBaseUrl().self::PATH,
            null,
            self::isSecure($origin),
            true,
            false,
            Cookie::SAMESITE_STRICT,
        );
    }

    /**
     * Same attributes as create(), or the browser keeps the cookie.
     */
    public function clear(Request $request, string $origin): Cookie
    {
        return $this->create($request, $origin, '', new \DateTimeImmutable('@1'));
    }

    public static function name(string $origin): string
    {
        // __Secure-: the browser refuses it from a plain HTTP page.
        return (self::isSecure($origin) ? '__Secure-' : '').'roadiz_refresh_'.substr(hash('sha256', $origin), 0, 16);
    }

    /**
     * From the declared origin, not from the request, which looks like plain HTTP behind an undeclared proxy. The API has
     * the same scheme, or it would not be the same site; only localhost may use plain HTTP.
     */
    private static function isSecure(string $origin): bool
    {
        return str_starts_with($origin, 'https://');
    }
}
