<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Form;

use RZ\Roadiz\CoreBundle\CustomForm\CustomFormInput;
use RZ\Roadiz\CoreBundle\CustomForm\CustomFormRetentionTime;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Form\MarkdownType;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\CustomFormVoter;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ColorType;
use Symfony\Component\Form\Extension\Core\Type\DateTimeType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Binds a CustomFormInput, validated and saved by CustomFormManager. The retention time is only shown when the user
 * may change it on the custom_form option (a new custom form when creating).
 */
final class CustomFormType extends AbstractType
{
    public function __construct(
        private readonly Security $security,
    ) {
    }

    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('displayName', TextType::class, [
            'label' => 'customForm.displayName',
            'empty_data' => '',
        ])
            ->add('description', MarkdownType::class, [
                'label' => 'description',
                'required' => false,
            ])
            ->add('email', TextType::class, [
                'label' => 'email',
                'help' => 'customForm.email.help',
                'required' => false,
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
            ])
        ;
        if ($this->security->isGranted(CustomFormVoter::EDIT_RETENTION, $options['custom_form'] ?? new CustomForm())) {
            $builder->add('retentionTime', EnumType::class, [
                'label' => 'customForm.retentionTime',
                'help' => 'customForm.retentionTime.help',
                'required' => false,
                'placeholder' => 'customForm.retentionTime.always',
                'class' => CustomFormRetentionTime::class,
                'choices' => CustomFormRetentionTime::choices(),
            ]);
        }
        $builder->add('open', CheckboxType::class, [
            'label' => 'customForm.open',
            'required' => false,
        ])
            ->add('closeDate', DateTimeType::class, [
                'label' => 'customForm.closeDate',
                'required' => false,
                'date_widget' => 'single_text',
                'date_format' => 'yyyy-MM-dd',
                'attr' => [
                    'class' => 'rz-datetime-field',
                ],
                'placeholder' => [
                    'hour' => 'hour',
                    'minute' => 'minute',
                ],
            ])
            ->add('color', ColorType::class, [
                'label' => 'customForm.color',
                'required' => false,
                'html5' => true,
            ]);
    }

    #[\Override]
    public function getBlockPrefix(): string
    {
        return 'customform';
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'label' => false,
            'name' => '',
            'data_class' => CustomFormInput::class,
            'custom_form' => null,
            'attr' => [
                'class' => 'uk-form custom-form-form',
            ],
        ]);
        $resolver->setAllowedTypes('name', 'string');
        $resolver->setAllowedTypes('custom_form', ['null', CustomForm::class]);
    }
}
