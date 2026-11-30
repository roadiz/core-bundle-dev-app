<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\EventSubscriber;

use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Realm\RealmResolverInterface;
use Symfony\Cmf\Component\Routing\RouteObjectInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Applies DENY-behaviour realms to node-sources routed by NodeRouter (Twig front-end),
 * like RealmsAwareWebResponseOutputDataTransformerTrait::injectRealms() does for the API:
 * a denied visitor gets a 401 with the realm challenge in the WWW-Authenticate header.
 *
 * Not done in NodeUrlMatcher: routing runs before the firewall, so role and user realms
 * could not see the authenticated token yet.
 */
final readonly class NodesSourcesRealmSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private RealmResolverInterface $realmResolver,
    ) {
    }

    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [
            // After the firewall (priority 8)
            KernelEvents::REQUEST => ['onKernelRequest', 7],
        ];
    }

    /**
     * @throws UnauthorizedHttpException
     */
    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        $nodeSource = $request->attributes->get('nodeSource');
        if (
            RouteObjectInterface::OBJECT_BASED_ROUTE_NAME !== $request->attributes->get('_route')
            || !$nodeSource instanceof NodesSources
        ) {
            return;
        }

        foreach ($this->realmResolver->getRealms($nodeSource->getNode()) as $realm) {
            if (RealmInterface::BEHAVIOUR_DENY === $realm->getBehaviour()) {
                $this->realmResolver->denyUnlessGranted($realm);
            }
        }
    }
}
