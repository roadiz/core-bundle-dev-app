<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Form;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Attribute\AttributeManager;
use RZ\Roadiz\CoreBundle\Entity\Attribute;
use RZ\Roadiz\CoreBundle\Entity\AttributeDocuments;
use RZ\Roadiz\CoreBundle\Form\DataTransformer\AttributeDocumentsTransformer;
use RZ\Roadiz\CoreBundle\Model\AttributeInterface;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\DocumentVoter;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * @deprecated since 2.8, will be removed in 3.0, bind an AttributeInput with DocumentCollectionType and save it with
 *             AttributeManager::update() instead
 */
final class AttributeDocumentType extends AbstractType
{
    public function __construct(
        private readonly ManagerRegistry $managerRegistry,
        private readonly AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        trigger_deprecation('roadiz/core-bundle', '2.8', 'Class "%s" is deprecated, use "%s" with "%s::update()" instead.', self::class, DocumentCollectionType::class, AttributeManager::class);
        $builder->addEventListener(
            FormEvents::POST_SUBMIT,
            $this->onPostSubmit(...)
        );
        $builder->addModelTransformer(new AttributeDocumentsTransformer(
            $this->managerRegistry,
            $options['attribute']
        ));
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'required' => false,
            'allow_add' => true,
            'allow_delete' => true,
            'class' => AttributeDocuments::class,
        ]);

        $resolver->setRequired('attribute');
        $resolver->setAllowedTypes('attribute', [AttributeInterface::class]);
    }

    #[\Override]
    public function getBlockPrefix(): string
    {
        return 'documents';
    }

    #[\Override]
    public function getParent(): string
    {
        return CollectionType::class;
    }

    /**
     * Delete existing document association.
     */
    public function onPostSubmit(FormEvent $event): void
    {
        /** @var AttributeInterface $attribute */
        $attribute = $event->getForm()->getConfig()->getOption('attribute');
        // New documents must be attachable by the user, existing ones are kept as is.
        $existingDocuments = $attribute->getDocuments();
        /** @var AttributeDocuments $attributeDocument */
        foreach ($event->getForm()->getData() ?? [] as $attributeDocument) {
            $document = $attributeDocument->getDocument();
            if (!$existingDocuments->contains($document) && !$this->authorizationChecker->isGranted(DocumentVoter::ATTACH, $document)) {
                throw new AccessDeniedException('Document #'.$document->getId().' cannot be attached.');
            }
        }

        if ($event->getForm()->getConfig()->getOption('attribute') instanceof AttributeInterface) {
            /** @var AttributeInterface $attribute */
            $attribute = $event->getForm()->getConfig()->getOption('attribute');

            if ($attribute instanceof Attribute && $attribute->getId()) {
                $qb = $this->managerRegistry->getRepository(AttributeDocuments::class)
                    ->createQueryBuilder('ad');
                $qb->delete()
                    ->andWhere($qb->expr()->eq('ad.attribute', ':attribute'))
                    ->setParameter(':attribute', $attribute);
                $qb->getQuery()->execute();
            }
        }
    }
}
