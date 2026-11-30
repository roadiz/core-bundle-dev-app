<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\EventSubscriber;

use ApiPlatform\State\Util\RequestAttributesExtractor;
use RZ\Roadiz\CoreBundle\Api\Model\WebResponseInterface;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Preview\PreviewResolverInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

final readonly class NodesSourcesAddHeadersSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private PreviewResolverInterface $previewResolver,
        private Security $security,
    ) {
    }

    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::RESPONSE => ['onKernelResponse', 0],
        ];
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $response = $event->getResponse();

        if (!$request->isMethodCacheable()) {
            return;
        }
        if (!$response->getContent() || !$response->isSuccessful()) {
            return;
        }

        $attributes = RequestAttributesExtractor::extractAttributes($request);
        if (\count($attributes) < 1) {
            return;
        }

        if ($this->previewResolver->isPreview()) {
            return;
        }

        // A response to a request carrying credentials must never be stored by shared caches.
        if ($request->headers->has('Authorization')) {
            $response->setPrivate();
            $response->headers->removeCacheControlDirective('s-maxage');

            return;
        }

        if ($this->security->isGranted('IS_AUTHENTICATED')) {
            return;
        }

        $resourceCacheHeaders = $attributes['cache_headers'] ?? [];
        $data = $request->attributes->get('data');

        // Work with WebResponse item instead of WebResponse itself
        if ($data instanceof WebResponseInterface) {
            $data = $data->getItem();
        }

        // if the public-property is defined and not yet set; apply it to the response
        $public = $resourceCacheHeaders['public'] ?? null;
        if (null !== $public && !$response->headers->hasCacheControlDirective('public')) {
            $public ? $response->setPublic() : $response->setPrivate();
        }

        if (!$data instanceof NodesSources) {
            return;
        }

        if ($data->getNode()->getTtl() <= 0) {
            return;
        }

        if (!$response->headers->hasCacheControlDirective('max-age')) {
            $maxAge = $resourceCacheHeaders['max_age'] ?? $data->getNode()->getTtl();
            $response->setMaxAge($maxAge * 60);
        }
        // Cache-Control "s-maxage" is only relevant is resource is not marked as "private"
        if (false !== $public && !$response->headers->hasCacheControlDirective('s-maxage')) {
            $sharedMaxAge = $resourceCacheHeaders['shared_max_age'] ?? $data->getNode()->getTtl();
            $response->setSharedMaxAge($sharedMaxAge * 60);
        }
    }
}
