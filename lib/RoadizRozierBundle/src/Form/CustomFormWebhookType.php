<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Form;

use RZ\Roadiz\CoreBundle\CustomForm\Webhook\CustomFormWebhookProviderRegistry;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Form type for CustomForm webhook configuration.
 */
final class CustomFormWebhookType extends AbstractType
{
    public function __construct(
        private readonly CustomFormWebhookProviderRegistry $providerRegistry,
        private readonly Security $security,
    ) {
    }

    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var CustomForm|null $customForm */
        $customForm = $options['custom_form'] ?? $builder->getData();

        if (null === $customForm) {
            return;
        }

        $builder
            ->add('webhookEnabled', CheckboxType::class, [
                'label' => 'customForm.webhook.enabled',
                'help' => 'customForm.webhook.enabled.help',
                'required' => false,
            ])
            ->add('webhookProvider', ChoiceType::class, [
                'label' => 'customForm.webhook.provider',
                'help' => 'customForm.webhook.provider.help',
                'required' => false,
                'placeholder' => 'customForm.webhook.provider.placeholder',
                'choices' => $this->providerRegistry->getProviderChoices(),
            ])
            ->add('webhookFieldMapping', CustomFormWebhookFieldMappingType::class, [
                'custom_form' => $customForm,
                'required' => false,
                'attr' => ['class' => 'rz-form__field-list'],
            ]);
        if ($this->security->isGranted('ROLE_ACCESS_CUSTOMFORMS_RETENTION') && $customForm->getWebhookProvider()) {
            $builder->add('webhookExtraConfig', CustomFormWebhookExtraConfigType::class, [
                'custom_form' => $customForm,
                'required' => false,
                'attr' => ['class' => 'rz-form__field-list rz-fieldset'],
            ]);
        }

        // Read now: the form writes into the custom form as soon as it is submitted.
        $provider = $customForm->getWebhookProvider();
        $stored = $customForm->getWebhookExtraConfig() ?? [];
        $builder->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event) use ($provider, $stored): void {
            $customForm = $event->getData();
            if ($customForm instanceof CustomForm && null !== $provider) {
                $form = $event->getForm();
                $this->applySecrets($customForm, $form->has('webhookExtraConfig') ? $form->get('webhookExtraConfig') : null, $provider, $stored);
            }
        });
    }

    /**
     * A credential left empty is unchanged. It is removed with its checkbox, and forgotten when the provider or a URL
     * changes, unless it is given again: a credential is only ever sent where it was meant to go.
     *
     * @param FormInterface|null   $form     null when the user is not allowed to edit the configuration
     * @param string               $provider provider whose fields are submitted: the stored one
     * @param array<string, mixed> $stored
     */
    private function applySecrets(CustomForm $customForm, ?FormInterface $form, string $provider, #[\SensitiveParameter] array $stored): void
    {
        $schema = $this->providerRegistry->getProvider($provider)?->getConfigSchema() ?? [];
        $extraConfig = $customForm->getWebhookExtraConfig() ?? [];
        $isMoved = $customForm->getWebhookProvider() !== $provider;
        $isKept = true;
        foreach ($schema as $key => $field) {
            if ('url' === ($field['type'] ?? null) && (string) ($extraConfig[$key] ?? '') !== (string) ($stored[$key] ?? '')) {
                $isKept = false;
            }
        }
        foreach ($schema as $key => $field) {
            if (!($field['secret'] ?? false)) {
                continue;
            }
            if ($isMoved) {
                unset($extraConfig[$key]);
                continue;
            }
            if (null === $form || !$form->has($key)) {
                continue;
            }
            $remove = CustomFormWebhookExtraConfigType::REMOVE_PREFIX.$key;
            $isRemoved = $form->has($remove) && true === $form->get($remove)->getData();
            if ($isRemoved) {
                unset($extraConfig[$key]);
            } elseif (empty($extraConfig[$key])) {
                $extraConfig[$key] = $isKept ? $stored[$key] ?? null : null;
            }
        }
        $customForm->setWebhookExtraConfig($extraConfig);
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
            'data_class' => CustomForm::class,
            'custom_form' => null,
            'attr' => [
                'class' => 'rz-form-field__body',
            ],
        ]);

        $resolver->setAllowedTypes('custom_form', ['null', CustomForm::class]);
    }
}
