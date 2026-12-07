<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\EventSubscriber;

use RZ\Roadiz\CoreBundle\Effect\DeferredEffects;
use RZ\Roadiz\CoreBundle\Event\FilterNodeEvent;
use RZ\Roadiz\CoreBundle\Event\Node\NodeCreatedEvent;
use RZ\Roadiz\CoreBundle\Event\Node\NodeDuplicatedEvent;
use RZ\Roadiz\CoreBundle\Event\Node\NodeUpdatedEvent;
use RZ\Roadiz\CoreBundle\Node\CachedNodeOffspringResolverInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final readonly class CachedNodeOffspringEventSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private CachedNodeOffspringResolverInterface $cachedNodeOffspringResolver,
        private ?DeferredEffects $deferredEffects = null,
    ) {
    }

    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [
            NodeCreatedEvent::class => 'invalidateNodeOffspringCache',
            NodeDuplicatedEvent::class => 'invalidateNodeOffspringCache',
            NodeUpdatedEvent::class => 'invalidateNodeOffspringCache',
        ];
    }

    public function invalidateNodeOffspringCache(FilterNodeEvent $event): void
    {
        $node = $event->getNode();
        $purge = fn () => $this->cachedNodeOffspringResolver->purgeOffspringCache($node);
        if (null === $this->deferredEffects) {
            $purge();

            return;
        }
        // After the commit: a concurrent request would otherwise cache the offspring being replaced.
        $this->deferredEffects->afterCommit($purge, self::class.':'.spl_object_id($node));
    }
}
