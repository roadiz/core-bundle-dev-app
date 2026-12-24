<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\AdminReadTrait;
use App\Tests\Helper\DoctrineTrait;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * Custom forms (CustomFormManager): read, written, duplicated, translated and given a CRM webhook as in the
 * back-office; the name is fixed once created and the webhook configuration is write-only. Persona::ADMIN holds every
 * ROLE_ACCESS_CUSTOMFORMS* role, Persona::EDITOR none.
 */
final class CustomFormsTest extends ApiTestCase
{
    use AdminReadTrait;
    use DoctrineTrait;
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    /** Unique prefix of the custom forms of a test. */
    private string $token;

    #[\Override]
    protected function setUp(): void
    {
        $this->token = 'apicf'.substr(md5(uniqid('', true)), 0, 10);
    }

    #[\Override]
    protected function tearDown(): void
    {
        // Fields and translations are deleted in cascade.
        $this->connection()->executeStatement('DELETE FROM custom_forms WHERE name LIKE ?', [$this->token.'%']);

        parent::tearDown();
    }

    public function testCustomFormCrud(): void
    {
        $response = $this->send('POST', '/api/admin/custom_forms', Persona::ADMIN, ['displayName' => $this->token.' Contact', 'email' => 'contact@test.test', 'retentionTime' => 'P1M']);
        self::assertResponseStatusCodeSame(201);
        $customForm = $response->toArray();
        self::assertSame($this->token.'-contact', $customForm['name']);
        self::assertSame('P1M', $customForm['retentionTime']);
        self::assertSame(['enabled' => false, 'provider' => null, 'fieldMapping' => [], 'configuredKeys' => []], $customForm['webhook']);
        $uri = '/api/admin/custom_forms/'.$customForm['id'];

        // The name is a unique slug of the display name; values are validated as in the back-office.
        $this->send('POST', '/api/admin/custom_forms', Persona::ADMIN, ['displayName' => $this->token.' contact', 'email' => 'contact@test.test']);
        self::assertSame(['name'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));
        $this->send('POST', '/api/admin/custom_forms', Persona::ADMIN, ['displayName' => $this->token.' Other', 'email' => 'a@test.test, nope', 'color' => 'red']);
        self::assertSame(['color', 'email'], self::paths(self::assertProblemJson(422)));
        $this->send('POST', '/api/admin/custom_forms', Persona::ADMIN, ['displayName' => $this->token.' Other', 'email' => 'a@test.test', 'retentionTime' => 'P5D']);
        self::assertSame(['retentionTime'], self::paths(self::assertProblemJson(422)));
        $result = $this->send('POST', '/api/admin/custom_forms?dryRun=1', Persona::ADMIN, ['displayName' => $this->token.' Dry', 'email' => 'a@test.test'])->toArray();
        self::assertSame($this->token.'-dry', $result['changes']['custom_forms/new/name']['to']);
        self::assertFalse($this->connection()->fetchOne('SELECT id FROM custom_forms WHERE name = ?', [$this->token.'-dry']));

        // Listing.
        $list = $this->get('/api/admin/custom_forms?search='.$this->token);
        self::assertSame([$customForm['id']], array_column($list['hydra:member'], 'id'));

        // Merge-patch with ETag: the name is fixed (ignored as an unknown property).
        $etag = $this->etag($uri);
        $response = $this->send('PATCH', $uri, Persona::ADMIN, ['displayName' => $this->token.' Renamed', 'name' => 'other', 'open' => false], ['If-Match' => $etag]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame($this->token.' Renamed', $response->toArray()['displayName']);
        self::assertSame($this->token.'-contact', $response->toArray()['name']);
        self::assertFalse($response->toArray()['open']);
        self::assertSame($this->etag($uri), $response->getHeaders()['etag'][0] ?? null);
        $this->send('PATCH', $uri, Persona::ADMIN, ['open' => true], ['If-Match' => $etag]);
        self::assertProblemJson(412);
        $this->send('PATCH', $uri, Persona::ADMIN, ['open' => null]);
        self::assertSame(['open'], self::paths(self::assertProblemJson(422)));
        $this->send('PATCH', $uri, Persona::ADMIN, ['retentionTime' => 'P5D']);
        self::assertSame(['retentionTime'], self::paths(self::assertProblemJson(422)));

        // Without the custom forms role: 403 on collections, 404 on items.
        $this->send('POST', '/api/admin/custom_forms', Persona::EDITOR, ['displayName' => $this->token.' Denied', 'email' => 'a@test.test']);
        self::assertProblemJson(403);
        $this->send('PATCH', $uri, Persona::EDITOR, ['open' => true]);
        self::assertProblemJson(404);
        $this->send('POST', $uri.'/duplicate', Persona::EDITOR);
        self::assertProblemJson(404);
        self::createClient()->request('GET', '/api/admin/custom_forms', ['auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret']]);
        self::assertProblemJson(403);

        // Read-only token: dry run only.
        $this->send('PATCH', $uri, Persona::ADMIN, ['open' => true], readOnly: true);
        self::assertProblemJson(403);
        $result = $this->send('PATCH', $uri.'?dryRun=1', Persona::ADMIN, ['open' => true], readOnly: true)->toArray();
        self::assertSame(['custom_forms/'.$customForm['id'].'/open' => ['from' => false, 'to' => true]], $result['changes']);

        // History and usage of the custom form.
        self::assertArrayHasKey('hydra:totalItems', $this->get($uri.'/logs'));
        self::assertSame(['nodes'], array_column($this->get($uri.'/usage')['groups'], 'key'));

        // Duplicate: dry run, then a copy with a suffixed name.
        $result = $this->send('POST', $uri.'/duplicate?dryRun=1', Persona::ADMIN)->toArray();
        self::assertStringStartsWith($this->token.'-contact-', $result['changes']['custom_forms/new/name']['to']);
        $copy = $this->send('POST', $uri.'/duplicate', Persona::ADMIN);
        self::assertResponseStatusCodeSame(201);
        self::assertNotSame($customForm['id'], $copy->toArray()['id']);
        self::assertStringStartsWith($this->token.'-contact-', $copy->toArray()['name']);
        self::assertSame('P1M', $copy->toArray()['retentionTime']);

        // Delete: dry run, then the custom form is gone.
        $result = $this->send('DELETE', $uri.'?dryRun=1', Persona::ADMIN)->toArray();
        self::assertArrayHasKey('custom_forms/'.$customForm['id'].'/name', $result['changes']);
        $this->send('DELETE', $uri, Persona::ADMIN);
        self::assertResponseStatusCodeSame(204);
        self::assertFalse($this->connection()->fetchOne('SELECT id FROM custom_forms WHERE id = ?', [$customForm['id']]));
    }

