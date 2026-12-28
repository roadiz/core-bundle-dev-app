<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\CustomForm\Webhook\CustomFormWebhookProviderInterface;
use RZ\Roadiz\CoreBundle\CustomForm\Webhook\CustomFormWebhookProviderRegistry;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The back-office never displays the credential of a custom form webhook: an empty field keeps it, unless the provider
 * or the URL it is sent to changes.
 */
final class CustomFormWebhookCredentialTest extends WebTestCase
{
    private const array STORED = ['url' => 'https://crm.test/hook', 'method' => 'PUT', 'auth_header' => 'Bearer secret-token'];

    private KernelBrowser $client;
    private int $customFormId;
    private int $userId;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $user = new User();
        $user->setUsername('webhook-credential-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_SUPERADMIN']);
        $user->setEnabled(true);
        $customForm = (new CustomForm())
            ->setDisplayName('Webhook credential '.uniqid())
            ->setWebhookEnabled(true)
            ->setWebhookProvider('generic_http')
            ->setWebhookExtraConfig(self::STORED);
        $customForm->setEmail('contact@test.test');
        $this->em()->persist($user);
        $this->em()->persist($customForm);
        $this->em()->flush();
        $this->userId = (int) $user->getId();
        $this->customFormId = (int) $customForm->getId();
        $this->client->loginUser($user, 'main');
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->em()->clear();
        foreach ([CustomForm::class => $this->customFormId, User::class => $this->userId] as $class => $id) {
            if (null !== $entity = $this->em()->find($class, $id)) {
                $this->em()->remove($entity);
            }
        }
        $this->em()->flush();

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{array<string, string|bool>, array<string, string>}>
     */
    public static function submissionProvider(): iterable
    {
        yield 'nothing changes' => [[], self::STORED];
        yield 'another method' => [['method' => 'POST'], ['method' => 'POST'] + self::STORED];
        yield 'another URL' => [['url' => 'https://other.test'], ['url' => 'https://other.test', 'method' => 'PUT']];
        yield 'another URL, credential given again' => [
            ['url' => 'https://other.test', 'auth_header' => 'Bearer secret-token'],
            ['url' => 'https://other.test'] + self::STORED,
        ];
        yield 'another credential' => [['auth_header' => 'Bearer new'], ['auth_header' => 'Bearer new'] + self::STORED];
        yield 'credential removed' => [['remove_auth_header' => true], ['url' => 'https://crm.test/hook', 'method' => 'PUT']];
    }

    /**
     * @dataProvider submissionProvider
     *
     * @param array<string, string|bool> $fields
     * @param array<string, string>      $expected
     */
    public function testCredentialIsKeptForItsUrlOnly(array $fields, array $expected): void
    {
        $this->submit($fields);

        self::assertEquals($expected, array_filter($this->customForm()->getWebhookExtraConfig() ?? []));
    }

    public function testCredentialIsForgottenWithItsProvider(): void
    {
        $this->submit(['auth_header' => 'Bearer new'], 'hubspot');

        self::assertSame('hubspot', $this->customForm()->getWebhookProvider());
        self::assertArrayNotHasKey('auth_header', $this->customForm()->getWebhookExtraConfig() ?? []);
    }

    public function testTypedCredentialNeverGoesToAnotherProvider(): void
    {
        $this->client->disableReboot();
        self::getContainer()->get(CustomFormWebhookProviderRegistry::class)->addProvider(new class implements CustomFormWebhookProviderInterface {
            public function getName(): string
            {
                return 'same_field';
            }

            public function getDisplayName(): string
            {
                return 'Same field';
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function sendWebhook(CustomFormAnswer $answer, array $fieldMapping = [], array $extraConfig = []): bool
            {
                return true;
            }

            public function getConfigSchema(): array
            {
                return ['auth_header' => ['type' => 'text', 'label' => 'Authorization', 'required' => true, 'secret' => true]];
            }
        });
        $name = 'customform_webhook[webhookExtraConfig][auth_header]';
        $form = $this->client->request('GET', '/rz-admin/custom-forms/webhook/'.$this->customFormId)->filter('[name="'.$name.'"]')->closest('form')?->form() ?? self::fail('No webhook form.');
        $form[$name]->setValue('Bearer typed for the former provider');
        $form['customform_webhook[webhookProvider]']->select('same_field');
        $crawler = $this->client->submit($form);

        // Its own credential is required.
        self::assertResponseIsSuccessful();
        $this->em()->clear();
        self::assertSame('generic_http', $this->customForm()->getWebhookProvider());

        // The page now shows the fields of the chosen provider.
        $form = $crawler->filter('[name="'.$name.'"]')->closest('form')?->form() ?? self::fail('No webhook form.');
        self::assertFalse($form->has('customform_webhook[webhookExtraConfig][url]'));
        $form[$name]->setValue('Bearer typed for the new provider');
        $this->client->submit($form);
        self::assertResponseRedirects();
        $this->em()->clear();
        self::assertSame('same_field', $this->customForm()->getWebhookProvider());
        self::assertSame(['auth_header' => 'Bearer typed for the new provider'], array_filter($this->customForm()->getWebhookExtraConfig() ?? []));
    }

    public function testConfigurationIsKeptWhenComingBackToItsProvider(): void
    {
        $this->customForm()->setWebhookProvider('zoho_crm')->setWebhookExtraConfig(['module' => 'Contacts']);
        $this->em()->flush();
        $crawler = $this->client->request('GET', '/rz-admin/custom-forms/webhook/'.$this->customFormId);
        // The URL of the generic provider is required: the page is shown again with an error.
        foreach (['generic_http', 'zoho_crm'] as $provider) {
            $form = $crawler->filter('[name="customform_webhook[webhookProvider]"]')->closest('form')?->form() ?? self::fail('No webhook form.');
            $form['customform_webhook[webhookProvider]']->select($provider);
            $crawler = $this->client->submit($form);
        }

        self::assertResponseRedirects();
        $this->em()->clear();
        self::assertSame('zoho_crm', $this->customForm()->getWebhookProvider());
        self::assertSame('Contacts', $this->customForm()->getWebhookExtraConfig()['module'] ?? null);
    }

    public function testProviderCanBeRemoved(): void
    {
        $this->submit([], '', false);

        self::assertNull($this->customForm()->getWebhookProvider());
        self::assertArrayNotHasKey('auth_header', $this->customForm()->getWebhookExtraConfig() ?? []);
    }

    /**
     * @param array<string, string|bool> $fields
     */
    private function submit(array $fields, ?string $provider = null, bool $enabled = true): void
    {
        $crawler = $this->client->request('GET', '/rz-admin/custom-forms/webhook/'.$this->customFormId);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('secret-token', (string) $this->client->getResponse()->getContent());

        $form = $crawler->filter('[name$="[webhookExtraConfig][url]"]')->closest('form')?->form() ?? self::fail('No webhook form.');
        foreach ($fields as $name => $value) {
            $field = $form['customform_webhook[webhookExtraConfig]['.$name.']'];
            true === $value ? $field->tick() : $field->setValue($value);
        }
        if (null !== $provider) {
            $form['customform_webhook[webhookProvider]']->select($provider);
        }
        if (!$enabled) {
            $form['customform_webhook[webhookEnabled]']->untick();
        }
        $this->client->submit($form);
        self::assertResponseRedirects();
        $this->em()->clear();
    }

    private function customForm(): CustomForm
    {
        return $this->em()->find(CustomForm::class, $this->customFormId) ?? self::fail('No custom form.');
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
