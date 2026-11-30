<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Doctrine\EventSubscriber;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\ORM\Events;
use RZ\Roadiz\CoreBundle\CustomForm\CustomFormAttachmentRemover;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use RZ\Roadiz\CoreBundle\Entity\CustomFormFieldAttribute;

/**
 * Deleting a custom form answer or field (or a whole custom form, by cascade)
 * also deletes the private documents attached to it, with their thumbnails, when
 * nothing else uses them. Public documents may be used elsewhere: they are kept.
 */
#[AsDoctrineListener(event: Events::preRemove)]
final readonly class CustomFormAttachmentRemoveSubscriber
{
    public function __construct(private CustomFormAttachmentRemover $attachmentRemover)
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
        $unitOfWork = $entityManager->getUnitOfWork();
        // Answer attributes are removed by cascade, field attributes by the database.
        $isAttributeDeleted = fn (CustomFormFieldAttribute $attribute): bool => $attribute->getCustomFormAnswer() === $entity
            || $attribute->getCustomFormField() === $entity
            || $unitOfWork->isScheduledForDelete($attribute);

        /** @var CustomFormFieldAttribute $attribute */
        foreach ($attributes as $attribute) {
            foreach ($attribute->getDocuments() as $document) {
                if ($document->isPrivate()) {
                    $this->attachmentRemover->remove($document, $isAttributeDeleted, $entityManager);
                }
            }
        }
    }
}
