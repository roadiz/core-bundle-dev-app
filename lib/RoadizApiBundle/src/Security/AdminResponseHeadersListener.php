<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Security;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Responses of the `api_admin` and `api_cli` firewalls (errors included) are never stored by a
 * cache: `Cache-Control: no-store, private`. `POST /api/cli/token` returns a secret.
 */
#[AsEventListener(event: KernelEvents::RESPONSE, priority: -10)]
final readonly class AdminResponseHeadersListener
{
    public function __invoke(ResponseEvent $event): void
    {
        if (!\in_array($event->getRequest()->attributes->get('_firewall_context'), [
            'security.firewall.map.context.'.AdminAuthentication::FIREWALL,
            'security.firewall.map.context.'.CliTokenSuccessHandler::FIREWALL,
        ], true)) {
            return;
        }

        $event->getResponse()->headers->set('Cache-Control', 'no-store, private');
    }
}
