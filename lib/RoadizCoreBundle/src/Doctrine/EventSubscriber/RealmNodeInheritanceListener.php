<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Doctrine\EventSubscriber;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use RZ\Roadiz\CoreBundle\Realm\RealmNodeInheritance;

/**
 * Writes the realm nodes nodes inherit when they are saved, see RealmNodeInheritance::onFlush(): no flush, no
 * dependency on application events dispatched before or after the flush.
 * Async messages then reconcile the inheritance, and clean it when a node leaves a realm.
 *
 * Runs before other onFlush listeners, so that they see the realm nodes it schedules.
 */
#[AsDoctrineListener(event: Events::onFlush, priority: 10)]
final readonly class RealmNodeInheritanceListener
{
    public function __construct(private RealmNodeInheritance $realmNodeInheritance)
    {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $this->realmNodeInheritance->onFlush($args->getObjectManager());
    }
}
