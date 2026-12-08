<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Form;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\TagTranslation;
use RZ\Roadiz\CoreBundle\Entity\TagTranslationDocuments;
use RZ\Roadiz\CoreBundle\Form\DataTransformer\TagTranslationDocumentsTransformer;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\DocumentVoter;
use RZ\Roadiz\CoreBundle\Tag\TagManager;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * @deprecated since 2.8, will be removed in 3.0, bind a TagTranslationInput with DocumentCollectionType and save it with
 *             TagManager::updateTranslation() instead
 */
final class TagTranslationDocumentType extends AbstractType
{
    public function __construct(
        private readonly ManagerRegistry $managerRegistry,
        private readonly AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        trigger_deprecation('roadiz/core-bundle', '2.8', 'Class "%s" is deprecated, use "%s" with "%s::updateTranslation()" instead.', self::class, DocumentCollectionType::class, TagManager::class);
        $builder->addEventListener(
            FormEvents::POST_SUBMIT,
            $this->onPostSubmit(...)
        );
        $builder->addModelTransformer(new TagTranslationDocumentsTransformer(
            $this->managerRegistry->getManagerForClass(TagTranslationDocuments::class) ?? throw new \RuntimeException('No manager found for TagTranslationDocuments class.'),
            $options['tagTranslation']
        ));
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'required' => false,
            'allow_add' => true,
            'allow_delete' => true,
            'class' => TagTranslationDocuments::class,
        ]);

        $resolver->setRequired('tagTranslation');
        $resolver->setAllowedTypes('tagTranslation', [TagTranslation::class]);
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
        /** @var TagTranslation $tagTranslation */
        $tagTranslation = $event->getForm()->getConfig()->getOption('tagTranslation');
        // New documents must be attachable by the user, existing ones are kept as is.
        $existingDocuments = $tagTranslation->getDocuments();
        /** @var TagTranslationDocuments $tagTranslationDocument */
        foreach ($event->getForm()->getData() ?? [] as $tagTranslationDocument) {
            $document = $tagTranslationDocument->getDocument();
            if (!\in_array($document, $existingDocuments, true) && !$this->authorizationChecker->isGranted(DocumentVoter::ATTACH, $document)) {
                throw new AccessDeniedException('Document #'.$document->getId().' cannot be attached.');
            }
        }

        if ($event->getForm()->getConfig()->getOption('tagTranslation') instanceof TagTranslation) {
            $qb = $this->managerRegistry
                ->getRepository(TagTranslationDocuments::class)
                ->createQueryBuilder('ttd');
            $qb->delete()
                ->andWhere($qb->expr()->eq('ttd.tagTranslation', ':tagTranslation'))
                ->setParameter(
                    ':tagTranslation',
                    $event->getForm()->getConfig()->getOption('tagTranslation')
                );
            $qb->getQuery()->execute();
        }
    }
}