    /**
     * The same instant is stored whatever the offset of the body.
     */
    public function testCloseDateKeepsItsInstant(): void
    {
        $form = $this->send('POST', '/api/admin/custom_forms', Persona::ADMIN, ['displayName' => $this->token.' Dates', 'email' => 'contact@test.test', 'closeDate' => '2040-01-01T12:00:00+09:00'])->toArray();
        self::assertResponseStatusCodeSame(201);
        $uri = '/api/admin/custom_forms/'.$form['id'];
        self::assertEquals(new \DateTimeImmutable('2040-01-01T03:00:00Z'), new \DateTimeImmutable($this->get($uri)['closeDate']));

        $this->send('PATCH', $uri, Persona::ADMIN, ['closeDate' => '2040-02-01T12:00:00+09:00']);
        self::assertResponseIsSuccessful();
        self::assertEquals(new \DateTimeImmutable('2040-02-01T03:00:00Z'), new \DateTimeImmutable($this->get($uri)['closeDate']));
    }

    /**
     * The provider configuration may hold credentials: never answered (item, dry run, violations) nor logged.
     */
    public function testWebhookConfigurationIsWriteOnly(): void
    {
        $secret = 'Bearer s3cr3t-'.$this->token;
        $customForm = $this->send('POST', '/api/admin/custom_forms', Persona::ADMIN, ['displayName' => $this->token.' Hook', 'email' => 'contact@test.test'])->toArray();
        $uri = '/api/admin/custom_forms/'.$customForm['id'];

        // A required configuration key, an unknown key or a value of the wrong type is a 422 that never echoes it.
        $this->send('PATCH', $uri.'/webhook', Persona::ADMIN, ['enabled' => true, 'provider' => 'generic_http', 'extraConfig' => ['auth_header' => $secret]]);
        self::assertSame(['extraConfig[url]'], self::paths(self::assertProblemJson(422)));
        $response = $this->send('PATCH', $uri.'/webhook', Persona::ADMIN, ['provider' => 'generic_http', 'extraConfig' => ['token' => $secret, 'url' => 42]]);
        self::assertSame(['extraConfig[token]', 'extraConfig[url]'], self::paths(self::assertProblemJson(422)));
        self::assertStringNotContainsString('s3cr3t', $response->getContent(false));
        $this->send('PATCH', $uri.'/webhook', Persona::ADMIN, ['extraConfig' => ['a', 'b']]);
        self::assertSame(['extraConfig'], self::paths(self::assertProblemJson(422)));

        $etag = $this->etag($uri);
        $response = $this->send('PATCH', $uri.'/webhook', Persona::ADMIN, [
            'enabled' => true,
            'provider' => 'generic_http',
            'extraConfig' => ['url' => 'https://crm.test/'.$this->token, 'auth_header' => $secret],
        ], ['If-Match' => $etag]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['enabled' => true, 'provider' => 'generic_http', 'fieldMapping' => [], 'configuredKeys' => ['url', 'auth_header']], $response->toArray()['webhook']);
        self::assertStringNotContainsString('s3cr3t', $response->getContent());
        $this->send('PATCH', $uri.'/webhook', Persona::ADMIN, ['enabled' => false], ['If-Match' => $etag]);
        self::assertProblemJson(412);

        // Giving a key: the dry run answers the same for the stored value and another one; a read-only token only dry runs.
        foreach (['Bearer n3w-'.$this->token, $secret] as $given) {
            $result = $this->send('PATCH', $uri.'/webhook?dryRun=1', Persona::ADMIN, ['extraConfig' => ['auth_header' => $given]], readOnly: true);
            self::assertSame(['custom_forms/'.$customForm['id'].'/webhookExtraConfig/auth_header' => ['from' => null, 'to' => null]], $result->toArray()['changes']);
            self::assertStringNotContainsString($given, $result->getContent());
        }
        // Nor does saving the stored value again tell it: the modification date changes anyway.
        $this->connection()->executeStatement("UPDATE custom_forms SET updated_at = '2020-01-01 00:00:00' WHERE id = ?", [$customForm['id']]);
        $this->send('PATCH', $uri.'/webhook', Persona::ADMIN, ['extraConfig' => ['auth_header' => $secret]]);
        self::assertStringStartsNotWith('2020', (string) $this->get($uri)['updatedAt']);
        $this->send('PATCH', $uri.'/webhook', Persona::ADMIN, ['enabled' => false], readOnly: true);
        self::assertProblemJson(403);

        // The stored credential is never sent to another URL.
        self::assertSame(['url'], $this->send('PATCH', $uri.'/webhook', Persona::ADMIN, ['extraConfig' => ['url' => 'https://other.test/']])->toArray()['webhook']['configuredKeys']);
        self::assertSame(['url', 'auth_header'], $this->send('PATCH', $uri.'/webhook', Persona::ADMIN, [
            'extraConfig' => ['url' => 'https://crm.test/', 'auth_header' => $secret],
        ])->toArray()['webhook']['configuredKeys']);

        // Merged key by key; a new provider starts from an empty configuration.
        self::assertSame(['url'], $this->send('PATCH', $uri.'/webhook', Persona::ADMIN, ['extraConfig' => ['auth_header' => null]])->toArray()['webhook']['configuredKeys']);
        $webhook = $this->send('PATCH', $uri.'/webhook', Persona::ADMIN, ['provider' => 'brevo', 'extraConfig' => ['list_id' => '12']])->toArray()['webhook'];
        self::assertSame(['brevo', ['list_id']], [$webhook['provider'], $webhook['configuredKeys']]);
        self::assertSame([], $this->send('PATCH', $uri.'/webhook', Persona::ADMIN, ['enabled' => false, 'extraConfig' => null])->toArray()['webhook']['configuredKeys']);

        // Neither the item, its logs nor the stored logs hold a value.
        self::assertStringNotContainsString('s3cr3t', (string) json_encode($this->get($uri)));
        self::assertStringNotContainsString('s3cr3t', (string) json_encode($this->get($uri.'/logs')));
        self::assertSame(0, (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM log WHERE message LIKE :secret OR additional_data LIKE :secret',
            ['secret' => '%s3cr3t-'.$this->token.'%'],
        ));
    }

