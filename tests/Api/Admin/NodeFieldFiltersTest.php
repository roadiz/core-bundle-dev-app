<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\GeneratedEntity\NSPage;
use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\ORM\EntityManagerInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * `GET /api/admin/nodes?nodeType={type}&fields.{field}[operator]=`: values of the node-type fields
 * stored in a column, typed by field type, inside the user's chroot, among the fields the user may
 * view (NodeTypeFieldVoter::VIEW). Also `locale` and `exists[source|tags]`.
 */
final class NodeFieldFiltersTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function filterProvider(): iterable
    {
        $fields = 'Fields test node';
        yield 'text equals' => ['fields.sub_title[eq]=All%20field%20types%20coverage', [$fields]];
        yield 'text contains, case insensitive' => ['fields.sub_title[contains]=TYPES%20cov', [$fields]];
        yield 'text contains, wildcards escaped' => ['fields.sub_title[contains]=%25', []];
        yield 'text in' => ['fields.country[in][]=DE&fields.country[in][]=FR', [$fields]];
        yield 'text not equal' => ['fields.country[eq]=DE', []];
        yield 'colour contains' => ['fields.color[contains]=00ff', [$fields]];
        yield 'choice equals' => ['fields.layout[eq]=dark', [$fields]];
        yield 'choice in' => ['fields.layout[in][]=transparent', []];
        yield 'boolean true' => ['fields.sticky[eq]=true', [$fields]];
        yield 'boolean false' => ['fields.sticky[eq]=0', []];
        yield 'boolean false matches' => ['fields.stickytest[eq]=false', [$fields]];
        yield 'integer between' => ['fields.price[between]=100..10000', [$fields]];
        yield 'integer greater than' => ['fields.price[gt]=10000', []];
        yield 'integer lower than' => ['fields.price[lt]=100', []];
        yield 'decimal greater than' => ['fields.amount[gt]=99.5', [$fields]];
        yield 'date lower than' => ['fields.date[lt]=now', [$fields]];
        yield 'date greater than' => ['fields.date[gt]=now', []];
        yield 'datetime between' => ['fields.datetime[between]=2000-01-01..2100-01-01', [$fields]];
        yield 'conditions are combined' => ['fields.sticky[eq]=true&fields.country[eq]=DE', []];
        yield 'operators are combined' => ['fields.price[gt]=99&fields.price[lt]=10001', [$fields]];
    }

    /**
     * @dataProvider filterProvider
     *
     * @param list<string> $titles
     */
    public function testFilters(string $query, array $titles): void
    {
        self::assertSame($titles, $this->titles(Persona::EDITOR, 'nodeType=Fields&'.$query));
    }

    /**
     * Fixtures only have node-sources in the default translation (`en`).
     *
     * @return iterable<string, array{string, list<string>}>
     */
    public static function existsProvider(): iterable
    {
        $fields = 'Fields test node';
        yield 'source in any language' => ['nodeType=Fields&exists[source]=true', [$fields]];
        yield 'no source at all' => ['nodeType=Fields&exists[source]=false', []];
        yield 'source in a language' => ['nodeType=Fields&locale=en&exists[source]=true', [$fields]];
        yield 'no source in a language' => ['nodeType=Fields&locale=fr&exists[source]=true', []];
        yield 'missing translation' => ['nodeType=Fields&locale=fr&exists[source]=false', [$fields]];
        yield 'translated' => ['nodeType=Fields&locale=en&exists[source]=false', []];
        yield 'locale alone filters nothing' => ['nodeType=Fields&locale=fr', [$fields]];
        yield 'field in a language' => ['nodeType=Fields&locale=en&fields.sticky[eq]=true', [$fields]];
        yield 'field in a language without source' => ['nodeType=Fields&locale=fr&fields.sticky[eq]=true', []];
        yield 'tagged' => ['nodeType=Article&exists[tags]=true', ['Article 1', 'Article 2', 'Article 3']];
        yield 'untagged' => ['nodeType=Article&search=Article%202&exists[tags]=false', ['Article 20']];
    }

    /**
     * @dataProvider existsProvider
     *
     * @param list<string> $titles
     */
    public function testExistsFilters(string $query, array $titles): void
    {
        self::assertSame($titles, $this->titles(Persona::EDITOR, $query));
    }

    /**
     * A chrooted user only gets the nodes of its chroot, totals included.
     */
    public function testChrootedUserStaysInsideChroot(): void
    {
        $query = 'nodeType=Page&fields.sub_title[in][]='.rawurlencode($this->subTitle('Page level 1'))
            .'&fields.sub_title[in][]='.rawurlencode($this->subTitle('Page level 3'));

        self::assertSame(['Page level 1', 'Page level 3'], $this->titles(Persona::EDITOR, $query));
        self::assertSame(['Page level 3'], $this->titles(Persona::EDITOR_CHROOTED, $query));
        self::assertSame(['Hero block'], $this->titles(Persona::EDITOR, 'nodeType=BasicBlock&fields.boolean_field[eq]=true'));
        self::assertSame([], $this->titles(Persona::EDITOR_CHROOTED, 'nodeType=BasicBlock&fields.boolean_field[eq]=true'));
    }

    /**
     * A field the user may not view, a field without column and an unknown field get the same
     * answer: the error does not reveal the field.
     */
    public function testHiddenFieldIsAnUnknownField(): void
    {
        $detail = fn (string $field, Persona $persona) => $this->problem($persona, 'nodeType=Fields&fields.'.$field.'[eq]=1')['detail'] ?? null;

        // `custom_form` is refused to editors (ROLE_ACCESS_CUSTOMFORMS), and is a relation.
        self::assertSame('"custom_form" is not a filterable field of node-type "Fields".', $detail('custom_form', Persona::EDITOR));
        self::assertSame('"custom_form" is not a filterable field of node-type "Fields".', $detail('custom_form', Persona::ADMIN));
        self::assertSame('"unknown" is not a filterable field of node-type "Fields".', $detail('unknown', Persona::EDITOR));
        self::assertSame('"settings" is not a filterable field of node-type "Fields".', $detail('settings', Persona::EDITOR));
        self::assertSame('"content" is not a filterable field of node-type "Fields".', $detail('content', Persona::EDITOR));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidFilterProvider(): iterable
    {
        yield 'no node-type' => ['fields.sub_title[eq]=a'];
        yield 'several node-types' => ['nodeType[]=Fields&nodeType[]=Page&fields.sub_title[eq]=a'];
        yield 'unknown node-type' => ['nodeType=Unknown&fields.sub_title[eq]=a'];
        yield 'not a map' => ['nodeType=Fields&fields.sub_title=a'];
        yield 'operator of another type' => ['nodeType=Fields&fields.sticky[contains]=a'];
        yield 'unknown operator' => ['nodeType=Fields&fields.price[like]=1'];
        yield 'empty value' => ['nodeType=Fields&fields.sub_title[eq]='];
        yield 'list for a single value' => ['nodeType=Fields&fields.sub_title[eq][]=a'];
        yield 'bad boolean' => ['nodeType=Fields&fields.sticky[eq]=maybe'];
        yield 'bad integer' => ['nodeType=Fields&fields.price[gt]=1.5'];
        yield 'bad decimal' => ['nodeType=Fields&fields.amount[gt]=1e3'];
        yield 'bad date' => ['nodeType=Fields&fields.date[lt]=not-a-date'];
        yield 'one bound' => ['nodeType=Fields&fields.price[between]=1'];
        yield 'empty bound' => ['nodeType=Fields&fields.price[between]=1..'];
        yield 'too many values' => ['nodeType=Fields&'.str_repeat('fields.country[in][]=FR&', 101)];
        yield 'unknown locale' => ['locale=xx'];
        yield 'bad exists value' => ['exists[tags]=maybe'];
    }

    /**
     * @dataProvider invalidFilterProvider
     */
    public function testInvalidFilterIs400(string $query): void
    {
        $this->problem(Persona::EDITOR, $query);
    }

    /**
     * @return array<string> node-source titles of the matching nodes, sorted by node id
     */
    private function titles(Persona $persona, string $query): array
    {
        $response = self::createClient()->request('GET', '/api/admin/nodes?itemsPerPage=50&'.$query, [
            'auth_bearer' => self::personaApiToken($persona)['secret'],
        ]);
        self::assertResponseIsSuccessful();
        $collection = $response->toArray();
        self::assertCount($collection['hydra:totalItems'], $collection['hydra:member']);

        return array_map(fn (array $member) => $member['sources'][0]['title'], $collection['hydra:member']);
    }

    /**
     * @return array<string, mixed>
     */
    private function problem(Persona $persona, string $query): array
    {
        self::createClient()->request('GET', '/api/admin/nodes?'.$query, [
            'auth_bearer' => self::personaApiToken($persona)['secret'],
        ]);

        return self::assertProblemJson(400);
    }

    private function subTitle(string $title): string
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $page = $em->getRepository(NSPage::class)->findOneBy(['title' => $title]);
        self::assertInstanceOf(NSPage::class, $page);
        self::assertIsString($page->getSubTitle());

        return $page->getSubTitle();
    }
}
