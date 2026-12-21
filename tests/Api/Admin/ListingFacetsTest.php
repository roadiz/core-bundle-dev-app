<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Zenstruck\Foundry\Test\Factories;

/**
 * `GET /api/admin/listings/{key}/facets`: readable nodes counted by value, with the same filters
 * and chroot as `/api/admin/nodes`, facets on node-type fields following the field filter rules.
 */
final class ListingFacetsTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    private const string URI = '/api/admin/listings/RZ%5CRoadiz%5CCoreBundle%5CEntity%5CNode/facets';

    /**
     * @return iterable<string, array{Persona, string, string}>
     */
    public static function parityProvider(): iterable
    {
        foreach ([Persona::EDITOR, Persona::EDITOR_CHROOTED, Persona::ADMIN] as $persona) {
            yield $persona->value.' status, visible' => [$persona, 'facets[]=status&facets[]=visible', ''];
            yield $persona->value.' filtered' => [$persona, 'facets[]=status&facets[]=visible', 'nodeType=Page&status[]=draft&status[]=published'];
            yield $persona->value.' fields' => [$persona, 'facets[]=fields.layout&facets[]=fields.stickytest&facets[]=status', 'nodeType=Page'];
        }
    }

    /**
     * Each count is the total of `/api/admin/nodes` filtered on the value.
     *
     * @dataProvider parityProvider
     */
    public function testCountsMatchCollection(Persona $persona, string $facets, string $query): void
    {
        $response = $this->facets($persona, $facets.'&'.$query);
        self::assertSame([], $response['capped']);
        self::assertNotSame([], $response['facets']['status']);

        foreach ($response['facets'] as $name => $values) {
            foreach ($values as ['value' => $value, 'count' => $count]) {
                if (null === $value) {
                    continue;
                }
                $value = \is_bool($value) ? ($value ? 'true' : 'false') : rawurlencode((string) $value);
                $filter = match ($name) {
                    // A status facet with a status filter: the facet value replaces the filter.
                    'status' => 'status[]='.$value.'&'.preg_replace('/(^|&)status\[\]=[a-z]+/', '', $query),
                    'visible' => 'visible='.$value.'&'.$query,
                    default => $name.'[eq]='.$value.'&'.$query,
                };
                self::assertSame($count, $this->total($persona, $filter), $name.' = '.$value);
            }
        }
    }

    /**
     * A chrooted user only counts the nodes of its chroot.
     */
    public function testChrootedUserStaysInsideChroot(): void
    {
        $values = fn (Persona $persona) => array_column($this->facets($persona, 'facets[]=fields.boolean_field&nodeType=BasicBlock')['facets']['fields.boolean_field'], 'count', 'value');

        self::assertGreaterThanOrEqual(1, $values(Persona::EDITOR)[1] ?? 0);
        self::assertArrayNotHasKey(1, $values(Persona::EDITOR_CHROOTED));
    }

    /**
     * With `locale`, field facets only count the node-sources of this language.
     */
    public function testFieldFacetsFollowLocale(): void
    {
        $facet = fn (string $locale) => $this->facets(Persona::EDITOR, 'facets[]=fields.sticky&nodeType=Fields&locale='.$locale)['facets']['fields.sticky'];

        self::assertSame([['value' => true, 'count' => 1]], $facet('en'));
        self::assertSame([], $facet('fr'));
    }

    public function testCatalogueListsFacets(): void
    {
        $response = self::createClient()->request('GET', '/api/admin/listings?itemsPerPage=100', [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
        ]);
        $listings = array_column($response->toArray()['hydra:member'], 'facets', 'key');

        self::assertSame(['status', 'visible', 'fields.{field}'], $listings['RZ\Roadiz\CoreBundle\Entity\Node']);
        self::assertSame([], $listings['RZ\Roadiz\CoreBundle\Entity\Tag']);
    }

    public function testAccess(): void
    {
        self::createClient()->request('GET', self::URI.'?facets[]=status');
        self::assertProblemJson(401);

        $request = fn (string $uri, Persona $persona = Persona::EDITOR) => self::createClient()->request('GET', $uri, [
            'auth_bearer' => self::personaApiToken($persona)['secret'],
        ]);
        $request(self::URI.'?facets[]=status', Persona::BACKEND_MINIMAL);
        self::assertProblemJson(403);
        $request('/api/admin/listings/RZ%5CRoadiz%5CCoreBundle%5CEntity%5CTag/facets?facets[]=status');
        self::assertProblemJson(404);
        $request('/api/admin/listings/Unknown/facets?facets[]=status');
        self::assertProblemJson(404);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidProvider(): iterable
    {
        yield 'no facet' => [''];
        yield 'unknown facet' => ['facets[]=locked'];
        yield 'field without node-type' => ['facets[]=fields.layout'];
        yield 'field of several node-types' => ['facets[]=fields.layout&nodeType[]=Page&nodeType[]=Fields'];
        yield 'invalid filter' => ['facets[]=status&status[]=unknown'];
    }

    /**
     * @dataProvider invalidProvider
     */
    public function testInvalidIs400(string $query): void
    {
        self::createClient()->request('GET', self::URI.'?'.$query, ['auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret']]);
        self::assertProblemJson(400);
    }

    /**
     * Unknown, refused and non-facetable fields get the same answer: the error does not reveal
     * the field.
     */
    public function testHiddenFieldIsAnUnknownField(): void
    {
        $detail = function (string $field, Persona $persona): mixed {
            self::createClient()->request('GET', self::URI.'?nodeType=Fields&facets[]=fields.'.$field, ['auth_bearer' => self::personaApiToken($persona)['secret']]);

            return self::assertProblemJson(400)['detail'] ?? null;
        };

        // `custom_form` is refused to editors (ROLE_ACCESS_CUSTOMFORMS), and is a relation.
        self::assertSame('"custom_form" is not a facetable field of node-type "Fields".', $detail('custom_form', Persona::EDITOR));
        self::assertSame('"custom_form" is not a facetable field of node-type "Fields".', $detail('custom_form', Persona::ADMIN));
        self::assertSame('"unknown" is not a facetable field of node-type "Fields".', $detail('unknown', Persona::EDITOR));
        self::assertSame('"sub_title" is not a facetable field of node-type "Fields".', $detail('sub_title', Persona::EDITOR));
    }

    /**
     * @return array{facets: array<string, list<array{value: string|bool|null, count: int}>>, capped: list<string>}
     */
    private function facets(Persona $persona, string $query): array
    {
        $response = self::createClient()->request('GET', self::URI.'?'.$query, ['auth_bearer' => self::personaApiToken($persona)['secret']]);
        self::assertResponseIsSuccessful();
        /** @var array{facets: array<string, list<array{value: string|bool|null, count: int}>>, capped: list<string>} $facets */
        $facets = $response->toArray();

        return $facets;
    }

    private function total(Persona $persona, string $query): int
    {
        $response = self::createClient()->request('GET', '/api/admin/nodes?itemsPerPage=1&'.$query, ['auth_bearer' => self::personaApiToken($persona)['secret']]);
        self::assertResponseIsSuccessful();

        return $response->toArray()['hydra:totalItems'];
    }
}
