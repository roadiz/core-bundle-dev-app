<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Doctrine\EventSubscriber;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\Persistence\Event\LifecycleEventArgs;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use RZ\Roadiz\CoreBundle\EntityHandler\CustomFormFieldHandler;

#[AsDoctrineListener('prePersist')]
#[AsDoctrineListener('onFlush')]
final readonly class CustomFormFieldLifeCycleSubscriber
{
    public function __construct(private CustomFormFieldHandler $customFormFieldHandler)
    {
    }

    public function prePersist(LifecycleEventArgs $event): void
    {
        $field = $event->getObject();
        if ($field instanceof CustomFormField) {
            /*
             * Automatically set position only if not manually set before.
             */
            if (0.0 === $field->getPosition()) {
                /*
                 * Put the new field after the last one of its custom form. Its own position (0) never wins.
                 */
                $this->customFormFieldHandler->setCustomFormField($field);
                $field->setPosition($this->customFormFieldHandler->cleanPositions(false));
            }
        }
    }

    /**
     * A deleted field must leave the webhook mapping: its key would otherwise bind to a future field of the same name.
     * Done on flush, not on preRemove: fields removed as orphans (CustomForm::removeField()) are removed after the
     * change sets are computed.
     */
    public function onFlush(OnFlushEventArgs $args): void
    {
        $em = $args->getObjectManager();
        $uow = $em->getUnitOfWork();
        foreach ($uow->getScheduledEntityDeletions() as $field) {
            if (!$field instanceof CustomFormField) {
                continue;
            }
            $customForm = $field->getCustomForm();
            $mapping = $customForm->getWebhookFieldMapping();
            if (
                null === $mapping
                || !\array_key_exists($field->getName(), $mapping)
                || $uow->isScheduledForDelete($customForm)
            ) {
                continue;
            }
            unset($mapping[$field->getName()]);
            $customForm->setWebhookFieldMapping($mapping);
            $uow->recomputeSingleEntityChangeSet($em->getClassMetadata(CustomForm::class), $customForm);
        }
    }
}
