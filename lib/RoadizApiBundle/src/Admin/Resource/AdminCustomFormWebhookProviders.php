<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Catalogue of the custom form webhook providers (`GET /api/admin/custom_form_webhook_providers`), with the settings
 * each one expects, never their values.
 *
 * @internal
 */
final readonly class AdminCustomFormWebhookProviders implements AdminResourceInterface
{
    /**
     * @param list<array{name: string, label: string, configured: bool, fields: list<array{key: string, type: string, label: string, help: string|null, required: bool, secret: bool, choices: list<array{value: string, label: string}>}>}> $providers
     */
    public function __construct(
        private User $user,
        /**
         * Providers sorted by name: `name` (the webhook `provider`), `label`, `configured` (whether the server holds
         * the credentials it needs) and `fields`, the keys of the webhook `extraConfig`: `key`, `type` (`text`, `url`,
         * `number`, `choice`…), `label`, `help`, `required`, `secret` (a credential, never returned once stored) and
         * `choices` (`value` and `label`, empty unless `type` is `choice`).
         */
        public array $providers,
    ) {
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): User
    {
        return $this->user;
    }
}
