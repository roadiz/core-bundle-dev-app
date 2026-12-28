<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\EventSubscriber;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Bag\Settings;
use RZ\Roadiz\CoreBundle\Effect\DeferredEffects;
use RZ\Roadiz\CoreBundle\Event\Cache\CachePurgeRequestEvent;
use RZ\Roadiz\CoreBundle\Event\Setting\SettingCreatedEvent;
use RZ\Roadiz\CoreBundle\Event\Setting\SettingDeletedEvent;
use RZ\Roadiz\CoreBundle\Event\Setting\SettingUpdatedEvent;
use Symfony\Component\Cache\ResettableInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Contracts\EventDispatcher\Event;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Reloads the settings bag, clears the result cache and requests a cache purge once a setting change is committed.
 */
final readonly class SettingSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private Settings $settingsBag,
        private ManagerRegistry $managerRegistry,
        private DeferredEffects $deferredEffects,
    ) {
    }

    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [
            SettingCreatedEvent::class => 'purgeCache',
            SettingUpdatedEvent::class => 'purgeCache',
            SettingDeletedEvent::class => 'purgeCache',
        ];
    }

    public function purgeCache(Event $event, string $eventName, EventDispatcherInterface $dispatcher): void
    {
        // The bag only lives for this request, which sees its uncommitted changes: reload it now, and on rollback.
        $this->settingsBag->reset();
        $this->deferredEffects->onRollback(fn () => $this->settingsBag->reset(), self::class);
        // After the commit: a concurrent request would otherwise cache the settings being replaced.
        $this->deferredEffects->afterCommit($this->clear(...), self::class);
        $this->deferredEffects->afterCommit(fn () => $dispatcher->dispatch(new CachePurgeRequestEvent()), CachePurgeRequestEvent::class, httpPurge: true);
    }

    private function clear(): void
    {
        $this->settingsBag->reset();

        $manager = $this->managerRegistry->getManager();
        if ($manager instanceof EntityManagerInterface) {
            $resultCache = $manager->getConfiguration()->getResultCache();
            $resultCache?->clear();
            if ($resultCache instanceof ResettableInterface) {
                $resultCache->reset();
            }
        }
    }
}
