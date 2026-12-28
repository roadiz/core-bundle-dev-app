<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use RZ\Roadiz\ApiBundle\Tests\Admin\Extension\AdminExtensionKernel;
use RZ\Roadiz\ApiBundle\Tests\Admin\Extension\Fixtures\TestWebhookProvider;
use Zenstruck\Foundry\Test\Factories;

/**
 * `GET /api/admin/custom_form_webhook_providers`: the providers and the settings they expect, never a value, for the
 * users who may edit a custom form webhook.
 */
final class CustomFormWebhookProvidersTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    private const string URI = '/api/admin/custom_form_webhook_providers';

    #[\Override]
    protected static function getKernelClass(): string
    {
        return AdminExtensionKernel::class;
    }

    /**
     * @return iterable<string, array{Persona, bool, bool, bool}>
     */
    public static function accessProvider(): iterable
    {
        yield 'backend_minimal' => [Persona::BACKEND_MINIMAL, false, true, false];
        yield 'editor' => [Persona::EDITOR, false, true, false];
        yield 'editor_chrooted' => [Persona::EDITOR_CHROOTED, false, true, false];
        yield 'admin' => [Persona::ADMIN, false, true, true];
        yield 'admin read-only' => [Persona::ADMIN, true, true, true];
        yield 'admin without administration' => [Persona::ADMIN, false, false, false];
        yield 'superadmin' => [Persona::SUPERADMIN, false, true, true];
        yield 'superadmin without administration' => [Persona::SUPERADMIN, false, false, false];
    }

    /**
     * @dataProvider accessProvider
     */
    public function testAccess(Persona $persona, bool $readOnly, bool $administration, bool $granted): void
    {
        self::createClient()->request('GET', self::URI, ['auth_bearer' => self::personaApiToken($persona, $readOnly, $administration)['secret']]);

        $granted ? self::assertResponseIsSuccessful() : self::assertProblemJson(403);
    }

    public function testAnonymousIsRefused(): void
    {
        self::createClient()->request('GET', self::URI);

        self::assertProblemJson(401);
    }

    public function testProvidersDescribeTheirSettingsWithoutValues(): void
    {
        $response = self::createClient()->request('GET', self::URI, ['auth_bearer' => self::personaApiToken(Persona::ADMIN)['secret']]);

        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString(TestWebhookProvider::CREDENTIAL, $response->getContent());
        $providers = array_column($response->toArray()['providers'], null, 'name');
        self::assertSame(['a_test_provider', 'brevo', 'generic_http', 'hubspot', 'mailchimp', 'zoho_crm'], array_keys($providers));
        self::assertSame([
            'name' => 'a_test_provider',
            'label' => 'Test provider',
            'configured' => true,
            'fields' => [
                ['key' => 'token', 'type' => 'text', 'label' => 'Settings', 'help' => null, 'required' => true, 'secret' => true, 'choices' => []],
                ['key' => 'mode', 'type' => 'choice', 'label' => 'Mode', 'help' => 'Sending mode', 'required' => false, 'secret' => false, 'choices' => [['value' => 'full', 'label' => 'Dashboard']]],
            ],
        ], $providers['a_test_provider']);
        self::assertSame(['url' => false, 'method' => false, 'auth_header' => true], array_column($providers['generic_http']['fields'], 'secret', 'key'));
        self::assertSame([], $providers['hubspot']['fields']);
    }
}
