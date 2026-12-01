<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Security;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Administration responses (`api_admin` firewall, errors included) are never stored by a
 * cache: `Cache-Control: no-store, private`.
 */
#[AsEventListener(event: KernelEvents::RESPONSE, priority: -10)]
final readonly class AdminResponseHeadersListener
{
    public function __invoke(ResponseEvent $event): void
    {
        if ('security.firewall.map.context.'.AdminAuthentication::FIREWALL !== $event->getRequest()->attributes->get('_firewall_context')) {
            return;
        }

        $event->getResponse()->headers->set('Cache-Control', 'no-store, private');
    }
}
