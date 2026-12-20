<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\Document;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * Attributes and attribute groups (AttributeManager): read, written, translated, imported and exported as in the
 * back-office. Persona::ADMIN holds ROLE_ACCESS_ATTRIBUTES(_DELETE), Persona::EDITOR does not.
 */
final class AttributesTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    /** Unique prefix of the attributes and groups of a test. */
    private string $token;
    /** @var list<int> */
    private array $documents = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->token = 'apiat'.substr(md5(uniqid('', true)), 0, 10);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $connection = $this->connection();
        $connection->executeStatement('DELETE FROM attributes WHERE code LIKE ?', [$this->token.'%']);
        $connection->executeStatement('DELETE FROM attribute_groups WHERE canonical_name LIKE ?', [$this->token.'%']);
        $connection->executeStatement('DELETE FROM documents WHERE id IN (:ids)', ['ids' => [0, ...$this->documents]], ['ids' => ArrayParameterType::INTEGER]);

        parent::tearDown();
    }

    public function testAttributeCrud(): void
    {
        $group = $this->send('POST', '/api/admin/attribute_groups', Persona::ADMIN, ['canonicalName' => $this->token.' Group']);
        self::assertResponseStatusCodeSame(201);
        $group = $group->toArray();
        self::assertSame($this->token.'-group', $group['canonicalName']);
        $first = $this->createDocument('first');
        $second = $this->createDocument('second');

        // The back-office only stores hexadecimal colors and known types; an unknown group is a 404.
        $this->send('POST', '/api/admin/attributes', Persona::ADMIN, ['code' => $this->token.'-red', 'color' => 'red', 'type' => 99]);
        self::assertEqualsCanonicalizing(['color', 'type'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));
        $this->send('POST', '/api/admin/attributes', Persona::ADMIN, ['code' => $this->token.'-nogroup', 'group' => 999999999]);
        self::assertProblemJson(404);

        $response = $this->send('POST', '/api/admin/attributes', Persona::ADMIN, [
            'code' => $this->token.' Size',
            'type' => 8,
            'color' => '#00ff00',
            'group' => $group['id'],
            'documents' => [$second, $first],
        ]);
        self::assertResponseStatusCodeSame(201);
        $attribute = $response->toArray();
        self::assertSame($this->token.'-size', $attribute['code']);
        self::assertSame($this->token.'-size', $attribute['label']);
        self::assertSame(8, $attribute['type']);
        self::assertSame($group['id'], $attribute['group']);
        self::assertSame([$second, $first], array_column($attribute['documents'], 'id'));
        $uri = '/api/admin/attributes/'.$attribute['id'];

        // A used or blank code; dry run creates nothing.
        $this->send('POST', '/api/admin/attributes', Persona::ADMIN, ['code' => $this->token.'-size']);
        self::assertSame(['code'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));
        $this->send('POST', '/api/admin/attributes', Persona::ADMIN, ['code' => '']);
        self::assertProblemJson(422);
        $result = $this->send('POST', '/api/admin/attributes?dryRun=1', Persona::ADMIN, ['code' => $this->token.'-dry'])->toArray();
        self::assertSame($this->token.'-dry', $result['changes']['attributes/new/code']['to']);
        self::assertFalse($this->connection()->fetchOne('SELECT id FROM attributes WHERE code = ?', [$this->token.'-dry']));

        // Listing filters.
        $list = $this->get('/api/admin/attributes?group='.$group['id'].'&search='.$this->token);
        self::assertSame([$attribute['id']], array_column($list['hydra:member'], 'id'));
        self::assertNull($list['hydra:member'][0]['documents']);

        // Merge-patch with ETag: references, reordered documents, an unknown key ignored.
        $etag = $this->etag($uri);
        $response = $this->send('PATCH', $uri, Persona::ADMIN, ['searchable' => true, 'group' => null, 'documents' => [$first], 'unknown' => 1], ['If-Match' => $etag]);
        self::assertResponseStatusCodeSame(200);
        self::assertTrue($response->toArray()['searchable']);
        self::assertNull($response->toArray()['group']);
        self::assertSame([$first], array_column($response->toArray()['documents'], 'id'));
        self::assertSame($this->etag($uri), $response->getHeaders()['etag'][0] ?? null);
        $this->send('PATCH', $uri, Persona::ADMIN, ['weight' => 3], ['If-Match' => $etag]);
        self::assertProblemJson(412);
        $this->send('PATCH', $uri, Persona::ADMIN, ['searchable' => null]);
        self::assertSame(['searchable'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));
        $this->send('PATCH', $uri, Persona::ADMIN, ['color' => '#12345']);
        self::assertSame(['color'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));
        $this->send('PATCH', $uri, Persona::ADMIN, ['group' => 'x']);
        self::assertProblemJson(422);

        // Without the attributes role: 403 on collections, 404 on items.
        $this->send('POST', '/api/admin/attributes', Persona::EDITOR, ['code' => $this->token.'-denied']);
        self::assertProblemJson(403);
        $this->send('PATCH', $uri, Persona::EDITOR, ['weight' => 1]);
        self::assertProblemJson(404);
        self::createClient()->request('GET', '/api/admin/attributes', ['auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret']]);
        self::assertProblemJson(403);

        // Read-only token: dry run only.
        $this->send('PATCH', $uri, Persona::ADMIN, ['weight' => 2], readOnly: true);
        self::assertProblemJson(403);
        $result = $this->send('PATCH', $uri.'?dryRun=1', Persona::ADMIN, ['weight' => 2], readOnly: true)->toArray();
        self::assertSame(['attributes/'.$attribute['id'].'/weight' => ['from' => 0, 'to' => 2]], $result['changes']);

        // The history of the attribute (AttributeManager logs each write with it).
        self::assertArrayHasKey('hydra:totalItems', $this->get($uri.'/logs'));

        // Delete: dry run, then the attribute is gone; its group stays.
        $result = $this->send('DELETE', $uri.'?dryRun=1', Persona::ADMIN)->toArray();
        self::assertArrayHasKey('attributes/'.$attribute['id'].'/code', $result['changes']);
        $this->send('DELETE', $uri, Persona::ADMIN);
        self::assertResponseStatusCodeSame(204);
        self::assertFalse($this->connection()->fetchOne('SELECT id FROM attributes WHERE id = ?', [$attribute['id']]));
    }

    public function testGroupsAndTranslations(): void
    {
        $group = $this->send('POST', '/api/admin/attribute_groups', Persona::ADMIN, ['canonicalName' => $this->token.'-colors'])->toArray();
        $other = $this->send('POST', '/api/admin/attribute_groups', Persona::ADMIN, ['canonicalName' => $this->token.'-other'])->toArray();
        $attribute = $this->send('POST', '/api/admin/attributes', Persona::ADMIN, ['code' => $this->token.'-shade', 'group' => $group['id']])->toArray();
        $groupUri = '/api/admin/attribute_groups/'.$group['id'];
        $uri = '/api/admin/attributes/'.$attribute['id'];

        // Group translated names are unique by locale.
        $item = $this->send('PATCH', $groupUri.'/translations/fr', Persona::ADMIN, ['name' => $this->token.' Couleurs']);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(['fr'], array_column($item->toArray()['translations'], 'locale'));
        $this->send('PATCH', '/api/admin/attribute_groups/'.$other['id'].'/translations/fr', Persona::ADMIN, ['name' => $this->token.' Couleurs']);
        self::assertSame(['translations[0].name'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));
        $this->send('PATCH', $groupUri, Persona::ADMIN, ['canonicalName' => $this->token.'-other']);
        self::assertSame(['canonicalName'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));
        self::assertSame($this->token.'-hues', $this->send('PATCH', $groupUri, Persona::ADMIN, ['canonicalName' => $this->token.' Hues'])->toArray()['canonicalName']);
        self::assertSame([$group['id'], $other['id']], array_column($this->get('/api/admin/attribute_groups?search='.$this->token)['hydra:member'], 'id'));

        // Attribute translations: label and options, created, updated, then deleted.
        $result = $this->send('PATCH', $uri.'/translations/fr?dryRun=1', Persona::ADMIN, ['label' => 'Teinte'])->toArray();
        self::assertSame(['attributes/'.$attribute['id'].'/translations/fr/label' => ['from' => null, 'to' => 'Teinte'], 'attributes/'.$attribute['id'].'/translations/fr/options' => ['from' => null, 'to' => []]], $result['changes']);
        $item = $this->send('PATCH', $uri.'/translations/fr', Persona::ADMIN, ['label' => 'Teinte', 'options' => ['rouge', 'bleu']]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame([['locale' => 'fr', 'label' => 'Teinte', 'options' => ['rouge', 'bleu']]], $item->toArray()['translations']);
        $this->send('PATCH', $uri.'/translations/en', Persona::ADMIN, ['label' => 'Shade']);
        self::assertResponseStatusCodeSame(201);
        $item = $this->send('PATCH', $uri.'/translations/fr', Persona::ADMIN, ['options' => null])->toArray();
        self::assertSame('Shade', $item['label']);
        self::assertSame(['en', 'fr'], array_column($item['translations'], 'locale'));
        self::assertNull($item['translations'][1]['options']);
        $this->send('PATCH', $uri.'/translations/fr', Persona::ADMIN, ['label' => str_repeat('a', 251)]);
        self::assertMatchesRegularExpression('/^translations\[\d]\.label$/', self::assertProblemJson(422)['violations'][0]['propertyPath']);

        $this->send('DELETE', $uri.'/translations/en', Persona::ADMIN);
        self::assertProblemJson(422);
        $this->send('DELETE', $uri.'/translations/fr', Persona::ADMIN);
        self::assertResponseStatusCodeSame(204);
        self::assertSame(['en'], array_column($this->get($uri)['translations'], 'locale'));

        // Deleting a group keeps its attributes, without group.
        $result = $this->send('DELETE', $groupUri.'?dryRun=1', Persona::ADMIN)->toArray();
        self::assertCount(1, $result['warnings']);
        $this->send('DELETE', $groupUri, Persona::ADMIN);
        self::assertResponseStatusCodeSame(204);
        self::assertNull($this->get($uri)['group']);
    }

    public function testImportAndExport(): void
    {
        $entry = fn (string $code, string $label) => [
            'code' => $this->token.'-'.$code,
            'type' => 0,
            'color' => '#ff0000',
            'group' => ['canonicalName' => $this->token.'-group', 'attributeGroupTranslations' => [['name' => $this->token.' group', 'translation' => ['locale' => 'en']]]],
            'attributeTranslations' => [['label' => $label, 'options' => null, 'translation' => ['locale' => 'en']]],
        ];

        // Dry run: planned changes, nothing saved.
        $result = $this->send('POST', '/api/admin/attributes/import?dryRun=1', Persona::ADMIN, ['attributes' => [$entry('one', 'One')]])->toArray();
        self::assertResponseStatusCodeSame(200);
        self::assertNotSame([], $result['changes']);
        self::assertSame(0, $this->storedAttributes());

        // One invalid entry: nothing saved.
        $invalid = $entry('two', 'Two');
        $invalid['attributeTranslations'][0]['translation']['locale'] = 'xx_unknown';
        $this->send('POST', '/api/admin/attributes/import', Persona::ADMIN, ['attributes' => [$entry('one', 'One'), $invalid]]);
        self::assertSame(['[1][attributeTranslations][0][translation][locale]'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));
        self::assertSame(0, $this->storedAttributes());
        // Not a list of entries.
        $this->send('POST', '/api/admin/attributes/import', Persona::ADMIN, ['attributes' => ['code' => 'x']]);
        self::assertProblemJson(422);

        $imported = $this->send('POST', '/api/admin/attributes/import', Persona::ADMIN, ['attributes' => [$entry('one', 'One'), $entry('two', 'Two')]]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([$this->token.'-one', $this->token.'-two'], array_column($imported->toArray()['attributes'], 'code'));
        self::assertSame(2, $this->storedAttributes());

        // The export reads back what was imported, in the import format.
        $response = self::createClient()->request('GET', '/api/admin/attributes/export', ['auth_bearer' => self::personaApiToken(Persona::ADMIN)['secret']]);
        self::assertResponseStatusCodeSame(200);
        self::assertStringStartsWith('attachment; filename=attributes_', $response->getHeaders()['content-disposition'][0] ?? '');
        $exported = array_values(array_filter($response->toArray(), fn (array $attribute) => str_starts_with($attribute['code'], $this->token)));
        self::assertSame([$this->token.'-one', $this->token.'-two'], array_column($exported, 'code'));
        $exported[0]['attributeTranslations'][0]['label'] = 'Uno';
        $this->send('POST', '/api/admin/attributes/import', Persona::ADMIN, ['attributes' => $exported]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(2, $this->storedAttributes());
        self::assertSame('Uno', $this->connection()->fetchOne('SELECT t.label FROM attribute_translations t INNER JOIN attributes a ON a.id = t.attribute_id WHERE a.code = ?', [$this->token.'-one']));

        // Without the attributes role; a read-only token only dry runs.
        self::createClient()->request('GET', '/api/admin/attributes/export', ['auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret']]);
        self::assertProblemJson(403);
        $this->send('POST', '/api/admin/attributes/import', Persona::EDITOR, ['attributes' => []]);
        self::assertProblemJson(403);
        $this->send('POST', '/api/admin/attributes/import', Persona::ADMIN, ['attributes' => [$entry('three', 'Three')]], readOnly: true);
        self::assertProblemJson(403);
        $this->send('POST', '/api/admin/attributes/import?dryRun=1', Persona::ADMIN, ['attributes' => [$entry('three', 'Three')]], readOnly: true);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(2, $this->storedAttributes());
    }

    /**
     * @param array<string, mixed>  $body
     * @param array<string, string> $headers
     */
    private function send(string $method, string $uri, Persona $persona, array $body = [], array $headers = [], bool $readOnly = false): ResponseInterface
    {
        $options = ['auth_bearer' => self::personaApiToken($persona, $readOnly)['secret'], 'headers' => $headers];
        if ('DELETE' !== $method) {
            $options['json'] = $body;
            $options['headers']['Content-Type'] = 'PATCH' === $method ? 'application/merge-patch+json' : 'application/ld+json';
        }

        return self::createClient()->request($method, $uri, $options);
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

    private function storedAttributes(): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM attributes WHERE code LIKE ?', [$this->token.'%']);
    }

    private function createDocument(string $name): int
    {
        $em = $this->em();
        $document = (new Document())->setFilename($this->token.'-'.$name.'.pdf')->setMimeType('application/pdf')->setFolder('apitest');
        $em->persist($document);
        $em->flush();
        $this->documents[] = (int) $document->getId();

        return (int) $document->getId();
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
