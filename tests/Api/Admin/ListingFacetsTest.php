<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\DoctrineTrait;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Redirection;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Logger\Entity\Log;
use Zenstruck\Foundry\Test\Factories;

/**
 * `GET /api/admin/listings/{key}/facets`: readable items counted by value, with the same rights and filters as the
 * collection of the listing. Nodes are counted with the same filters
 * and chroot as `/api/admin/nodes`, facets on node-type fields following the field filter rules.
 */
final class ListingFacetsTest extends ApiTestCase
{
    use DoctrineTrait;
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    private const string URI = '/api/admin/listings/RZ%5CRoadiz%5CCoreBundle%5CEntity%5CNode/facets';

    /** @var array<string, list<int>> ids to delete by table */
    private array $created = [];

    #[\Override]
    protected function tearDown(): void
    {
        $connection = self::connection();
        $connection->executeStatement("DELETE FROM log WHERE channel = 'facets'");
        foreach ($this->created as $table => $ids) {
            foreach ($ids as $id) {
                $connection->delete($table, ['id' => $id]);
            }
        }
        parent::tearDown();
    }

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
     * @return iterable<string, array{class-string, string, string}>
     */
    public static function otherListingProvider(): iterable
    {
        yield 'documents' => [Document::class, '/api/admin/documents', ''];
        yield 'documents filtered' => [Document::class, '/api/admin/documents', 'private=false&orphan=true'];
        yield 'tags' => [Tag::class, '/api/admin/tags', ''];
        yield 'tags filtered' => [Tag::class, '/api/admin/tags', 'visible=true'];
        yield 'folders' => [Folder::class, '/api/admin/folders', ''];
        yield 'users' => [User::class, '/api/admin/users', ''];
        yield 'redirections' => [Redirection::class, '/api/admin/redirections', ''];
        yield 'logs' => [Log::class, '/api/admin/logs', ''];
        yield 'logs filtered' => [Log::class, '/api/admin/logs', 'level=info'];
    }

    /**
     * Every facet of a listing has the name of a filter: each count is the total of the collection filtered on the value.
     *
     * @dataProvider otherListingProvider
     *
     * @param class-string $class
     */
    public function testCountsOfOtherListingsMatchTheirCollection(string $class, string $uri, string $query): void
    {
        $this->createFacetedItems();
        foreach ([Persona::ADMIN, Persona::EDITOR, Persona::EDITOR_CHROOTED, Persona::USER_MANAGER_CHROOTED] as $persona) {
            $get = fn (string $uri) => self::createClient()->request('GET', $uri, ['auth_bearer' => self::personaApiToken($persona)['secret']]);
            $listing = array_column($get('/api/admin/listings?itemsPerPage=100')->toArray()['hydra:member'], null, 'key')[$class] ?? null;
            $facetsUri = '/api/admin/listings/'.rawurlencode($class).'/facets?'.$query;
            if (null === $listing) {
                $get($facetsUri.'&facets[]=visible');
                self::assertProblemJson(403);
                continue;
            }
            self::assertEmpty(array_diff($listing['facets'], array_column($listing['filters'], 'name')));
            $facets = $get($facetsUri.implode('', array_map(fn (string $name) => '&facets[]='.$name, $listing['facets'])))->toArray()['facets'];
            self::assertSame($listing['facets'], array_keys($facets));
            if (Persona::ADMIN === $persona) {
                foreach ($facets as $name => $values) {
                    self::assertNotSame([], array_filter($values, fn (array $value) => null !== $value['value']), $name);
                }
            }
            foreach ($facets as $name => $values) {
                foreach (\array_slice($values, 0, 5) as ['value' => $value, 'count' => $count]) {
                    if (null === $value) {
                        continue;
                    }
                    $total = $get($uri.'?itemsPerPage=1&'.$query.'&'.http_build_query([$name => \is_bool($value) ? ($value ? 'true' : 'false') : $value]))->toArray()['hydra:totalItems'];
                    self::assertSame($total, $count, $persona->value.' '.$name.'='.json_encode($value));
                }
            }
        }
    }

