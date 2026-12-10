<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Form;

use RZ\Roadiz\CoreBundle\CustomForm\CustomFormFieldTranslationInput;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use RZ\Roadiz\CoreBundle\Form\MarkdownType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Binds a CustomFormFieldTranslationInput, validated and saved by CustomFormManager. Empty values fall back to the
 * field ones, shown as placeholders. Choice labels are only asked for the choices of an enumeration field.
 */
final class CustomFormFieldTranslationType extends AbstractType
{
    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var CustomFormField $field */
        $field = $options['field'];
        $builder->add('label', TextType::class, [
            'label' => 'label',
            'required' => false,
            'attr' => ['placeholder' => $field->getLabel()],
        ])
            ->add('description', MarkdownType::class, [
                'label' => 'description',
                'required' => false,
            ])
            ->add('placeholder', TextType::class, [
                'label' => 'placeholder',
                'required' => false,
                'attr' => ['placeholder' => $field->getPlaceholder()],
            ]);

        $choices = $field->isEnum() || $field->isMultiple() ? $field->getDefaultValuesAsArray() : [];
        if ([] !== $choices) {
            $builder->add('choiceLabels', TranslatedLabelsType::class, [
                'label' => 'customFormField.translation.choiceLabels',
                'keys' => $choices,
            ]);
        }
    }

    #[\Override]
    public function getBlockPrefix(): string
    {
        return 'customformfield_translation';
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'label' => false,
            'data_class' => CustomFormFieldTranslationInput::class,
        ]);
        $resolver->setRequired('field');
        $resolver->setAllowedTypes('field', CustomFormField::class);
    }
}
