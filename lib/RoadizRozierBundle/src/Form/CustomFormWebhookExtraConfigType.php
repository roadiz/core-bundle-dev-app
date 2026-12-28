<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Form;

use RZ\Roadiz\CoreBundle\CustomForm\Webhook\CustomFormWebhookProviderRegistry;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Sub-form for the configuration of a CustomForm webhook provider: a field for each one of its schema. A secret one is
 * never displayed: CustomFormWebhookType keeps its stored value when it is left empty.
 */
final class CustomFormWebhookExtraConfigType extends AbstractType
{
    public const string REMOVE_PREFIX = 'remove_';

    public function __construct(
        private readonly CustomFormWebhookProviderRegistry $providerRegistry,
    ) {
    }

    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var CustomForm|null $customForm */
        $customForm = $options['custom_form'];

        $providerName = $options['provider'];
        if (null === $customForm || null === $providerName) {
            return;
        }

        $provider = $this->providerRegistry->getProvider($providerName);
        if (null === $provider) {
            return;
        }

        $stored = $providerName === $customForm->getWebhookProvider() ? $customForm->getWebhookExtraConfig() ?? [] : [];
        foreach ($provider->getConfigSchema() as $fieldName => $field) {
            if ($field['secret'] ?? false) {
                $isStored = !empty($stored[$fieldName]);
                $builder->add($fieldName, PasswordType::class, [
                    'label' => $field['label'] ?? $fieldName,
                    'help' => $field['help'] ?? null,
                    'required' => ($field['required'] ?? false) && !$isStored,
                    'attr' => ['autocomplete' => 'new-password'],
                ]);
                if ($isStored) {
                    $builder->add(self::REMOVE_PREFIX.$fieldName, CheckboxType::class, [
                        'label' => 'webhooks.remove_secret',
                        'required' => false,
                        'mapped' => false,
                    ]);
                }
                continue;
            }
            $type = match ($field['type'] ?? 'text') {
                'choice' => ChoiceType::class,
                'number' => IntegerType::class,
                default => TextType::class,
            };
            $options = match ($field['type'] ?? 'text') {
                'choice' => [
                    'choices' => $field['choices'] ?? [],
                    'placeholder' => $field['placeholder'] ?? null,
                ],
                default => [],
            };
            $builder->add($fieldName, $type, [
                'label' => $field['label'] ?? $fieldName,
                'help' => $field['help'] ?? null,
                'required' => $field['required'] ?? false,
                ...$options,
            ]);
        }
    }

    #[\Override]
    public function getBlockPrefix(): string
    {
        return 'customform_webhook_extra_config';
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'label' => 'customForm.webhook.extraConfig',
            'required' => false,
            'attr' => [
                'tag' => 'fieldset',
                'rows' => 10,
                'placeholder' => '{"list_id": "123"}',
            ],
            'custom_form' => null,
            // The provider whose configuration fields are shown, the one of the custom form by default.
            'provider' => fn (Options $options): ?string => $options['custom_form']?->getWebhookProvider(),
        ]);

        $resolver->setAllowedTypes('custom_form', ['null', CustomForm::class]);
        $resolver->setAllowedTypes('provider', ['null', 'string']);
    }
}
