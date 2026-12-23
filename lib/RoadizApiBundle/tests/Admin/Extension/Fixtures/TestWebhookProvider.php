<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Admin\Extension\Fixtures;

use RZ\Roadiz\CoreBundle\CustomForm\Webhook\CustomFormWebhookProviderInterface;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;

/**
 * Webhook provider of a third-party bundle, holding a credential and declaring more than the documented keys.
 */
final readonly class TestWebhookProvider implements CustomFormWebhookProviderInterface
{
    public const string CREDENTIAL = 'credential-never-exposed';

    public function __construct(
        #[\SensitiveParameter]
        private string $credential = self::CREDENTIAL,
    ) {
    }

    #[\Override]
    public function getName(): string
    {
        return 'a_test_provider';
    }

    #[\Override]
    public function getDisplayName(): string
    {
        return 'Test provider';
    }

    #[\Override]
    public function isConfigured(): bool
    {
        return '' !== $this->credential;
    }

    #[\Override]
    public function sendWebhook(CustomFormAnswer $answer, array $fieldMapping = [], array $extraConfig = []): bool
    {
        return true;
    }

    #[\Override]
    public function getConfigSchema(): array
    {
        return [
            // @phpstan-ignore return.type (an undocumented key)
            'token' => ['type' => 'text', 'label' => 'settings', 'required' => true, 'secret' => true, 'default' => $this->credential],
            'mode' => ['type' => 'choice', 'label' => 'Mode', 'required' => false, 'help' => 'Sending mode', 'choices' => ['dashboard' => 'full']],
        ];
    }
}