    public function testTranslations(): void
    {
        $customForm = $this->send('POST', '/api/admin/custom_forms', Persona::ADMIN, ['displayName' => $this->token.' Contact', 'email' => 'contact@test.test'])->toArray();
        $uri = '/api/admin/custom_forms/'.$customForm['id'];

        $result = $this->send('PATCH', $uri.'/translations/fr?dryRun=1', Persona::ADMIN, ['displayName' => 'Contactez-nous'])->toArray();
        self::assertSame(['custom_forms/'.$customForm['id'].'/translations/fr/displayName' => ['from' => null, 'to' => 'Contactez-nous']], $result['changes']);
        $item = $this->send('PATCH', $uri.'/translations/fr', Persona::ADMIN, ['displayName' => ' Contactez-nous ', 'successMessage' => 'Merci']);
        self::assertResponseStatusCodeSame(201);
        $translations = $item->toArray()['translations'];
        self::assertSame(['fr'], array_column($translations, 'locale'));
        self::assertSame(['Contactez-nous', 'Merci'], [$translations[0]['displayName'], $translations[0]['successMessage']]);
        $this->send('PATCH', $uri.'/translations/fr', Persona::ADMIN, ['description' => 'Un formulaire']);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['fr'], array_column($this->get($uri.'/translations')['translations'], 'locale'));

