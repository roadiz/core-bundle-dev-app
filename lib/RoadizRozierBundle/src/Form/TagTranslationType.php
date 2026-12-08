<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Form;

use Doctrine\Common\Collections\Collection;
use RZ\Roadiz\CoreBundle\Form\DocumentCollectionType;
use RZ\Roadiz\CoreBundle\Form\MarkdownType;
use RZ\Roadiz\CoreBundle\Tag\TagTranslationInput;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Binds a TagTranslationInput, validated by TagManager.
 */
class TagTranslationType extends AbstractType
{
    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('name', TextType::class, [
            'label' => 'name',
            'empty_data' => '',
        ])
            ->add('description', MarkdownType::class, [
                'label' => 'description',
                'required' => false,
            ])
            ->add('tagTranslationDocuments', DocumentCollectionType::class, [
                'label' => 'documents',
                'required' => false,
                'property_path' => 'documents',
            ])
        ;
        // The input holds a list, the collection field returns a collection.
        $builder->get('tagTranslationDocuments')->addModelTransformer(new CallbackTransformer(
            fn (mixed $list): mixed => $list,
            fn (mixed $collection): array => array_values($collection instanceof Collection ? $collection->toArray() : (array) $collection),
        ));
    }

    #[\Override]
    public function getBlockPrefix(): string
    {
        return 'tag_translation';
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'label' => false,
            'tagName' => '',
            'data_class' => TagTranslationInput::class,
            'attr' => [
                'class' => 'uk-form tag-translation-form',
            ],
        ]);
        $resolver->setAllowedTypes('tagName', 'string');
    }
}
