<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Preview;

use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Model\PreviewUrl;
use RZ\Roadiz\CoreBundle\Preview\Exception\NodeSourceNotReachableException;
use RZ\Roadiz\CoreBundle\TwigExtension\JwtExtension;
use Symfony\Cmf\Component\Routing\RouteObjectInterface;
use Symfony\Component\Routing\Exception\ExceptionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Preview URL of a node-source, or of any object a router generates a URL for, for the current user: its public URL
 * (custom preview scheme, else custom public scheme) with `_preview=1` and a preview JWT (`token`) issued by
 * JwtExtension, restricted to the preview role and to the user's chroot. The JWT unveils every draft of the site: callers
 * check the user's rights on the object first. Stateless.
 */
final readonly class PreviewUrlGenerator
{
    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
        private JwtExtension $jwtExtension,
        private JWTTokenManagerInterface $tokenManager,
        private ?string $customPublicScheme,
        private ?string $customPreviewScheme,
    ) {
    }

    /**
     * @param string|null $locale    `_locale` of the route, null for the default of the router; a node-source always
     *                               uses its own
     * @param string      $routeName name the router generating the URL answers to, with the object in
     *                               RouteObjectInterface::ROUTE_OBJECT
     *
     * @throws NodeSourceNotReachableException when the object has no public URL
     */
    public function generate(object $object, ?string $locale = null, string $routeName = RouteObjectInterface::OBJECT_BASED_ROUTE_NAME): PreviewUrl
    {
        $nodeSource = $object instanceof NodesSources;
        if ($nodeSource && !$object->isReachable()) {
            throw new NodeSourceNotReachableException('This node-source is not reachable: it has no URL to preview.');
        }

        $token = $this->jwtExtension->createPreviewJwt();
        $scheme = trim($this->customPreviewScheme ?: $this->customPublicScheme ?? '');
        // `canonicalScheme` is a parameter of NodeRouter only: prefix the path other routers generate.
        $prefix = $nodeSource ? '' : rtrim($scheme, '/');
        try {
            $url = $this->urlGenerator->generate(
                $routeName,
                array_filter([
                    RouteObjectInterface::ROUTE_OBJECT => $object,
                    'canonicalScheme' => $nodeSource ? $scheme : null,
                    '_locale' => $nodeSource ? null : $locale,
                    'token' => $token,
                    '_preview' => 1,
                    '_no_cache' => 1,
                ]),
                '' !== $prefix ? UrlGeneratorInterface::ABSOLUTE_PATH : UrlGeneratorInterface::ABSOLUTE_URL,
            );
        } catch (ExceptionInterface $exception) {
            throw new NodeSourceNotReachableException('This object is not reachable: it has no URL to preview.', previous: $exception);
        }
        if (str_starts_with($url, '//')) {
            // A route bound to its own host, under the scheme of the request.
            $url = $this->urlGenerator->getContext()->getScheme().':'.$url;
        } elseif (str_starts_with($url, '/')) {
            $url = $prefix.$url;
        }
        $expiresAt = null !== $token ? $this->tokenManager->parse($token)['exp'] ?? null : null;

        return new PreviewUrl($url, null !== $token, \is_int($expiresAt) ? new \DateTimeImmutable('@'.$expiresAt) : null);
    }
}
