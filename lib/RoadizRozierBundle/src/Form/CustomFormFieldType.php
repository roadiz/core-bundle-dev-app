<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Form;

use RZ\Roadiz\CoreBundle\CustomForm\CustomFormFieldInput;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\CoreBundle\Form\DataListTextType;
use RZ\Roadiz\CoreBundle\Form\MarkdownType;
use RZ\Roadiz\CoreBundle\Repository\CustomFormFieldRepository;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Binds a CustomFormFieldInput, validated and saved by CustomFormManager. Group names are suggested from the
 * customForm option. The fieldName option, when set, shows the technical name read-only: it is left unchanged.
 */
final class CustomFormFieldType extends AbstractType
{
    public function __construct(
        private readonly CustomFormFieldRepository $customFormFieldRepository,
    ) {
    }

    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        if ('' !== $options['fieldName']) {
            $builder->add('name', TextType::class, [
                'label' => 'name',
                'help' => 'customFormField.name.help',
                'data' => $options['fieldName'],
                'mapped' => false,
                'disabled' => true,
                'required' => false,
            ]);
        }
        $builder->add('label', TextType::class, [
            'label' => 'label',
            'empty_data' => '',
        ])
            ->add('description', MarkdownType::class, [
                'label' => 'description',
                'required' => false,
            ])
            ->add('placeholder', TextType::class, [
                'label' => 'placeholder',
                'required' => false,
                'help' => 'label_for_field_with_empty_data',
            ])
            ->add('type', EnumType::class, [
                'label' => 'type',
                'required' => true,
                'class' => FieldType::class,
                'choice_label' => fn (FieldType $fieldType) => $fieldType->toHuman(),
                'choice_filter' => fn (FieldType $fieldType) => \in_array($fieldType, CustomFormField::$availableTypes),
            ])
            ->add('required', CheckboxType::class, [
                'label' => 'required',
                'required' => false,
                'help' => 'make_this_field_mandatory_for_users',
            ])
            ->add('expanded', CheckboxType::class, [
                'label' => 'expanded',
                'help' => 'use_checkboxes_or_radio_buttons_instead_of_select_box',
                'required' => false,
            ])
            ->add(
                'defaultValues',
                TextareaType::class,
                [
                    'label' => 'customFormField.defaultValues',
                    'required' => false,
                    'attr' => [
                        'placeholder' => 'enter_values_comma_separated',
                    ],
                ]
            )
            ->add('groupName', DataListTextType::class, [
                'label' => 'groupName',
                'required' => false,
                'help' => 'use_the_same_group_names_over_fields_to_gather_them_in_tabs',
                'list' => null !== $options['customForm']
                    ? $this->customFormFieldRepository->findDistinctGroupNamesInCustomForm($options['customForm'])
                    : [],
                'listName' => 'group-names',
                'attr' => [
                    'autocomplete' => 'off',
                ],
            ])
            ->add('autocomplete', ChoiceType::class, [
                'label' => 'customForm.autocomplete',
                'help' => 'customForm.autocomplete.help',
                'choices' => [
                    'off',
                    'name',
                    'honorific-prefix',
                    'honorific-suffix',
                    'given-name',
                    'additional-name',
                    'family-name',
                    'nickname',
                    'email',
                    'username',
                    'organization-title',
                    'organization',
                    'street-address',
                    'country',
                    'country-name',
                    'postal-code',
                    'bday',
                    'bday-day',
                    'bday-month',
                    'bday-year',
                    'sex',
                    'tel',
                    'tel-national',
                    'url',
                    'photo',
                ],
                'placeholder' => 'autocomplete.no_autocomplete',
                'choice_label' => fn ($choice, $key, $value) => 'autocomplete.'.$value,
                'required' => false,
            ]);
    }

    #[\Override]
    public function getBlockPrefix(): string
    {
        return 'customformfield';
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'label' => false,
            'fieldName' => '',
            'customForm' => null,
            'data_class' => CustomFormFieldInput::class,
            'attr' => [
                'class' => 'uk-form custom-form-field-form',
            ],
        ]);
        $resolver->setAllowedTypes('customForm', ['null', CustomForm::class]);
        $resolver->setAllowedTypes('fieldName', 'string');
    }
}
