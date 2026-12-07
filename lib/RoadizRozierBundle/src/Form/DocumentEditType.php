<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Form;

use Doctrine\Common\Collections\Collection;
use RZ\Roadiz\CoreBundle\Document\DocumentUpdateInput;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Form\DocumentCollectionType;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\DocumentVoter;
use RZ\Roadiz\Documents\UrlGenerators\DocumentUrlGeneratorInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ColorType;
use Symfony\Component\Form\Extension\Core\Type\DateTimeType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\File;

/**
 * Binds a DocumentUpdateInput, validated by DocumentUpdater, for the document given in the "document" option.
 */
final class DocumentEditType extends AbstractType
{
    public function __construct(
        private readonly Security $security,
        private readonly DocumentUrlGeneratorInterface $documentUrlGenerator,
    ) {
    }

    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var Document $document */
        $document = $options['document'];
        $builder->add('referer', HiddenType::class, [
            'data' => $options['referer'],
            'mapped' => false,
        ]);

        if ($document->isLocal()) {
            $builder->add('filename', TextType::class, [
                'label' => 'filename',
                'empty_data' => '',
            ])
                // MIME type comes from the uploaded file, it cannot be edited by hand.
                ->add('mimeType', TextType::class, [
                    'label' => 'document.mimeType',
                    'required' => false,
                    'disabled' => true,
                    'mapped' => false,
                    'data' => $document->getMimeType(),
                ])
                ->add('private', CheckboxType::class, [
                    'label' => 'private',
                    'help' => 'document.private.help',
                    'required' => false,
                    'disabled' => !$this->security->isGranted(DocumentVoter::TOGGLE_PRIVATE, $document),
                ])
            ;
        }

        $builder->add('newDocument', FileType::class, [
            'label' => 'overwrite.document',
            'required' => false,
            'mapped' => false,
            'constraints' => [
                new File(),
            ],
        ])
            ->add('embed', DocumentEmbedType::class, [
                'label' => 'document.embed',
                'required' => false,
                'inherit_data' => true,
                'document_platforms' => $options['document_platforms'],
            ])
            ->add('imageAverageColor', ColorType::class, [
                'label' => 'document.imageAverageColor',
                'help' => 'document.imageAverageColor.help',
                'required' => false,
                'html5' => true,
            ])
        ;

        if ($document->isImage() || $document->isVideo() || $document->isEmbed()) {
            $builder->add('imageWidth', IntegerType::class, [
                'label' => 'document.width',
                'required' => false,
            ]);
            $builder->add('imageHeight', IntegerType::class, [
                'label' => 'document.height',
                'required' => false,
            ]);
        }

        if ($document->isAudio() || $document->isVideo() || $document->isEmbed()) {
            $builder->add('mediaDuration', IntegerType::class, [
                'label' => 'document.duration',
                'required' => false,
            ]);
        }

        if (!$document->isPrivate() && $document->isProcessable()) {
            $builder->add('imageAlignment', DocumentAlignmentType::class, [
                'label' => 'document.imageAlignment',
                'required' => false,
                'data_class' => DocumentUpdateInput::class,
                'attr' => [
                    'image-path' => $this->documentUrlGenerator->setDocument($document)->setOptions([
                        'width' => 800,
                        'height' => 800,
                    ])->getUrl(),
                    'image-width' => $document->getImageWidth(),
                    'image-height' => $document->getImageHeight(),
                ],
            ]);
        }

        /*
         * Display thumbnails only if current Document is original.
         */
        if (null === $document->getOriginal()) {
            $builder->add('thumbnails', DocumentCollectionType::class, [
                'label' => 'document.thumbnails',
                'multiple' => true,
                'required' => false,
            ]);
            $builder->get('thumbnails')->addModelTransformer(self::listTransformer());
        }

        $builder->add('folders', FolderCollectionType::class, [
            'label' => 'folders',
            'multiple' => true,
            'required' => false,
        ]);
        $builder->get('folders')->addModelTransformer(self::listTransformer());

        if ($this->security->isGranted(DocumentVoter::EDIT_CREATION_DATE, $document)) {
            $builder->add('createdAt', DateTimeType::class, [
                'label' => 'createdAt',
                'help' => 'document.createdAt.help',
                'required' => false,
                'attr' => [
                    'class' => 'rz-datetime-field',
                ],
                'date_widget' => 'single_text',
                'date_format' => 'yyyy-MM-dd',
                'placeholder' => [
                    'hour' => 'hour',
                    'minute' => 'minute',
                ],
            ]);
        }
    }

    /**
     * The input holds lists, the collection fields return collections.
     */
    private static function listTransformer(): CallbackTransformer
    {
        return new CallbackTransformer(
            fn (mixed $list): mixed => $list,
            fn (mixed $collection): array => array_values($collection instanceof Collection ? $collection->toArray() : (array) $collection),
        );
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => DocumentUpdateInput::class,
        ]);

        $resolver->setRequired('document');
        $resolver->setAllowedTypes('document', [Document::class]);

        $resolver->setRequired('referer');
        $resolver->setAllowedTypes('referer', ['null', 'string']);

        $resolver->setRequired('document_platforms');
        $resolver->setAllowedTypes('document_platforms', ['array']);
    }

    #[\Override]
    public function getBlockPrefix(): string
    {
        return 'document_edit';
    }
}
