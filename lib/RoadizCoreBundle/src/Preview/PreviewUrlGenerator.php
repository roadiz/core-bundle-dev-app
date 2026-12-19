<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Preview;

use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Model\PreviewUrl;
use RZ\Roadiz\CoreBundle\Preview\Exception\NodeSourceNotReachableException;
use RZ\Roadiz\CoreBundle\TwigExtension\JwtExtension;
use Symfony\Cmf\Component\Routing\RouteObjectInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Preview URL of a node-source for the current user: its public URL (custom preview scheme, else
 * custom public scheme) with `_preview=1` and a preview JWT (`token`) issued by JwtExtension,
 * restricted to the preview role and to the user's chroot. Callers check the user's rights on the
 * node-source first. Stateless.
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
     * @throws NodeSourceNotReachableException when the node-source has no public URL
     */
    public function generate(NodesSources $nodesSources): PreviewUrl
    {
        if (!$nodesSources->isReachable()) {
            throw new NodeSourceNotReachableException('This node-source is not reachable: it has no URL to preview.');
        }

        $token = $this->jwtExtension->createPreviewJwt();
        $url = $this->urlGenerator->generate(
            RouteObjectInterface::OBJECT_BASED_ROUTE_NAME,
            array_filter([
                RouteObjectInterface::ROUTE_OBJECT => $nodesSources,
                'canonicalScheme' => $this->customPreviewScheme ?: $this->customPublicScheme,
                'token' => $token,
                '_preview' => 1,
                '_no_cache' => 1,
            ]),
            UrlGeneratorInterface::ABSOLUTE_URL,
        );
        $expiresAt = null !== $token ? $this->tokenManager->parse($token)['exp'] ?? null : null;

        return new PreviewUrl($url, null !== $token, \is_int($expiresAt) ? new \DateTimeImmutable('@'.$expiresAt) : null);
    }
}
