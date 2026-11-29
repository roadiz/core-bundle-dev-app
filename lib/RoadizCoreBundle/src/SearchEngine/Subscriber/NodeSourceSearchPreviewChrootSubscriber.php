<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\SearchEngine\Subscriber;

use RZ\Roadiz\CoreBundle\Preview\Exception\PreviewNotAllowedException;
use RZ\Roadiz\CoreBundle\Preview\PreviewChrootResolver;
use RZ\Roadiz\CoreBundle\Preview\PreviewResolverInterface;
use RZ\Roadiz\CoreBundle\SearchEngine\Event\NodeSourceSearchQueryEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Node ancestors are not indexed: a node-source search cannot be restricted to a chroot subtree,
 * so preview search is refused to chrooted JWTs.
 */
final readonly class NodeSourceSearchPreviewChrootSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private PreviewResolverInterface $previewResolver,
        private PreviewChrootResolver $previewChrootResolver,
    ) {
    }

    public function onSearchQuery(NodeSourceSearchQueryEvent $event): void
    {
        if ($this->previewResolver->isPreview() && null !== $this->previewChrootResolver->getChrootId()) {
            throw new PreviewNotAllowedException('Search is not available in preview mode for this token.');
        }
    }

    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [
            NodeSourceSearchQueryEvent::class => 'onSearchQuery',
        ];
    }
}
