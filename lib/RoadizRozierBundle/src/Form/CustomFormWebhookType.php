<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Form;

use RZ\Roadiz\CoreBundle\CustomForm\CustomFormWebhookInput;
use RZ\Roadiz\CoreBundle\CustomForm\Webhook\CustomFormWebhookProviderRegistry;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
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
        $shownProvider = $data instanceof CustomFormWebhookInput ? $data->provider : $customForm->getWebhookProvider();
        $addExtraConfig($builder, $shownProvider);
        // The provider whose configuration fields are on the page.
        $builder->add('shownProvider', HiddenType::class, ['mapped' => false, 'data' => $shownProvider]);
        // A provider chosen in the submitted form brings its own configuration fields.
        $builder->addEventListener(FormEvents::PRE_SUBMIT, function (FormEvent $event) use ($addExtraConfig, $customForm, $shownProvider): void {
            $data = $event->getData();
            $provider = $data['webhookProvider'] ?? null;
            $provider = \is_string($provider) && '' !== $provider ? $provider : null;
            $addExtraConfig($event->getForm(), $provider);
            // Another provider never gets the values typed for the one on the page, even in a field of the same name.
            if (\is_array($data) && ($data['shownProvider'] ?? $shownProvider ?? '') !== ($provider ?? '')) {
                $data['webhookExtraConfig'] = $this->storedOptions($customForm, $provider);
                // Shown again with the fields of the chosen provider when the form is not valid.
                $data['shownProvider'] = $provider;
                $event->setData($data);
            }
        });
        $builder->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event) use ($customForm): void {
            $input = $event->getData();
            if ($input instanceof CustomFormWebhookInput) {
                $this->applySecrets($input, $customForm, $event->getForm()->get('webhookExtraConfig'));
            }
        });
    }

    /**
     * Back to the stored provider, its options are unchanged. Credentials are left empty, see applySecrets().
     *
     * @return array<string, mixed>
     */
    private function storedOptions(CustomForm $customForm, ?string $provider): array
    {
        if (null === $provider || $provider !== $customForm->getWebhookProvider()) {
            return [];
        }
        $schema = $this->providerRegistry->getProvider($provider)?->getConfigSchema() ?? [];

        return array_intersect_key(
            $customForm->getWebhookExtraConfig() ?? [],
            array_filter($schema, static fn (array $field): bool => !($field['secret'] ?? false)),
        );
    }

    /**
     * A credential left empty is unchanged, and removed with its checkbox.
     */
    private function applySecrets(CustomFormWebhookInput $input, CustomForm $customForm, FormInterface $form): void
    {
        $provider = null !== $input->provider ? $this->providerRegistry->getProvider($input->provider) : null;
        $stored = $input->provider === $customForm->getWebhookProvider() ? $customForm->getWebhookExtraConfig() ?? [] : [];
        foreach ($provider?->getConfigSchema() ?? [] as $key => $field) {
            if (!($field['secret'] ?? false) || !$form->has($key)) {
                continue;
            }
            $remove = CustomFormWebhookExtraConfigType::REMOVE_PREFIX.$key;
            if ($form->has($remove) && true === $form->get($remove)->getData()) {
                unset($input->extraConfig[$key]);
            } elseif (\in_array($form->get($key)->getData(), [null, ''], true)) {
                $input->extraConfig[$key] = $stored[$key] ?? null;
            } else {
                $input->givenKeys[] = $key;
            }
        }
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
