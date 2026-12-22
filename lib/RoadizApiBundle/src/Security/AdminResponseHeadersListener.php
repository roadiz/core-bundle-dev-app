<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Security;

use RZ\Roadiz\ApiBundle\Admin\Document\AdminDocumentNormalizer;
use RZ\Roadiz\ApiBundle\Http\ProblemJsonResponse;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Every response under /api/admin/ and /api/cli/ (errors included, even those raised before the
 * firewall such as an unknown route):
 *
 * - is never stored by a cache: `Cache-Control: no-store, private` (`POST /api/cli/token`
 *   returns a secret), except a successful document preview, kept in the browser cache until its
 *   signature expires (DocumentPreviewController);
 * - is an `application/problem+json` document when it is an error: a JSON error body rendered
 *   outside API Platform (router, Symfony error renderer) gets the problem content type, and an
 *   empty one (e.g. the `access_token` authenticator failure, which keeps its
 *   `WWW-Authenticate` header) gets a problem body.
 *
 * @internal
 */
#[AsEventListener(event: KernelEvents::RESPONSE, priority: -10)]
final readonly class AdminResponseHeadersListener
{
    public function __construct(
        #[Autowire(param: 'roadiz_api.admin.enabled')]
        private bool $adminEnabled,
    ) {
    }

    public function __invoke(ResponseEvent $event): void
    {
        // Disabled surface: these paths may belong to the project.
        // Decoded as the router and the firewall do: /api/%61dmin/ is the same surface.
        if (!$this->adminEnabled || 1 !== preg_match('#^/api/(admin|cli)/#', rawurldecode($event->getRequest()->getPathInfo()))) {
            return;
        }

        $response = $event->getResponse();
        if ($response->getStatusCode() >= 400) {
            if ('' === $response->getContent() && !$event->getRequest()->isMethod('HEAD')) {
                $problem = new ProblemJsonResponse($response->getStatusCode());
                $response->setContent((string) $problem->getContent());
                $response->headers->set('Content-Type', ProblemJsonResponse::CONTENT_TYPE);
            } elseif (1 === preg_match('#^application/(ld\+)?json\b#', (string) $response->headers->get('Content-Type'))) {
                $response->headers->set('Content-Type', ProblemJsonResponse::CONTENT_TYPE);
            }
        }

        if (
            $response->getStatusCode() < 400
            && AdminDocumentNormalizer::PREVIEW_ROUTE === $event->getRequest()->attributes->get('_route')
        ) {
            return;
        }
        $response->headers->set('Cache-Control', 'no-store, private');
        // Keep it when a session cookie came along: the session listener would replace it.
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');
    }
}
