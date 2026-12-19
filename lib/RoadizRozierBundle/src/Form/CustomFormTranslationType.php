<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Form;

use RZ\Roadiz\CoreBundle\CustomForm\CustomFormTranslationInput;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use RZ\Roadiz\CoreBundle\Form\MarkdownType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Binds a CustomFormTranslationInput, validated and saved by CustomFormManager. Empty values fall back to the custom
 * form ones, shown as placeholders. Group labels are only asked for the groups of the custom_form option fields.
 */
final class CustomFormTranslationType extends AbstractType
{
    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var CustomForm $customForm */
        $customForm = $options['custom_form'];
        $builder->add('displayName', TextType::class, [
            'label' => 'customForm.displayName',
            'required' => false,
            'attr' => ['placeholder' => $customForm->getDisplayName()],
        ])
            ->add('description', MarkdownType::class, [
                'label' => 'description',
                'required' => false,
            ])
            ->add('email', TextType::class, [
                'label' => 'email',
                'help' => 'customForm.translation.email.help',
                'required' => false,
                'attr' => ['placeholder' => $customForm->getEmail()],
            ])
            ->add('successMessage', MarkdownType::class, [
                'label' => 'customForm.successMessage',
                'help' => 'customForm.successMessage.help',
                'required' => false,
            ])
            ->add('confirmationEmailSubject', TextType::class, [
                'label' => 'customForm.confirmationEmailSubject',
                'help' => 'customForm.confirmationEmailSubject.help',
                'required' => false,
                'attr' => ['placeholder' => $customForm->getConfirmationEmailSubject()],
            ]);

        $groupNames = array_values(array_unique(array_filter(
            $customForm->getFields()->map(fn (CustomFormField $field) => (string) $field->getGroupName())->toArray()
        )));
        if ([] !== $groupNames) {
            $builder->add('groupLabels', TranslatedLabelsType::class, [
                'label' => 'customForm.translation.groupLabels',
                'keys' => $groupNames,
            ]);
        }
    }

    #[\Override]
    public function getBlockPrefix(): string
    {
        return 'customform_translation';
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'label' => false,
            'data_class' => CustomFormTranslationInput::class,
            'attr' => [
                'class' => 'uk-form custom-form-form',
            ],
        ]);
        $resolver->setRequired('custom_form');
        $resolver->setAllowedTypes('custom_form', CustomForm::class);
    }
}
