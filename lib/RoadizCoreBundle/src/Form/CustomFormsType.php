<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Form;

use RZ\Roadiz\Core\AbstractEntities\TranslationInterface;
use RZ\Roadiz\CoreBundle\Captcha\CaptchaServiceInterface;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\Utils\StringHandler;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\DateTimeType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\All;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Constraints\NotBlank;

final class CustomFormsType extends AbstractType
{
    public function __construct(
        private readonly CaptchaServiceInterface $captchaService,
    ) {
    }

    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $fieldsArray = $this->getFieldsByGroups($options);

        /** @var CustomFormField|array $field */
        foreach ($fieldsArray as $group => $field) {
            if ($field instanceof CustomFormField) {
                $this->addSingleField($builder, $field, $options);
            } elseif (is_array($field)) {
                $groupCanonical = StringHandler::slugify($group);
                $subBuilder = $builder->create($groupCanonical, FormType::class, [
                    'label' => $options['customForm']->getGroupLabelFor((string) $group, $options['translation']),
                    'inherit_data' => true,
                    'attr' => [
                        'data-group-wrapper' => $groupCanonical,
                    ],
                ]);
                /** @var CustomFormField $subfield */
                foreach ($field as $subfield) {
                    $this->addSingleField($subBuilder, $subfield, $options);
                }
                $builder->add($subBuilder);
            }
        }

        if ($this->captchaService->isEnabled()) {
            $builder->add($this->captchaService->getFieldName(), CaptchaType::class);
        }
    }

    protected function getFieldsByGroups(array $options): array
    {
        $fieldsArray = [];
        $fields = $options['customForm']->getFields();

        /** @var CustomFormField $field */
        foreach ($fields as $field) {
            $groupName = $field->getGroupName();
            if (\is_string($groupName) && '' !== $groupName) {
                if (!isset($fieldsArray[$groupName]) || !\is_array($fieldsArray[$groupName])) {
                    $fieldsArray[$groupName] = [];
                }
                $fieldsArray[$groupName][] = $field;
            } else {
                $fieldsArray[] = $field;
            }
        }

        return $fieldsArray;
    }

    /**
     * @return $this
     */
    protected function addSingleField(FormBuilderInterface $builder, CustomFormField $field, array $formOptions): static
    {
        $builder->add(
            $field->getName(),
            $this->getTypeForField($field),
            $this->getOptionsForField($field, $formOptions)
        );

        return $this;
    }

    /**
     * @return class-string<AbstractType>
     */
    protected function getTypeForField(CustomFormField $field): string
    {
        return $field->getType()->toFormType();
    }

    /**
     * @return array<string, mixed>
     */
    protected function getOptionsForField(CustomFormField $field, array $formOptions): array
    {
        $translation = $formOptions['translation'] ?? null;
        $placeholder = $field->getPlaceholderFor($translation);
        $option = [
            'label' => $field->getLabelFor($translation),
            'help' => $field->getDescriptionFor($translation),
            'attr' => [
                // The default translation group name: a technical key for front-ends.
                'data-group' => $field->getGroupName(),
            ],
        ];

        if (!empty($placeholder)) {
            $option['attr']['placeholder'] = $placeholder;
        }

        if (null !== $field->getAutocomplete()) {
            $option['attr']['autocomplete'] = $field->getAutocomplete();
        }

        if ($field->isRequired()) {
            $option['required'] = true;
            $option['constraints'] = [
                new NotBlank(),
            ];
        } else {
            $option['required'] = false;
        }

        switch ($field->getType()) {
            case FieldType::DATETIME_T:
                $option['widget'] = 'single_text';
                $option['format'] = DateTimeType::HTML5_FORMAT;
                break;
            case FieldType::DATE_T:
                $option['widget'] = 'single_text';
                $option['format'] = DateType::HTML5_FORMAT;
                break;
            case FieldType::ENUM_T:
                if (!empty($placeholder)) {
                    $option['placeholder'] = $placeholder;
                }
                $option['choices'] = $this->getChoices($field, $translation);
                $option['expanded'] = $field->isExpanded();

                if ($formOptions['forceExpanded']) {
                    $option['expanded'] = true;
                }
                if (false === $field->isRequired()) {
                    $option['placeholder'] = 'none';
                }
                break;
            case FieldType::MULTIPLE_T:
                if (!empty($placeholder)) {
                    $option['placeholder'] = $placeholder;
                }
                $option['choices'] = $this->getChoices($field, $translation);
                $option['multiple'] = true;
                $option['expanded'] = $field->isExpanded();

                if ($formOptions['forceExpanded']) {
                    $option['expanded'] = true;
                }
                if (false === $field->isRequired()) {
                    $option['placeholder'] = 'none';
                }
                break;
            case FieldType::DOCUMENTS_T:
                $option['multiple'] = true;
                $option['mapped'] = false;
                $mimeTypes = [
                    'application/pdf',
                    'application/x-pdf',
                    'image/avif',
                    'image/heif',
                    'image/heic',
                    'image/webp',
                    'image/jpeg',
                    'image/png',
                    'image/gif',
                ];
                if (!empty($field->getDefaultValues())) {
                    $mimeTypes = $field->getDefaultValuesAsArray();
                }
                $option['constraints'][] = new All(
                    constraints: [
                        new File([
                            'maxSize' => $formOptions['fileUploadMaxSize'],
                            'mimeTypes' => $mimeTypes,
                        ]),
                    ],
                );
                break;
            case FieldType::COUNTRY_T:
                $option['expanded'] = $field->isExpanded();
                if (!empty($placeholder)) {
                    $option['placeholder'] = $placeholder;
                }
                if (!empty($field->getDefaultValues())) {
                    $countries = $field->getDefaultValuesAsArray();
                    $option['preferred_choices'] = $countries;
                }
                break;
            case FieldType::EMAIL_T:
                $option['constraints'] ??= [];
                $option['constraints'][] = new Email();
                break;
            default:
                break;
        }

        return $option;
    }

    /**
     * Choices as label => key: the submitted and stored value is always the default translation choice.
     */
    protected function getChoices(CustomFormField $field, ?TranslationInterface $translation = null): array
    {
        return $field->getChoicesFor($translation);
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'forceExpanded' => false,
            'csrf_protection' => false,
            // You may reduce this value when you have multiple files upload fields
            // to avoid hitting email server upload limit.
            'fileUploadMaxSize' => '10m',
            // Labels, descriptions, placeholders and choices are rendered in this translation, falling back to the
            // default translation values.
            'translation' => null,
        ]);

        $resolver->setRequired('customForm');
        $resolver->setAllowedTypes('customForm', [CustomForm::class]);
        $resolver->setAllowedTypes('forceExpanded', ['boolean']);
        $resolver->setAllowedTypes('fileUploadMaxSize', ['string']);
        $resolver->setAllowedTypes('translation', ['null', TranslationInterface::class]);
    }

    #[\Override]
    public function getBlockPrefix(): string
    {
        return 'custom_form_public';
    }
}
