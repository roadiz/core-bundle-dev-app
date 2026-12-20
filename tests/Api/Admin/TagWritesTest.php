<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Story\PersonaStory;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesTags;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * Tag writes (TagManager): the tag is read as its item (404 unless readable), then the service votes, validates, saves
 * and logs.
 */
final class TagWritesTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    /** Unique prefix of the tags of a test. */
    private string $token;
    /** @var list<int> */
    private array $documents = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->token = 'apitw'.substr(md5(uniqid('', true)), 0, 10);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $connection = $this->connection();
        // Children first (parent_id has no cascade on every engine).
        $ids = $connection->fetchFirstColumn('SELECT id FROM tags WHERE tag_name LIKE ? ORDER BY id DESC', [$this->token.'%']);
        foreach ($ids as $id) {
            $connection->executeStatement('DELETE FROM tags WHERE id = ?', [$id]);
        }
        $connection->executeStatement('DELETE FROM documents WHERE id IN (:ids)', ['ids' => [0, ...$this->documents]], ['ids' => ArrayParameterType::INTEGER]);

        parent::tearDown();
    }

    public function testTagsRoleAloneCreatesRootAndChildTags(): void
    {
        // Persona::EDITOR: ROLE_ACCESS_TAGS, without ROLE_ACCESS_TAGS_DELETE.
        // The back-office only stores hexadecimal colors.
        $this->send('POST', '/api/admin/tags', Persona::EDITOR, ['tagName' => $this->token.' Red', 'color' => 'red']);
        self::assertResponseStatusCodeSame(422);
        $root = $this->send('POST', '/api/admin/tags', Persona::EDITOR, ['tagName' => $this->token.' Root', 'color' => '#ff0000']);
        self::assertResponseStatusCodeSame(201);
        $root = $root->toArray();
        self::assertSame($this->token.'-root', $root['tagName']);
        self::assertSame('#ff0000', $root['color']);
        self::assertNull($root['parent']);
        // Named in the default translation after the tag name.
        self::assertSame($this->token.' Root', $root['name']);
        self::assertSame([['locale' => 'en', 'name' => $this->token.' Root', 'documents' => []]], array_map(
            fn (array $translation) => array_intersect_key($translation, ['locale' => 0, 'name' => 0, 'documents' => 0]),
            $root['translations'],
        ));

        $child = $this->send('POST', '/api/admin/tags/'.$root['id'].'/children', Persona::EDITOR, ['tagName' => $this->token.'-child', 'visible' => false, 'childrenOrder' => 'tagName']);
        self::assertResponseStatusCodeSame(201);
        self::assertSame($root['id'], $child->toArray()['parent']);
        self::assertFalse($child->toArray()['visible']);
        self::assertSame('tagName', $child->toArray()['childrenOrder']);

        // A used or blank tag name is a violation.
        $this->send('POST', '/api/admin/tags', Persona::EDITOR, ['tagName' => $this->token.'-root']);
        self::assertSame(['tagName'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));
        $this->send('POST', '/api/admin/tags', Persona::EDITOR, ['tagName' => '']);
        self::assertProblemJson(422);

        // Dry run: nothing created.
        $result = $this->send('POST', '/api/admin/tags?dryRun=1', Persona::EDITOR, ['tagName' => $this->token.'-dry'])->toArray();
        self::assertSame(['tags/new' => ['from' => null, 'to' => $this->token.'-dry']], $result['changes']);
        self::assertNull($this->tagId('dry'));

        // Without the tags role: 403 at the root, 404 under a tag.
        $this->send('POST', '/api/admin/tags', Persona::BACKEND_MINIMAL, ['tagName' => $this->token.'-denied']);
        self::assertProblemJson(403);
        $this->send('POST', '/api/admin/tags/'.$root['id'].'/children', Persona::BACKEND_MINIMAL, ['tagName' => $this->token.'-denied']);
        self::assertProblemJson(404);
        self::assertNull($this->tagId('denied'));
    }

    public function testPatchIsAMergePatchWithEtag(): void
    {
        $tag = $this->createTag('patched');
        $uri = '/api/admin/tags/'.$tag;
        $etag = $this->etag($uri);
        // Stable representation: the same ETag on each read.
        self::assertSame($etag, $this->etag($uri));

        $response = $this->send('PATCH', $uri, Persona::EDITOR, ['locked' => true, 'color' => null, 'childrenOrderDirection' => 'DESC', 'unknown' => 1], ['If-Match' => $etag]);
        self::assertResponseStatusCodeSame(200);
        $item = $response->toArray();
        self::assertTrue($item['locked']);
        self::assertSame('#000000', $item['color']);
        self::assertSame('DESC', $item['childrenOrderDirection']);
        self::assertSame($this->token.'-patched', $item['tagName']);
        self::assertSame($this->etag($uri), $response->getHeaders()['etag'][0] ?? null);

        // Stale ETag.
        $this->send('PATCH', $uri, Persona::EDITOR, ['visible' => false], ['If-Match' => $etag]);
        self::assertProblemJson(412);

        // null on a non-nullable property, a value of the wrong type, a value out of its choices.
        $this->send('PATCH', $uri, Persona::EDITOR, ['visible' => null, 'locked' => 'yes']);
        self::assertEqualsCanonicalizing(['visible', 'locked'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));
        $this->send('PATCH', $uri, Persona::EDITOR, ['childrenOrder' => 'random']);
        self::assertSame(['childrenOrder'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));

        $this->send('PATCH', $uri, Persona::BACKEND_MINIMAL, ['visible' => false]);
        self::assertProblemJson(404);
    }

    public function testReadOnlyTokenMayOnlyDryRun(): void
    {
        $tag = $this->createTag('readonly');
        $uri = '/api/admin/tags/'.$tag;

        $this->send('PATCH', $uri, Persona::EDITOR, ['visible' => false], readOnly: true);
        self::assertProblemJson(403);

        $result = $this->send('PATCH', $uri.'?dryRun=1', Persona::EDITOR, ['visible' => false], readOnly: true)->toArray();
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['tags/'.$tag.'/visible' => ['from' => true, 'to' => false]], $result['changes']);
    }

    public function testDeleteNeedsTheDeleteRoleAndRefusesLockedTags(): void
    {
        $parent = $this->createTag('parent');
        $child = $this->createTag('child', $parent);
        $locked = $this->createTag('locked', $child, locked: true);
        $this->tagNode($child);

        // Without the delete role.
        $this->send('DELETE', '/api/admin/tags/'.$parent, Persona::EDITOR);
        self::assertProblemJson(403);
        // A locked tag, then a locked descendant.
        $this->send('DELETE', '/api/admin/tags/'.$locked, Persona::DELETER);
        self::assertProblemJson(403);
        $this->send('DELETE', '/api/admin/tags/'.$parent, Persona::DELETER);
        self::assertSame(['children'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));

        $this->send('PATCH', '/api/admin/tags/'.$locked, Persona::DELETER, ['locked' => false]);
        self::assertResponseStatusCodeSame(200);
        // Dry run: the deleted tags and the tagged nodes.
        $result = $this->send('DELETE', '/api/admin/tags/'.$parent.'?dryRun=1', Persona::DELETER)->toArray();
        self::assertSame(['tags/'.$parent, 'tags/'.$child, 'tags/'.$locked], array_keys($result['changes']));
        self::assertSame(['1 tagged node will lose the deleted tags.'], $result['warnings']);
        self::assertNotNull($this->em()->find(Tag::class, $parent));

        $this->send('DELETE', '/api/admin/tags/'.$parent, Persona::DELETER);
        self::assertResponseStatusCodeSame(204);
        $this->em()->clear();
        self::assertNull($this->em()->find(Tag::class, $child));
    }

    public function testMoveRefusesACycle(): void
    {
        $parent = $this->createTag('parent');
        $child = $this->createTag('child', $parent);
        $other = $this->createTag('other');

        $this->send('POST', '/api/admin/tags/'.$parent.'/move', Persona::EDITOR, ['parent' => $child]);
        self::assertSame(['parent'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));

        $this->send('POST', '/api/admin/tags/'.$child.'/move', Persona::EDITOR, ['parent' => 999999999]);
        self::assertProblemJson(404);

        $moved = $this->send('POST', '/api/admin/tags/'.$child.'/move', Persona::EDITOR, ['parent' => $other])->toArray();
        self::assertResponseStatusCodeSame(200);
        self::assertSame($other, $moved['parent']);

        // Absent parent: stays under the current one; null: the root.
        self::assertSame($other, $this->send('POST', '/api/admin/tags/'.$child.'/move', Persona::EDITOR, ['position' => 3])->toArray()['parent']);
        self::assertNull($this->send('POST', '/api/admin/tags/'.$child.'/move', Persona::EDITOR, ['parent' => null])->toArray()['parent']);
    }

    public function testTranslationsKeepTheOrderOfTheirDocuments(): void
    {
        $tag = $this->createTag('translated');
        $first = $this->createDocument('first');
        $second = $this->createDocument('second');
        $uri = '/api/admin/tags/'.$tag.'/translations/fr';

        // The changes of TagManager::checkTranslation(), other keys ignored.
        $result = $this->send('PATCH', $uri.'?dryRun=1', Persona::EDITOR, ['name' => 'Étiquette', 'documents' => [$second, $first], 'foo' => 'bar'])->toArray();
        self::assertSame([
            'tags/'.$tag.'/translations/fr/name' => ['from' => null, 'to' => 'Étiquette'],
            'tags/'.$tag.'/translations/fr/documents' => ['from' => [], 'to' => [$second, $first]],
        ], $result['changes']);

        $item = $this->send('PATCH', $uri, Persona::EDITOR, ['name' => 'Étiquette', 'description' => 'Une description', 'documents' => [$second, $first]])->toArray();
        self::assertResponseStatusCodeSame(201);
        self::assertSame('/api/admin/tags/'.$tag, $item['@id']);
        self::assertSame([$second, $first], array_column($this->translation($item, 'fr')['documents'], 'id'));

        // Reordered, then partly removed; an absent `documents` is unchanged.
        $etag = $this->etag('/api/admin/tags/'.$tag);
        $item = $this->send('PATCH', $uri, Persona::EDITOR, ['documents' => [$first, $second]], ['If-Match' => $etag])->toArray();
        self::assertResponseStatusCodeSame(200);
        self::assertSame([$first, $second], array_column($this->translation($item, 'fr')['documents'], 'id'));
        // The ETag of the tag covers the translations.
        $this->send('PATCH', $uri, Persona::EDITOR, ['name' => 'Stale'], ['If-Match' => $etag]);
        self::assertProblemJson(412);
        $item = $this->send('PATCH', $uri, Persona::EDITOR, ['description' => null])->toArray();
        self::assertSame([$first, $second], array_column($this->translation($item, 'fr')['documents'], 'id'));
        self::assertNull($this->translation($item, 'fr')['description']);
        $item = $this->send('PATCH', $uri, Persona::EDITOR, ['documents' => [$second]])->toArray();
        self::assertSame([$second], array_column($this->translation($item, 'fr')['documents'], 'id'));

        // An unknown document, ids of the wrong type, a blank name.
        $this->send('PATCH', $uri, Persona::EDITOR, ['documents' => [999999999]]);
        self::assertProblemJson(404);
        $this->send('PATCH', $uri, Persona::EDITOR, ['documents' => ['x']]);
        self::assertProblemJson(422);
        $this->send('PATCH', $uri, Persona::EDITOR, ['name' => '']);
        self::assertSame(['name'], array_column(self::assertProblemJson(422)['violations'], 'propertyPath'));

        // The tag translations list reads them as the item.
        $list = self::createClient()->request('GET', '/api/admin/tags/'.$tag.'/translations', [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
        ])->toArray();
        self::assertSame([$second], array_column($this->translation($list, 'fr')['documents'], 'id'));

        // Not deletable: no DELETE operation.
        self::assertContains($this->send('DELETE', $uri, Persona::EDITOR)->getStatusCode(), [404, 405]);
    }

    public function testTagNameFollowsTheDefaultTranslationUnlessLocked(): void
    {
        $tag = $this->createTag('followed');
        $default = '/api/admin/tags/'.$tag.'/translations/en';

        $result = $this->send('PATCH', $default.'?dryRun=1', Persona::EDITOR, ['name' => $this->token.' Renamed'])->toArray();
        self::assertSame(['from' => $this->token.'-followed', 'to' => $this->token.'-renamed'], $result['changes']['tags/'.$tag.'/tagName']);
        self::assertSame($this->token.'-renamed', $this->send('PATCH', $default, Persona::EDITOR, ['name' => $this->token.' Renamed'])->toArray()['tagName']);

        $locked = $this->createTag('locked', locked: true);
        $item = $this->send('PATCH', '/api/admin/tags/'.$locked.'/translations/en', Persona::EDITOR, ['name' => $this->token.' Other'])->toArray();
        self::assertSame($this->token.'-locked', $item['tagName']);
    }

    /**
     * @param array<string, mixed> $item
     *
     * @return array<string, mixed>
     */
    private function translation(array $item, string $locale): array
    {
        foreach ($item['translations'] as $translation) {
            if ($locale === $translation['locale']) {
                return $translation;
            }
        }
        self::fail('Missing translation '.$locale);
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

    private function etag(string $uri): string
    {
        $response = self::createClient()->request('GET', $uri, ['auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret']]);
        self::assertResponseStatusCodeSame(200);

        return $response->getHeaders()['etag'][0] ?? '';
    }

    private function tagId(string $name): ?int
    {
        $id = $this->connection()->fetchOne('SELECT id FROM tags WHERE tag_name = ?', [$this->token.'-'.$name]);

        return false === $id ? null : (int) $id;
    }

    private function createTag(string $name, ?int $parent = null, bool $locked = false): int
    {
        $em = $this->em();
        $tag = (new Tag())->setTagName($this->token.'-'.$name);
        $tag->setLocked($locked);
        if (null !== $parent) {
            $tag->setParent($em->find(Tag::class, $parent));
        }
        $em->persist($tag);
        $em->flush();

        return (int) $tag->getId();
    }

    private function tagNode(int $tag): void
    {
        $em = $this->em();
        $node = $em->getRepository(Node::class)->findOneBy(['nodeName' => PersonaStory::CHROOT_NODE_NAME]) ?? self::fail('Missing node.');
        $em->persist((new NodesTags())->setNode($node)->setTag($em->find(Tag::class, $tag) ?? self::fail('Missing tag.'))->setPosition(1));
        $em->flush();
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
