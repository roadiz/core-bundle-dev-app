<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Roadiz does not serve GraphQL: API Platform default GraphQL operations have no security.
 * Matches on the controller, not the route name, to cover routes declared by projects too
 * (GraphQL entrypoint, GraphiQL and GraphQL Playground), whatever the project configuration.
 */
final readonly class DisableGraphQlSubscriber implements EventSubscriberInterface
{
    public function onKernelRequest(RequestEvent $event): void
    {
        $attributes = $event->getRequest()->attributes;
        $controller = $attributes->get('_controller');

        if (
            true === $attributes->get('_graphql')
            || (
                \is_string($controller)
                && (
                    str_starts_with($controller, 'api_platform.graphql.')
                    || str_starts_with(ltrim($controller, '\\'), 'ApiPlatform\\GraphQl\\')
                )
            )
        ) {
            throw new NotFoundHttpException('GraphQL is not available.');
        }
    }

    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [
            // After the router (32), before the firewall (8).
            KernelEvents::REQUEST => ['onKernelRequest', 31],
        ];
    }
}
