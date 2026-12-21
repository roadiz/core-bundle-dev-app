<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\TestHandler;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Setting;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * Settings and setting groups (SettingManager): read, written, imported and exported as in the back-office.
 * Persona::ADMIN holds ROLE_ACCESS_SETTINGS, Persona::EDITOR does not. A secret value is write-only.
 */
final class SettingsTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    /** Unique prefix of the settings and groups of a test (setting names keep lowercase letters only). */
    private string $token;
    private ?int $document = null;

    #[\Override]
    protected function setUp(): void
    {
        $this->token = 'apiset'.implode('', array_map(fn () => \chr(random_int(97, 122)), range(1, 10)));
    }

    #[\Override]
    protected function tearDown(): void
    {
        $connection = $this->connection();
        $connection->executeStatement('DELETE FROM settings WHERE name LIKE ?', [$this->token.'%']);
        $connection->executeStatement('DELETE FROM settings_groups WHERE name LIKE ?', [$this->token.'%']);
        $connection->executeStatement('DELETE FROM tags WHERE tag_name LIKE ?', [$this->token.'%']);
        if (null !== $this->document) {
            $connection->executeStatement('DELETE FROM documents WHERE id = ?', [$this->document]);
        }

        parent::tearDown();
    }

    public function testSettingCrud(): void
    {
        $group = $this->send('POST', '/api/admin/setting_groups', Persona::ADMIN, ['name' => $this->token.' group']);
        self::assertResponseStatusCodeSame(201);
        $group = $group->toArray();

        // Another type, an invalid value, an unknown group, a value that is not a scalar.
        $this->send('POST', '/api/admin/settings', Persona::ADMIN, ['name' => $this->token.'bad', 'type' => 99]);
        self::assertSame(['type'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));
        $this->send('POST', '/api/admin/settings', Persona::ADMIN, ['name' => $this->token.'bad', 'type' => 16]);
        self::assertSame(['type'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));
        $this->send('POST', '/api/admin/settings', Persona::ADMIN, ['name' => $this->token.'bad', 'type' => 8, 'value' => 'not an email']);
        self::assertSame(['value'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));
        $this->send('POST', '/api/admin/settings', Persona::ADMIN, ['name' => $this->token.'bad', 'settingGroup' => 999999999]);
        self::assertProblemJson(404);

        $response = $this->send('POST', '/api/admin/settings', Persona::ADMIN, [
            'name' => $this->token.' Contact',
            'description' => '  ',
            'type' => 8,
            'settingGroup' => $group['id'],
            'value' => 'contact@example.com',
        ]);
        self::assertResponseStatusCodeSame(201);
        $setting = $response->toArray();
        self::assertSame($this->token.'_contact', $setting['name']);
        self::assertNull($setting['description']);
        self::assertSame(8, $setting['type']);
        self::assertSame($group['id'], $setting['settingGroup']);
        self::assertSame('contact@example.com', $setting['value']);
        self::assertTrue($setting['hasValue']);
        self::assertFalse($setting['secret']);
        $uri = '/api/admin/settings/'.$setting['id'];

        // A used name; dry run creates nothing.
        $this->send('POST', '/api/admin/settings', Persona::ADMIN, ['name' => $this->token.'_contact']);
        self::assertSame(['name'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));
        $result = $this->send('POST', '/api/admin/settings?dryRun=1', Persona::ADMIN, ['name' => $this->token.'dry', 'value' => 'x'])->toArray();
        self::assertSame(['from' => null, 'to' => 'x'], $result['changes']['settings/new/value']);
        self::assertFalse($this->connection()->fetchOne('SELECT id FROM settings WHERE name = ?', [$this->token.'dry']));

        // Listing filters, never by value.
        self::assertSame([$setting['id']], array_column($this->get('/api/admin/settings?group='.$group['id'])['hydra:member'], 'id'));
        self::assertSame([$setting['id']], array_column($this->get('/api/admin/settings?search='.$this->token)['hydra:member'], 'id'));
        self::assertSame(0, $this->get('/api/admin/settings?search=contact@example.com')['hydra:totalItems']);

        // Merge-patch with ETag; the stored value is unchanged when absent, then changed with the type.
        $etag = $this->etag($uri);
        $response = $this->send('PATCH', $uri, Persona::ADMIN, ['visible' => false, 'settingGroup' => null, 'unknown' => 1], ['If-Match' => $etag]);
        self::assertResponseStatusCodeSame(200);
        self::assertFalse($response->toArray()['visible']);
        self::assertNull($response->toArray()['settingGroup']);
        self::assertSame('contact@example.com', $response->toArray()['value']);
        self::assertSame($this->etag($uri), $response->getHeaders()['etag'][0] ?? null);
        $this->send('PATCH', $uri, Persona::ADMIN, ['visible' => true], ['If-Match' => $etag]);
        self::assertProblemJson(412);
        $this->send('PATCH', $uri, Persona::ADMIN, ['type' => 6]);
        self::assertSame(['value'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));
        $response = $this->send('PATCH', $uri, Persona::ADMIN, ['type' => 6, 'value' => 12])->toArray();
        self::assertSame('12', $response['value']);
        $response = $this->send('PATCH', $uri, Persona::ADMIN, ['type' => 5, 'value' => true])->toArray();
        self::assertTrue($response['value']);
        $this->send('PATCH', $uri, Persona::ADMIN, ['name' => null]);
        self::assertSame(['name'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));
        $this->send('PATCH', $uri, Persona::ADMIN, ['value' => ['a']]);
        self::assertSame(['value'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));
        $this->send('PATCH', $uri, Persona::ADMIN, ['type' => 'x']);
        self::assertSame(['type'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));
        $this->send('PATCH', $uri, Persona::ADMIN, ['settingGroup' => 'x']);
        self::assertProblemJson(422);

        // Without the settings role: 403 on collections, 404 on items.
        $this->send('POST', '/api/admin/settings', Persona::EDITOR, ['name' => $this->token.'denied']);
        self::assertProblemJson(403);
        $this->send('PATCH', $uri, Persona::EDITOR, ['visible' => false]);
        self::assertProblemJson(404);
        self::createClient()->request('GET', '/api/admin/settings', ['auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret']]);
        self::assertProblemJson(403);

        // Read-only token: dry run only.
        $this->send('PATCH', $uri, Persona::ADMIN, ['visible' => true], readOnly: true);
        self::assertProblemJson(403);
        $result = $this->send('PATCH', $uri.'?dryRun=1', Persona::ADMIN, ['visible' => true], readOnly: true)->toArray();
        self::assertSame(['settings/'.$setting['id'].'/visible' => ['from' => false, 'to' => true]], $result['changes']);

        // The history of the setting (SettingManager logs each write with it).
        self::assertArrayHasKey('hydra:totalItems', $this->get($uri.'/logs'));

        // Delete: dry run, then the setting is gone; its former group stays.
        $result = $this->send('DELETE', $uri.'?dryRun=1', Persona::ADMIN)->toArray();
        self::assertArrayHasKey('settings/'.$setting['id'].'/name', $result['changes']);
        $this->send('DELETE', $uri, Persona::ADMIN);
        self::assertResponseStatusCodeSame(204);
        self::assertFalse($this->connection()->fetchOne('SELECT id FROM settings WHERE id = ?', [$setting['id']]));
        $this->get('/api/admin/setting_groups/'.$group['id']);
    }

    /**
     * A secret value is never answered: neither by the item, the collection, the search, the export, a dry run, a
     * violation, the history, nor the logs; the ETag does not depend on it.
     */
    public function testSecretValueNeverLeaks(): void
    {
        $secret = 'Sec'.bin2hex(random_bytes(12));
        $other = 'Oth'.bin2hex(random_bytes(12));

        $response = $this->send('POST', '/api/admin/settings', Persona::ADMIN, ['name' => $this->token.'key', 'secret' => true, 'value' => $secret]);
        self::assertResponseStatusCodeSame(201);
        // The write is logged (with the setting, as the history stores it), without its value.
        self::assertSame(1, $this->assertNoLeak($response, $secret));
        $setting = $response->toArray();
        self::assertNull($setting['value']);
        self::assertTrue($setting['hasValue']);
        self::assertTrue($setting['secret']);
        $uri = '/api/admin/settings/'.$setting['id'];
        self::assertSame($secret, $this->connection()->fetchOne('SELECT value FROM settings WHERE id = ?', [$setting['id']]));

        $etag = $this->etag($uri);
        foreach ([$uri, '/api/admin/settings?search='.$this->token, '/api/admin/search?search='.$this->token, '/api/admin/settings/export', $uri.'/logs'] as $read) {
            $this->assertNoLeak($this->send('GET', $read, Persona::ADMIN), $secret);
            self::assertResponseIsSuccessful();
        }
        self::assertSame(0, $this->get('/api/admin/settings?search='.$secret)['hydra:totalItems']);

        // A dry run reports a given value as a change without values, equal to the stored one or not.
        foreach ([$secret, $other] as $value) {
            $response = $this->send('PATCH', $uri.'?dryRun=1', Persona::ADMIN, ['value' => $value]);
            $this->assertNoLeak($response, $secret);
            self::assertSame(['settings/'.$setting['id'].'/value' => ['from' => null, 'to' => null]], $response->toArray()['changes']);
        }
        $response = $this->send('POST', '/api/admin/settings?dryRun=1', Persona::ADMIN, ['name' => $this->token.'dry', 'secret' => true, 'value' => $secret]);
        $this->assertNoLeak($response, $secret);
        self::assertSame(['from' => null, 'to' => null], $response->toArray()['changes']['settings/new/value']);

        // A violation of a secret value does not hold it.
        $this->assertNoLeak($this->send('PATCH', $uri, Persona::ADMIN, ['type' => 8, 'value' => $secret.' x']), $secret);
        self::assertSame(['value'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));

        // A new value: same answer, same ETag.
        $response = $this->send('PATCH', $uri, Persona::ADMIN, ['value' => $other], ['If-Match' => $etag]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(1, $this->assertNoLeak($response, $other));
        self::assertSame($etag, $response->getHeaders()['etag'][0] ?? null);
        self::assertSame($other, $this->connection()->fetchOne('SELECT value FROM settings WHERE id = ?', [$setting['id']]));
        $this->assertNoLeak($this->send('GET', $uri.'/logs', Persona::ADMIN), $other);

        // The stored value is never validated: a dry run answers the same whatever the type or the candidates.
        $answers = [];
        $patches = [['type' => 15, 'defaultValues' => $other.',x'], ['type' => 15, 'defaultValues' => 'x,y'], ['type' => 1], ['type' => 6], ['type' => 7], ['type' => 8], ['type' => 9], ['type' => 23], ['type' => 26]];
        foreach ($patches as $patch) {
            $response = $this->send('PATCH', $uri.'?dryRun=1', Persona::ADMIN, $patch, readOnly: true);
            // The candidates are echoed back as the new defaultValues: no leak check here.
            self::assertSame(200, $response->getStatusCode(), json_encode($patch, \JSON_THROW_ON_ERROR));
            $answers[] = $response->toArray()['changes']['settings/'.$setting['id'].'/value'] ?? null;
        }
        self::assertSame(array_fill(0, \count($patches), ['from' => null, 'to' => null]), $answers);

        // Another type without a given value: the secret value is cleared, never checked.
        $response = $this->send('PATCH', $uri, Persona::ADMIN, ['type' => 6]);
        self::assertResponseStatusCodeSame(200);
        self::assertFalse($response->toArray()['hasValue']);
        self::assertNull($this->connection()->fetchOne('SELECT value FROM settings WHERE id = ?', [$setting['id']]));

        // Made non-secret with a given value, even the stored one: kept.
        $this->send('PATCH', $uri, Persona::ADMIN, ['type' => 0, 'value' => $other]);
        $response = $this->send('PATCH', $uri, Persona::ADMIN, ['secret' => false, 'value' => $other])->toArray();
        self::assertSame([false, $other], [$response['secret'], $response['value']]);

        // Made non-secret without a value: cleared, never revealed.
        $this->send('PATCH', $uri, Persona::ADMIN, ['secret' => true]);
        self::assertSame($other, $this->connection()->fetchOne('SELECT value FROM settings WHERE id = ?', [$setting['id']]));
        $response = $this->send('PATCH', $uri, Persona::ADMIN, ['secret' => false]);
        $this->assertNoLeak($response, $other);
        self::assertFalse($response->toArray()['hasValue']);
        self::assertNull($this->connection()->fetchOne('SELECT value FROM settings WHERE id = ?', [$setting['id']]));
    }

    public function testDocumentValue(): void
    {
        $em = $this->em();
        $document = (new Document())->setFilename($this->token.'.pdf')->setMimeType('application/pdf')->setFolder('apitest');
        $em->persist($document);
        $em->flush();
        $this->document = (int) $document->getId();

        $this->send('POST', '/api/admin/settings', Persona::ADMIN, ['name' => $this->token.'logo', 'type' => 9, 'value' => 999999999]);
        self::assertSame(['value'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));
        $setting = $this->send('POST', '/api/admin/settings', Persona::ADMIN, ['name' => $this->token.'logo', 'type' => 9, 'value' => $this->document])->toArray();
        self::assertSame($this->document, $setting['value']);
        self::assertSame($this->document, $this->get('/api/admin/settings/'.$setting['id'])['value']);
        self::assertNull($this->send('PATCH', '/api/admin/settings/'.$setting['id'], Persona::ADMIN, ['value' => null])->toArray()['value']);
    }

    public function testGroups(): void
    {
        $group = $this->send('POST', '/api/admin/setting_groups', Persona::ADMIN, ['name' => ' '.$this->token.' Mail '])->toArray();
        self::assertSame($this->token.' Mail', $group['name']);
        self::assertFalse($group['inMenu']);
        $other = $this->send('POST', '/api/admin/setting_groups', Persona::ADMIN, ['name' => $this->token.' Other'])->toArray();
        $groupUri = '/api/admin/setting_groups/'.$group['id'];
        $setting = $this->send('POST', '/api/admin/settings', Persona::ADMIN, ['name' => $this->token.'sender', 'settingGroup' => $group['id']])->toArray();

        $this->send('POST', '/api/admin/setting_groups', Persona::ADMIN, ['name' => $this->token.' Other']);
        self::assertSame(['name'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));
        $this->send('PATCH', $groupUri, Persona::ADMIN, ['name' => $this->token.' Other']);
        self::assertSame(['name'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));
        $this->send('PATCH', $groupUri, Persona::ADMIN, ['name' => null]);
        self::assertSame(['name'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));
        $etag = $this->etag($groupUri);
        $item = $this->send('PATCH', $groupUri, Persona::ADMIN, ['name' => $this->token.' Mailer', 'inMenu' => true], ['If-Match' => $etag])->toArray();
        self::assertSame([$this->token.' Mailer', true], [$item['name'], $item['inMenu']]);
        $this->send('PATCH', $groupUri, Persona::ADMIN, ['inMenu' => false], ['If-Match' => $etag]);
        self::assertProblemJson(412);
        self::assertSame([$group['id'], $other['id']], array_column($this->get('/api/admin/setting_groups?search='.$this->token)['hydra:member'], 'id'));
        self::assertArrayHasKey('hydra:totalItems', $this->get($groupUri.'/logs'));

        $this->send('POST', '/api/admin/setting_groups', Persona::EDITOR, ['name' => $this->token.' denied']);
        self::assertProblemJson(403);
        $this->send('DELETE', $groupUri, Persona::EDITOR);
        self::assertProblemJson(404);
        $this->send('DELETE', $groupUri, Persona::ADMIN, readOnly: true);
        self::assertProblemJson(403);

        // Deleting a group keeps its settings, without group.
        $result = $this->send('DELETE', $groupUri.'?dryRun=1', Persona::ADMIN, readOnly: true)->toArray();
        self::assertCount(1, $result['warnings']);
        $this->send('DELETE', $groupUri, Persona::ADMIN);
        self::assertResponseStatusCodeSame(204);
        self::assertNull($this->get('/api/admin/settings/'.$setting['id'])['settingGroup']);
    }

    public function testImportAndExport(): void
    {
        $entry = fn (string $name, mixed $value, bool $secret = false) => [
            'name' => $this->token.$name,
            'type' => 0,
            'secret' => $secret,
            'settingGroup' => ['name' => $this->token.' group', 'inMenu' => true],
            'value' => $value,
        ];
        $secret = 'Sec'.bin2hex(random_bytes(12));

        // Dry run: planned changes without the secret value, nothing saved.
        $response = $this->send('POST', '/api/admin/settings/import?dryRun=1', Persona::ADMIN, ['settings' => [$entry('one', 'One'), $entry('key', $secret, true)]]);
        self::assertResponseStatusCodeSame(200);
        $this->assertNoLeak($response, $secret);
        self::assertNotSame([], $response->toArray()['changes']);
        self::assertSame(0, $this->storedSettings());

        // One invalid entry: nothing saved.
        $this->send('POST', '/api/admin/settings/import', Persona::ADMIN, ['settings' => [$entry('one', 'One'), [...$entry('two', 'x'), 'type' => 16]]]);
        self::assertSame(['[1][type]'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));
        self::assertSame(0, $this->storedSettings());
        $this->send('POST', '/api/admin/settings/import', Persona::ADMIN, ['settings' => ['name' => 'x']]);
        self::assertProblemJson(422);

        $response = $this->send('POST', '/api/admin/settings/import', Persona::ADMIN, ['settings' => [$entry('one', 'One'), $entry('key', $secret, true)]]);
        self::assertResponseStatusCodeSame(200);
        $this->assertNoLeak($response, $secret);
        self::assertSame([$this->token.'one', $this->token.'key'], array_column($response->toArray()['settings'], 'name'));
        self::assertSame(['One', null], array_column($response->toArray()['settings'], 'value'));
        self::assertSame(2, $this->storedSettings());
        $groupId = $response->toArray()['settings'][0]['settingGroup'];

        // The export of the group, without values; a re-import keeps the stored values.
        $response = $this->send('GET', '/api/admin/settings/export?group='.$groupId, Persona::ADMIN);
        self::assertResponseStatusCodeSame(200);
        $this->assertNoLeak($response, $secret);
        self::assertStringStartsWith('attachment; filename=settings_', $response->getHeaders()['content-disposition'][0] ?? '');
        $exported = $response->toArray();
        self::assertEqualsCanonicalizing([$this->token.'one', $this->token.'key'], array_column($exported, 'name'));
        foreach ($exported as $setting) {
            self::assertArrayNotHasKey('value', $setting);
        }
        $exported[0]['description'] = 'Imported again';
        $this->send('POST', '/api/admin/settings/import', Persona::ADMIN, ['settings' => $exported]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame($secret, $this->connection()->fetchOne('SELECT value FROM settings WHERE name = ?', [$this->token.'key']));
        self::assertSame('One', $this->connection()->fetchOne('SELECT value FROM settings WHERE name = ?', [$this->token.'one']));
        // An import never validates a stored secret value: the same answer whatever the candidates.
        $answers = [];
        foreach ([$secret.',x', 'x,y'] as $choices) {
            $response = $this->send('POST', '/api/admin/settings/import?dryRun=1', Persona::ADMIN, ['settings' => [['name' => $this->token.'key', 'type' => 15, 'defaultValues' => $choices]]]);
            self::assertResponseStatusCodeSame(200);
            $changes = $response->toArray()['changes'];
            $answers[] = array_values(array_filter($changes, fn (string $key) => str_ends_with($key, '/value'), \ARRAY_FILTER_USE_KEY));
        }
        self::assertSame([[['from' => null, 'to' => null]], [['from' => null, 'to' => null]]], $answers);
        $this->send('GET', '/api/admin/settings/export?group=999999999', Persona::ADMIN);
        self::assertProblemJson(404);

        // Without the settings role; a read-only token only dry runs.
        $this->send('GET', '/api/admin/settings/export', Persona::EDITOR);
        self::assertProblemJson(403);
        $this->send('POST', '/api/admin/settings/import', Persona::EDITOR, ['settings' => []]);
        self::assertProblemJson(403);
        $this->send('POST', '/api/admin/settings/import', Persona::ADMIN, ['settings' => [$entry('three', 'Three')]], readOnly: true);
        self::assertProblemJson(403);
        $this->send('POST', '/api/admin/settings/import?dryRun=1', Persona::ADMIN, ['settings' => [$entry('three', 'Three')]], readOnly: true);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(2, $this->storedSettings());
    }

    /**
     * ROLE_ACCESS_SETTINGS is an administration role by default (`roadiz_api.admin.administration_roles`): a token
     * without administration reads and writes no setting, even in a batch (rolled back), nor dry runs.
     */
    public function testTokenWithoutAdministrationIsRefused(): void
    {
        $setting = $this->send('POST', '/api/admin/settings', Persona::SUPERADMIN, ['name' => $this->token.'admin'])->toArray();
        $group = $this->send('POST', '/api/admin/setting_groups', Persona::SUPERADMIN, ['name' => $this->token.' admin'])->toArray();
        $secret = self::personaApiToken(Persona::SUPERADMIN, administration: false)['secret'];
        $request = function (string $method, string $uri, array $body = []) use ($secret): void {
            $options = ['auth_bearer' => $secret];
            if ('GET' !== $method && 'DELETE' !== $method) {
                $options['json'] = $body;
                $options['headers'] = ['Content-Type' => 'PATCH' === $method ? 'application/merge-patch+json' : 'application/ld+json'];
            }
            self::createClient()->request($method, $uri, $options);
        };

        foreach (['/api/admin/settings', '/api/admin/setting_groups', '/api/admin/settings/export'] as $uri) {
            $request('GET', $uri);
            self::assertProblemJson(403);
        }
        foreach (['/api/admin/settings', '/api/admin/settings?dryRun=1', '/api/admin/setting_groups'] as $uri) {
            $request('POST', $uri, ['name' => $this->token.'denied']);
            self::assertProblemJson(403);
        }
        $request('POST', '/api/admin/settings/import', ['settings' => []]);
        self::assertProblemJson(403);
        $request('PATCH', '/api/admin/settings/'.$setting['id'], ['value' => 'x']);
        self::assertProblemJson(404);
        $request('DELETE', '/api/admin/setting_groups/'.$group['id']);
        self::assertProblemJson(404);

        // In a batch: the tag created first is rolled back.
        self::createClient()->request('POST', '/api/admin/batch', ['auth_bearer' => $secret, 'json' => ['operations' => [
            ['method' => 'POST', 'path' => '/api/admin/tags', 'body' => ['tagName' => $this->token.'tag']],
            ['method' => 'POST', 'path' => '/api/admin/settings', 'body' => ['name' => $this->token.'batch']],
        ]]]);
        self::assertSame(1, self::assertProblemJson(403)['operationIndex'] ?? null);
        self::assertFalse($this->connection()->fetchOne('SELECT id FROM tags WHERE tag_name LIKE ?', [$this->token.'%']));
        self::assertSame(1, $this->storedSettings());
    }

    /**
     * Neither the response nor the log records of the last request hold the value.
     *
     * @return int the number of records logged with a setting
     */
    private function assertNoLeak(ResponseInterface $response, string $value): int
    {
        self::assertStringNotContainsString($value, $response->getContent(false));
        self::assertStringNotContainsString($value, json_encode($response->getHeaders(false), \JSON_THROW_ON_ERROR));
        $handler = static::getContainer()->get('monolog.handler.test');
        self::assertInstanceOf(TestHandler::class, $handler);
        $count = 0;
        foreach ($handler->getRecords() as $record) {
            self::assertStringNotContainsString($value, $record->message.json_encode(array_map(fn (mixed $item) => \is_object($item) ? $item::class : $item, $record->context)));
            if (($record->context['entity'] ?? null) instanceof Setting) {
                ++$count;
            }
        }

        return $count;
    }

    /**
     * @param array<string, mixed>  $body
     * @param array<string, string> $headers
     */
    private function send(string $method, string $uri, Persona $persona, array $body = [], array $headers = [], bool $readOnly = false): ResponseInterface
    {
        $options = ['auth_bearer' => self::personaApiToken($persona, $readOnly)['secret'], 'headers' => $headers];
        if ('DELETE' !== $method && 'GET' !== $method) {
            $options['json'] = $body;
            $options['headers']['Content-Type'] = 'PATCH' === $method ? 'application/merge-patch+json' : 'application/ld+json';
        }
        $response = self::createClient()->request($method, $uri, $options);
        $response->getContent(false);

        return $response;
    }

    /**
     * @return array<string, mixed>
     */
    private function get(string $uri): array
    {
        $response = self::createClient()->request('GET', $uri, ['auth_bearer' => self::personaApiToken(Persona::ADMIN)['secret']]);
        self::assertResponseStatusCodeSame(200);

        return $response->toArray();
    }

    private function etag(string $uri): string
    {
        $response = self::createClient()->request('GET', $uri, ['auth_bearer' => self::personaApiToken(Persona::ADMIN)['secret']]);
        self::assertResponseStatusCodeSame(200);

        return $response->getHeaders()['etag'][0] ?? '';
    }

    private function storedSettings(): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM settings WHERE name LIKE ?', [$this->token.'%']);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function connection(): Connection
    {
        return $this->em()->getConnection();
    }
}
