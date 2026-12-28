<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Doctrine\EventSubscriber;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\Persistence\Event\LifecycleEventArgs;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;

/**
 * Puts a new custom form field after the last one, unless its position was set before. Stateless: the position is
 * read from the fields of its custom form, which already hold the new field (at position 0).
 *
 * A deleted field leaves the webhook field mapping of its custom form, whatever the path (explicit or orphan removal):
 * a future field of the same name must not inherit it.
 */
#[AsDoctrineListener('prePersist')]
#[AsDoctrineListener('onFlush')]
final readonly class CustomFormFieldLifeCycleSubscriber
{
    public function prePersist(LifecycleEventArgs $event): void
    {
        $field = $event->getObject();
        if (!$field instanceof CustomFormField || 0.0 !== $field->getPosition()) {
            return;
        }
        // After the last position, not the field count: positions keep gaps once a field is deleted.
        $lastPosition = 0.0;
        foreach ($field->getCustomForm()->getFields() as $sibling) {
            $lastPosition = max($lastPosition, $sibling->getPosition());
        }
        $field->setPosition($lastPosition + 1);
    }

    /**
     * On flush, not on preRemove: orphan removals are scheduled after the change sets are computed.
     */
    public function onFlush(OnFlushEventArgs $event): void
    {
        $manager = $event->getObjectManager();
        $unitOfWork = $manager->getUnitOfWork();
        foreach ($unitOfWork->getScheduledEntityDeletions() as $field) {
            if (!$field instanceof CustomFormField) {
                continue;
            }
            $customForm = $field->getCustomForm();
            $mapping = $customForm->getWebhookFieldMapping();
            if (
                null === $mapping
                || !\array_key_exists($field->getName(), $mapping)
                || $unitOfWork->isScheduledForDelete($customForm)
            ) {
                continue;
            }
            unset($mapping[$field->getName()]);
            $customForm->setWebhookFieldMapping($mapping);
            $unitOfWork->recomputeSingleEntityChangeSet($manager->getClassMetadata(CustomForm::class), $customForm);
        }
    }
}