    public function testCustomFormAnswers(): void
    {
        $em = self::em();
        $customForm = (new CustomForm())->setDisplayName('Facets '.uniqid());
        $em->persist($customForm);
        foreach (['fr', 'en', 'de'] as $locale) {
            $answer = new CustomFormAnswer();
            $answer->setCustomForm($customForm);
            $answer->setIp('127.0.0.1');
            $answer->setSubmittedAt(new \DateTime());
            $answer->setLocale($locale);
            $em->persist($answer);
        }
        $em->flush();
        $id = (int) $customForm->getId();
        $this->created['custom_forms'][] = $id;
        self::connection()->executeStatement("UPDATE custom_form_answers SET processed_at = NOW() WHERE custom_form_id = ? AND locale = 'fr'", [$id]);

        $get = fn (string $query) => self::createClient()->request('GET', '/api/admin/listings/'.rawurlencode(CustomFormAnswer::class).'/facets?facets[]=processed&facets[]=locale'.$query, ['auth_bearer' => self::personaApiToken(Persona::ADMIN)['secret']]);
        self::assertSame([
            'processed' => [['value' => false, 'count' => 2], ['value' => true, 'count' => 1]],
            'locale' => [['value' => 'de', 'count' => 1], ['value' => 'en', 'count' => 1], ['value' => 'fr', 'count' => 1]],
        ], $get('&customForm='.$id)->toArray()['facets']);
        self::assertSame([['value' => 'fr', 'count' => 1]], $get('&processed=true&customForm='.$id)->toArray()['facets']['locale']);
        $get('');
        self::assertProblemJson(400);
        $get('&customForm=999999');
        self::assertProblemJson(404);
    }

    /**
     * A value of every facet, whatever the fixtures: tag and folder with a parent, embed, redirection, log entry.
     */
    private function createFacetedItems(): void
    {
        $em = self::em();
        $marker = 'facets'.bin2hex(random_bytes(5));
        $items = ['tags' => [], 'folders' => [], 'documents' => [], 'redirections' => []];
        foreach (['parent', 'child'] as $name) {
            $items['tags'][] = $tag = (new Tag())->setTagName($marker.' '.$name)->setParent($items['tags'][0] ?? null);
            $items['folders'][] = $folder = (new Folder())->setFolderName($marker.' '.$name)->setParent($items['folders'][0] ?? null);
            $em->persist($tag);
            $em->persist($folder);
        }
        $items['documents'][] = (new Document())->setFilename($marker.'.jpg')->setMimeType('image/jpeg')->setFolder('apitest')
            ->setEmbedPlatform('youtube')->setEmbedId($marker);
        $items['redirections'][] = (new Redirection())->setQuery('/'.$marker)->setRedirectUri('/')->setType(301);
        $em->persist($items['documents'][0]);
        $em->persist($items['redirections'][0]);
        $em->flush();
        foreach ($items as $table => $entities) {
            foreach (array_reverse($entities) as $entity) {
                $this->created[$table][] = (int) $entity->getId();
            }
        }
        foreach ([200, 400] as $level) {
            self::connection()->insert('log', [
                'user_id' => (string) self::persona(Persona::ADMIN)->getId(), 'datetime' => '2001-02-03 10:00:00', 'channel' => 'facets',
                'entity_class' => Tag::class, 'entity_id' => (string) $items['tags'][0]->getId(), 'level' => $level, 'message' => $marker,
            ]);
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

        self::assertSame(['status', 'visible', 'nodeType', 'tags', 'locale', 'translationState[{locale}]', 'publication', 'website', 'fields.{field}'], $listings[Node::class]);
        self::assertSame(['parent', 'visible', 'locked'], $listings[Tag::class]);
        self::assertSame(['private', 'mimeType', 'embedPlatform'], $listings[Document::class]);
        self::assertSame([], $listings[Node::class.'::missing_translations']);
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
        // Same role as the collection.
        $request('/api/admin/listings/RZ%5CRoadiz%5CCoreBundle%5CEntity%5CUser/facets?facets[]=enabled');
        self::assertProblemJson(403);
        $request('/api/admin/listings/RZ%5CRoadiz%5CCoreBundle%5CEntity%5CTag/facets?facets[]=status');
        self::assertProblemJson(400);
        $request('/api/admin/listings/RZ%5CRoadiz%5CCoreBundle%5CEntity%5CCustomForm/facets?facets[]=status');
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
