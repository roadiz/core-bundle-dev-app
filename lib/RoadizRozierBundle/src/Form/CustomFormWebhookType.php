<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Form;

use RZ\Roadiz\CoreBundle\CustomForm\CustomFormWebhookInput;
use RZ\Roadiz\CoreBundle\CustomForm\Webhook\CustomFormWebhookProviderRegistry;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Binds a CustomFormWebhookInput, validated and saved by CustomFormManager. Field mappings follow the fields of the
 * custom_form option; configuration fields follow the submitted provider.
 */
final class CustomFormWebhookType extends AbstractType
{
    public function __construct(
        private readonly CustomFormWebhookProviderRegistry $providerRegistry,
    ) {
    }

    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var CustomForm|null $customForm */
        $customForm = $options['custom_form'];

        if (null === $customForm) {
            return;
        }

        $builder
            ->add('webhookEnabled', CheckboxType::class, [
                'label' => 'customForm.webhook.enabled',
                'help' => 'customForm.webhook.enabled.help',
                'required' => false,
                'property_path' => 'enabled',
            ])
            ->add('webhookProvider', ChoiceType::class, [
                'label' => 'customForm.webhook.provider',
                'help' => 'customForm.webhook.provider.help',
                'required' => false,
                'placeholder' => 'customForm.webhook.provider.placeholder',
                'choices' => $this->providerRegistry->getProviderChoices(),
                'property_path' => 'provider',
            ])
            ->add('webhookFieldMapping', CustomFormWebhookFieldMappingType::class, [
                'custom_form' => $customForm,
                'required' => false,
                'property_path' => 'fieldMapping',
            ])
        ;
        $addExtraConfig = function (FormBuilderInterface|FormInterface $form, ?string $provider) use ($customForm): void {
            $form->add('webhookExtraConfig', CustomFormWebhookExtraConfigType::class, [
                'custom_form' => $customForm,
                'provider' => $provider,
                'required' => false,
                'property_path' => 'extraConfig',
            ]);
        };
        $data = $builder->getData();
        $addExtraConfig($builder, $data instanceof CustomFormWebhookInput ? $data->provider : $customForm->getWebhookProvider());
        // A provider chosen in the submitted form brings its own configuration fields.
        $builder->addEventListener(FormEvents::PRE_SUBMIT, function (FormEvent $event) use ($addExtraConfig): void {
            $provider = $event->getData()['webhookProvider'] ?? null;
            $addExtraConfig($event->getForm(), \is_string($provider) && '' !== $provider ? $provider : null);
        });
    }

    #[\Override]
    public function getBlockPrefix(): string
    {
        return 'customform_webhook';
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'label' => 'customForm.webhook.section',
            'data_class' => CustomFormWebhookInput::class,
            'custom_form' => null,
            'attr' => ['tag' => 'fieldset'],
        ]);

        $resolver->setAllowedTypes('custom_form', ['null', CustomForm::class]);
    }
}
