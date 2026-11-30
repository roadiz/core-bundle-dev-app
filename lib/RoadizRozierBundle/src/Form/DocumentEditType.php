<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Form;

use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Form\Constraint\UniqueFilename;
use RZ\Roadiz\CoreBundle\Form\DocumentCollectionType;
use RZ\Roadiz\Documents\UrlGenerators\DocumentUrlGeneratorInterface;
use RZ\Roadiz\Utils\StringHandler;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ColorType;
use Symfony\Component\Form\Extension\Core\Type\DateTimeType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Constraints\LessThanOrEqual;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\Regex;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

final class DocumentEditType extends AbstractType
{
    public function __construct(
        private readonly Security $security,
        private readonly DocumentUrlGeneratorInterface $documentUrlGenerator,
        #[Autowire(param: 'security.role_hierarchy.roles')]
        private readonly array $rolesHierarchy = [],
    ) {
    }

    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var Document $document */
        $document = $builder->getData();
        $builder->add('referer', HiddenType::class, [
            'data' => $options['referer'],
            'mapped' => false,
        ]);

        if ($document->isLocal()) {
            $extension = strtolower(pathinfo($document->getFilename(), PATHINFO_EXTENSION));
            $builder->add('filename', TextType::class, [
                'label' => 'filename',
                'empty_data' => '',
                'constraints' => [
                    new NotNull(),
                    new NotBlank(),
                    new Regex([
                        'pattern' => '/\.[a-z0-9]+$/i',
                        'htmlPattern' => '.[a-z0-9]+$',
                        'message' => 'value_is_not_a_valid_filename',
                    ]),
                    new UniqueFilename([
                        'document' => $document,
                    ]),
                    // Renaming must not change how the stored file is served.
                    new Callback(static function (mixed $value, ExecutionContextInterface $context) use ($extension): void {
                        if (\is_string($value) && strtolower(pathinfo(StringHandler::cleanForFilename($value), PATHINFO_EXTENSION)) !== $extension) {
                            $context->buildViolation('filename.extensionCannotChange')
                                ->setParameter('%extension%', $extension)
                                ->addViolation();
                        }
                    }),
                ],
            ])
                // MIME type comes from the uploaded file, it cannot be edited by hand.
                ->add('mimeType', TextType::class, [
                    'label' => 'document.mimeType',
                    'required' => false,
                    'disabled' => true,
                ])
                ->add('private', CheckboxType::class, [
                    'label' => 'private',
                    'help' => 'document.private.help',
                    'required' => false,
                    'disabled' => !$this->canChangePrivacy(),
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
                'attr' => [
                    'class' => 'rz-fieldset',
                ],
            ])
            ->add('imageAverageColor', ColorType::class, [
                'label' => 'document.imageAverageColor',
                'help' => 'document.imageAverageColor.help',
                'required' => false,
                'html5' => true,
            ])
        ;

        if ($document->isImage() || $document->isVideo() || $document->isEmbed()) {
            $builder->add('imageWidth', NumberType::class, [
                'label' => 'document.width',
                'required' => false,
            ]);
            $builder->add('imageHeight', NumberType::class, [
                'label' => 'document.height',
                'required' => false,
            ]);
        }

        if ($document->isAudio() || $document->isVideo() || $document->isEmbed()) {
            $builder->add('mediaDuration', NumberType::class, [
                'label' => 'document.duration',
                'required' => false,
            ]);
        }

        if (!$document->isPrivate() && $document->isProcessable()) {
            $builder->add('imageAlignment', DocumentAlignmentType::class, [
                'label' => 'document.imageAlignment',
                'required' => false,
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
                'attr' => [
                    'no-field-group' => true,
                ],
            ]);
        }

        $builder->add('folders', FolderCollectionType::class, [
            'label' => 'folders',
            'multiple' => true,
            'required' => false,
            'attr' => [
                'no-field-group' => true,
            ],
        ]);

        if ($this->security->isGranted('ROLE_ACCESS_DOCUMENTS_CREATION_DATE')) {
            $builder->add('createdAt', DateTimeType::class, [
                'label' => 'createdAt',
                'help' => 'document.createdAt.help',
                'required' => false,
                'html5' => true,
                'placeholder' => [
                    'hour' => 'hour',
                    'minute' => 'minute',
                ],
                'constraints' => [
                    new LessThanOrEqual($builder->getData()->getUpdatedAt()),
                    new LessThanOrEqual('now'),
                ],
            ]);
        }
    }

    /**
     * Changing privacy moves the stored file between private and public storages: it requires
     * ROLE_ACCESS_DOCUMENTS_PRIVACY, unless the role hierarchy does not declare this role yet.
     */
    private function canChangePrivacy(): bool
    {
        $role = 'ROLE_ACCESS_DOCUMENTS_PRIVACY';
        $declared = \array_key_exists($role, $this->rolesHierarchy)
            || \in_array($role, array_merge(...array_values($this->rolesHierarchy)), true);

        return !$declared || $this->security->isGranted($role);
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Document::class,
            'attr' => [
                'class' => 'rz-form__field-list',
            ],
        ]);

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
