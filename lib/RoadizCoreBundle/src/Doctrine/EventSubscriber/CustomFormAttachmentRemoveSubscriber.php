<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Doctrine\EventSubscriber;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\ORM\Events;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use RZ\Roadiz\CoreBundle\Entity\CustomFormFieldAttribute;
use RZ\Roadiz\Documents\Events\DocumentDeletedEvent;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Deleting a custom form answer or field (or a whole custom form, by cascade)
 * also deletes the private documents attached to it, like custom-form-answer:prune.
 * Public documents may be used elsewhere: they are kept.
 */
#[AsDoctrineListener(event: Events::preRemove)]
final readonly class CustomFormAttachmentRemoveSubscriber
{
    public function __construct(private EventDispatcherInterface $eventDispatcher)
    {
    }

    public function preRemove(PreRemoveEventArgs $args): void
    {
        $entity = $args->getObject();
        $attributes = match (true) {
            $entity instanceof CustomFormAnswer => $entity->getAnswerFields(),
            $entity instanceof CustomFormField => $entity->getCustomFormFieldAttribute(),
            default => [],
        };
        $entityManager = $args->getObjectManager();

        /** @var CustomFormFieldAttribute $attribute */
        foreach ($attributes as $attribute) {
            foreach ($attribute->getDocuments() as $document) {
                if (!$document->isPrivate() || $entityManager->getUnitOfWork()->isScheduledForDelete($document)) {
                    continue;
                }
                $this->eventDispatcher->dispatch(new DocumentDeletedEvent($document));
                $entityManager->remove($document);
            }
        }
    }
}
