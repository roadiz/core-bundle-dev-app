<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\CustomForm;

use RZ\Roadiz\CoreBundle\Entity\CustomForm;

/**
 * CRM webhook of a custom form, as CustomFormManager::updateWebhook() sets it: the provider, the provider field of
 * each custom form field (by field name) and the provider configuration (which may hold credentials).
 */
final class CustomFormWebhookInput
{
    /**
     * @param array<string, string|null> $fieldMapping
     * @param array<string, mixed>       $extraConfig
     * @param list<string>               $givenKeys    `extraConfig` keys given by the request rather than read from the
     *                                                 stored configuration: always a change, equal to the stored value
     *                                                 or not, so that a credential cannot be guessed. A credential
     *                                                 equal to the stored one is only kept with another URL when it
     *                                                 is one of them
     */
    public function __construct(
        public bool $enabled = false,
        public ?string $provider = null,
        public ?array $fieldMapping = [],
        #[\SensitiveParameter] public ?array $extraConfig = [],
        public array $givenKeys = [],
    ) {
    }

    public static function fromCustomForm(CustomForm $customForm): self
    {
        return new self(
            $customForm->isWebhookEnabled(),
            $customForm->getWebhookProvider(),
            $customForm->getWebhookFieldMapping() ?? [],
            $customForm->getWebhookExtraConfig() ?? [],
        );
    }
}
