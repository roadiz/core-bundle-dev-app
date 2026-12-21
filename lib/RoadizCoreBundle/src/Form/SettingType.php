<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Form;

use RZ\Roadiz\CoreBundle\Entity\Setting;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\CoreBundle\Setting\SettingInput;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Constraints\Type;

/**
 * Edits a Setting or, with the "data_class" option set to SettingInput, a SettingInput. A SettingInput document value
 * is an unmapped file field: an empty field keeps the current document. A SettingInput secret value is an unmapped,
 * always empty password field: an empty field keeps the current value (cleared by SettingManager when "secret" is
 * unticked).
 */
final class SettingType extends AbstractType
{
    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        if (false === $options['shortEdit']) {
            $builder
                ->add('name', TextType::class, [
                    'empty_data' => '',
                    'label' => 'name',
                ])
                ->add('description', MarkdownType::class, [
                    'label' => 'description',
                    'required' => false,
                ])
                ->add('visible', CheckboxType::class, [
                    'label' => 'visible',
                    'required' => false,
                ])
                ->add('secret', CheckboxType::class, [
                    'label' => 'setting.secret',
                    'help' => 'setting.secret.help',
                    'required' => false,
                ])
                ->add('type', EnumType::class, [
                    'label' => 'type',
                    'required' => true,
                    'class' => FieldType::class,
                    'choice_label' => fn (FieldType $fieldType) => $fieldType->toHuman(),
                    'choice_filter' => fn (FieldType $fieldType) => \in_array($fieldType, Setting::$availableTypes),
                ])
                ->add('settingGroup', SettingGroupType::class, [
                    'label' => 'setting.group',
                    'required' => false,
                ])
                ->add('defaultValues', TextType::class, [
                    'label' => 'defaultValues',
                    'attr' => [
                        'placeholder' => 'enter_values_comma_separated',
                    ],
                    'required' => false,
                ])
            ;
        }

        $builder->addEventListener(FormEvents::PRE_SET_DATA, function (FormEvent $event) use ($options) {
            $data = $event->getData();
            $form = $event->getForm();
            $label = (!$options['shortEdit']) ? 'value' : false;

            if ($data instanceof SettingInput && FieldType::DOCUMENTS_T === $data->type) {
                // The current document is not a file: the field only takes a new file, uploaded by the caller.
                $form->add('value', FileType::class, [
                    'label' => $label,
                    'required' => false,
                    'mapped' => false,
                ]);
                if (!$options['shortEdit'] && null !== $data->value && '' !== $data->value) {
                    $form->add('removeDocument', CheckboxType::class, [
                        'label' => 'settings.remove_document',
                        'required' => false,
                        'mapped' => false,
                    ]);
                }
            } elseif ($data instanceof SettingInput && $data->secret) {
                // The current value is never rendered back.
                $form->add('value', PasswordType::class, [
                    'label' => $label,
                    'required' => false,
                    'mapped' => false,
                    'attr' => ['autocomplete' => 'new-password', 'placeholder' => 'setting.secret.placeholder'],
                ]);
            } elseif ($data instanceof Setting && $data->isDocuments()) {
                $form->add('value', SettingDocumentType::class, [
                    'label' => $label,
                    'required' => false,
                ]);
            } elseif ($data instanceof Setting || $data instanceof SettingInput) {
                $type = $data instanceof Setting ? $data->getType() : $data->type;
                $defaultValues = $data instanceof Setting ? $data->getDefaultValues() : $data->defaultValues;
                $form->add(
                    'value',
                    $type->toFormType(),
                    $this->getFormOptionsForSetting($type, $defaultValues, $options['shortEdit'])
                );
            } else {
                $form->add('value', TextType::class, [
                    'label' => 'value',
                    'required' => false,
                ]);
            }
        });
        $builder->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event): void {
            $form = $event->getForm();
            $input = $event->getData();
            if (!$input instanceof SettingInput) {
                return;
            }
            if ($form->has('removeDocument') && true === $form->get('removeDocument')->getData()) {
                $input->value = null;
                $input->valueGiven = true;
            }
            $value = $form->get('value');
            if ($value->getConfig()->getType()->getInnerType() instanceof PasswordType && '' !== (string) $value->getData()) {
                $input->value = $value->getData();
                $input->valueGiven = true;
            }
        });
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefault('data_class', Setting::class);
        $resolver->setDefault('shortEdit', false);
        $resolver->setAllowedTypes('shortEdit', ['boolean']);
    }

    private function getFormOptionsForSetting(FieldType $type, ?string $defaultValues, bool $shortEdit = false): array
    {
        $label = (!$shortEdit) ? 'value' : false;

        switch ($type) {
            case FieldType::ENUM_T:
            case FieldType::MULTIPLE_T:
                $values = explode(',', $defaultValues ?? '');
                $values = array_map(fn ($item) => trim((string) $item), $values);

                return [
                    'label' => $label,
                    'placeholder' => 'choose.value',
                    'required' => false,
                    'choices' => array_combine($values, $values),
                    'multiple' => FieldType::MULTIPLE_T === $type,
                ];
            case FieldType::EMAIL_T:
                return [
                    'label' => $label,
                    'required' => false,
                    'constraints' => [
                        new Email(),
                    ],
                ];
            case FieldType::DATETIME_T:
                return [
                    'placeholder' => [
                        'hour' => 'hour',
                        'minute' => 'minute',
                    ],
                    'date_widget' => 'single_text',
                    'date_format' => 'yyyy-MM-dd',
                    'attr' => [
                        'class' => 'rz-datetime-field',
                    ],
                    'label' => $label,
                    'years' => range((int) date('Y') - 10, (int) date('Y') + 10),
                    'required' => false,
                ];
            case FieldType::INTEGER_T:
                return [
                    'label' => $label,
                    'required' => false,
                    'constraints' => [
                        new Type('integer'),
                    ],
                ];
            case FieldType::DECIMAL_T:
                return [
                    'label' => $label,
                    'required' => false,
                    'constraints' => [
                        new Type('double'),
                    ],
                ];
            default:
                return [
                    'label' => $label,
                    'required' => false,
                ];
        }
    }
}
