<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Routing;

use Symfony\Component\Routing\Exception\ExceptionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Link settings hold either a route name or an absolute URL.
 */
final class LinkTarget
{
    /**
     * @param array<string, mixed> $parameters added to the query string of an absolute URL
     *
     * @return string|null null when the target is neither an absolute URL nor an available route
     */
    public static function resolve(
        UrlGeneratorInterface $urlGenerator,
        ?string $target,
        array $parameters = [],
        int $referenceType = UrlGeneratorInterface::ABSOLUTE_URL,
    ): ?string {
        if (null === $target || '' === $target) {
            return null;
        }
        if (1 === preg_match('#^[a-z][a-z0-9+.-]*://#i', $target)) {
            $query = http_build_query($parameters);

            return '' === $query ? $target : $target.(str_contains($target, '?') ? '&' : '?').$query;
        }

        try {
            return $urlGenerator->generate($target, $parameters, $referenceType);
        } catch (ExceptionInterface) {
            return null;
        }
    }
}
