<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Doctrine\EventSubscriber;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\Persistence\Event\LifecycleEventArgs;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;

/**
 * Puts a new custom form field last, unless its position was set before. Stateless: the position is read from the
 * fields of its custom form, which already hold the new field.
 */
#[AsDoctrineListener('prePersist')]
final readonly class CustomFormFieldLifeCycleSubscriber
{
    public function prePersist(LifecycleEventArgs $event): void
    {
        $field = $event->getObject();
        if (!$field instanceof CustomFormField || 0.0 !== $field->getPosition()) {
            return;
        }
        $field->setPosition((float) max(1, $field->getCustomForm()->getFields()->count()));
    }
}
