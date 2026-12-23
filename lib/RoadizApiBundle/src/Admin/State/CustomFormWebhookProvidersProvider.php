<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminCustomFormWebhookProviders;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\CustomForm\Webhook\CustomFormWebhookProviderInterface;
use RZ\Roadiz\CoreBundle\CustomForm\Webhook\CustomFormWebhookProviderRegistry;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * `GET /api/admin/custom_form_webhook_providers`: the registered providers and the settings declared by their
 * getConfigSchema(), labelled in the language of the user. Only the documented keys of a declaration are returned.
 *
 * @implements ProviderInterface<AdminCustomFormWebhookProviders>
 *
 * @internal
 */
final readonly class CustomFormWebhookProvidersProvider implements ProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private CustomFormWebhookProviderRegistry $webhookProviderRegistry,
        private TranslatorInterface $translator,
    ) {
    }

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): AdminCustomFormWebhookProviders
    {
        $user = $this->adminAuthentication->getUser();
        $providers = $this->webhookProviderRegistry->getProviders();
        ksort($providers);

        return new AdminCustomFormWebhookProviders($user, array_values(array_map(
            fn (CustomFormWebhookProviderInterface $provider) => [
                'name' => $provider->getName(),
                'label' => $this->translator->trans($provider->getDisplayName(), locale: $user->getLocale()),
                'configured' => $provider->isConfigured(),
                'fields' => $this->fields($provider, $user->getLocale()),
            ],
            $providers,
        )));
    }

    /**
     * Same defaults as the back-office form (CustomFormWebhookExtraConfigType).
     *
     * @return list<array{key: string, type: string, label: string, help: string|null, required: bool, secret: bool, choices: list<array{value: string, label: string}>}>
     */
    private function fields(CustomFormWebhookProviderInterface $provider, ?string $locale): array
    {
        $fields = [];
        /** @var array{type?: string, label?: string, help?: string, required?: bool, secret?: bool, choices?: array<string, string>} $field */
        foreach ($provider->getConfigSchema() as $key => $field) {
            $choices = [];
            foreach ($field['choices'] ?? [] as $label => $value) {
                $choices[] = ['value' => $value, 'label' => $this->translator->trans((string) $label, locale: $locale)];
            }
            $fields[] = [
                'key' => $key,
                'type' => $field['type'] ?? 'text',
                'label' => $this->translator->trans($field['label'] ?? $key, locale: $locale),
                'help' => isset($field['help']) ? $this->translator->trans($field['help'], locale: $locale) : null,
                'required' => $field['required'] ?? false,
                'secret' => $field['secret'] ?? false,
                'choices' => $choices,
            ];
        }

        return $fields;
    }
}