        // Invalid values, unknown group labels and the default locale are refused.
        $this->send('PATCH', $uri.'/translations/fr', Persona::ADMIN, ['email' => 'nope', 'groupLabels' => ['unknown' => 'Inconnu']]);
        self::assertSame(['email', 'groupLabels[unknown]'], self::paths(self::assertProblemJson(422)));
        $this->send('PATCH', $uri.'/translations/en', Persona::ADMIN, ['displayName' => 'Contact']);
        self::assertSame(['translation'], self::paths(self::assertProblemJson(422)));
        $this->send('PATCH', $uri.'/translations/fr', Persona::EDITOR, ['displayName' => 'Refusé']);
        self::assertProblemJson(404);

        $this->send('DELETE', $uri.'/translations/fr', Persona::ADMIN);
        self::assertResponseStatusCodeSame(204);
        self::assertSame([], $this->get($uri)['translations']);
    }

    /**
     * @param array<string, mixed> $problem
     *
     * @return list<string> sorted violation paths
     */
    private static function paths(array $problem): array
    {
        $paths = array_column($problem['violations'] ?? [], 'propertyPath');
        sort($paths);

        return $paths;
    }

    /**
     * @param array<string, mixed>  $body
     * @param array<string, string> $headers
     */
    private function send(string $method, string $uri, Persona $persona, array $body = [], array $headers = [], bool $readOnly = false): ResponseInterface
    {
        $options = ['auth_bearer' => self::personaApiToken($persona, $readOnly)['secret'], 'headers' => $headers];
        if ('DELETE' !== $method) {
            $options['json'] = (object) $body;
            $options['headers']['Content-Type'] = 'PATCH' === $method ? 'application/merge-patch+json' : 'application/ld+json';
        }

        return self::createClient()->request($method, $uri, $options);
    }
}
