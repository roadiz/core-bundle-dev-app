<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\TwigExtension;

use RZ\Roadiz\CoreBundle\Routing\LinkTarget;
use Symfony\Bridge\Twig\Extension\RoutingExtension as BaseRoutingExtension;
use Symfony\Cmf\Component\Routing\RouteObjectInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Error\RuntimeError;
use Twig\Extension\AbstractExtension;
use Twig\Node\Node;
use Twig\TwigFunction;

/**
 * Override Symfony RoutingExtension to support object url generation.
 */
final class RoutingExtension extends AbstractExtension
{
    public function __construct(
        private readonly BaseRoutingExtension $decorated,
        private readonly UrlGeneratorInterface $generator,
    ) {
    }

    #[\Override]
    public function getFunctions(): array
    {
        return [
            new TwigFunction('url', $this->getUrl(...), ['is_safe_callback' => $this->isUrlGenerationSafe(...)]),
            new TwigFunction('path', $this->getPath(...), ['is_safe_callback' => $this->isUrlGenerationSafe(...)]),
            new TwigFunction('optional_path', $this->getOptionalPath(...)),
        ];
    }

    /**
     * @throws RuntimeError
     */
    public function getPath(string|object|null $name, array $parameters = [], bool $relative = false): string
    {
        if (is_string($name)) {
            return $this->decorated->getPath(
                $name,
                $parameters,
                $relative
            );
        }
        if (null !== $name) {
            return $this->generator->generate(
                RouteObjectInterface::OBJECT_BASED_ROUTE_NAME,
                array_merge($parameters, [RouteObjectInterface::ROUTE_OBJECT => $name]),
                $relative ? UrlGeneratorInterface::RELATIVE_PATH : UrlGeneratorInterface::ABSOLUTE_PATH
            );
        }
        throw new RuntimeError('Cannot generate url with NULL route name');
    }

    /**
     * Path of a route of an optional bundle, null when it does not exist.
     */
    public function getOptionalPath(string $name, array $parameters = []): ?string
    {
        return LinkTarget::resolve($this->generator, $name, $parameters, UrlGeneratorInterface::ABSOLUTE_PATH);
    }

    /**
     * @throws RuntimeError
     */
    public function getUrl(string|object|null $name, array $parameters = [], bool $schemeRelative = false): string
    {
        if (is_string($name)) {
            return $this->decorated->getUrl(
                $name,
                $parameters,
                $schemeRelative
            );
        }
        if (null !== $name) {
            return $this->generator->generate(
                RouteObjectInterface::OBJECT_BASED_ROUTE_NAME,
                array_merge($parameters, [RouteObjectInterface::ROUTE_OBJECT => $name]),
                $schemeRelative ? UrlGeneratorInterface::NETWORK_PATH : UrlGeneratorInterface::ABSOLUTE_URL
            );
        }
        throw new RuntimeError('Cannot generate url with NULL route name');
    }

    public function isUrlGenerationSafe(Node $argsNode): array
    {
        return $this->decorated->isUrlGenerationSafe($argsNode);
    }
}
