<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use Zenstruck\Foundry\Test\Factories;

/**
 * `POST /api/admin/tags/bulk/{show|hide|delete}` (TagVisibilityBulkAction, TagDeleteBulkAction): every selected tag is
 * voted for the user through TagManager, refused tags are left unchanged.
 */
final class TagBulkActionsTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    /** Unique prefix of the tags of a test. */
    private string $token;

    #[\Override]
    protected function setUp(): void
    {
        $this->token = 'apitb'.substr(md5(uniqid('', true)), 0, 10);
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

        parent::tearDown();
    }

    public function testTagsAreHiddenAndShown(): void
    {
        $parent = $this->createTag('parent');
        $first = $this->createTag('first', $parent);
        $second = $this->createTag('second', $parent, visible: false);

        // Dry run, open to a read-only token: nothing written; the hidden tag is accepted, unchanged.
        $result = $this->bulk('/api/admin/tags/bulk/hide?dryRun=1', Persona::EDITOR, ['ids' => [$first, $second]], readOnly: true);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([true, 2, 2], [$result['dryRun'], $result['matched'], $result['accepted']]);
        self::assertSame(['tags/'.$first.'/visible' => ['from' => true, 'to' => false]], $result['changes']);
        self::assertTrue($this->visible($first));

        $this->bulk('/api/admin/tags/bulk/hide', Persona::EDITOR, ['ids' => [$first]], readOnly: true);
        self::assertProblemJson(403);
        self::assertTrue($this->visible($first));

        // By the listing filters.
        $result = $this->bulk('/api/admin/tags/bulk/hide', Persona::EDITOR, ['filters' => ['parent' => (string) $parent]]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([2, 2], [$result['matched'], $result['accepted']]);
        self::assertFalse($this->visible($first));

        $this->bulk('/api/admin/tags/bulk/show', Persona::EDITOR, ['ids' => [$first, $second]]);
        self::assertResponseStatusCodeSame(200);
        self::assertTrue($this->visible($first));
        self::assertTrue($this->visible($second));

        // Without the tags role: the listing is refused.
        $this->bulk('/api/admin/tags/bulk/hide', Persona::BACKEND_MINIMAL, ['ids' => [$first]]);
        self::assertProblemJson(403);
    }

    public function testDeletionNeedsTheDeleteRoleAndSkipsLockedTags(): void
    {
        $parent = $this->createTag('parent');
        $child = $this->createTag('child', $parent);
        $locked = $this->createTag('locked', locked: true);
        $withLocked = $this->createTag('with-locked');
        $this->createTag('locked-child', $withLocked, locked: true);

        // Without ROLE_ACCESS_TAGS_DELETE: every tag refused.
        $result = $this->bulk('/api/admin/tags/bulk/delete', Persona::EDITOR, ['ids' => [$parent]]);
        self::assertSame([1, 0, [$parent]], [$result['matched'], $result['accepted'], $result['refusedIds']]);

        // Dry run: the selected child is deleted with its parent; locked tags and their ancestors are refused.
        $ids = [$parent, $child, $locked, $withLocked];
        $result = $this->bulk('/api/admin/tags/bulk/delete?dryRun=1', Persona::DELETER, ['ids' => $ids], readOnly: true);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([4, 2], [$result['matched'], $result['accepted']]);
        self::assertEqualsCanonicalizing([$locked, $withLocked], $result['refusedIds']);
        self::assertSame(['tags/'.$parent, 'tags/'.$child], array_keys($result['changes']));
        self::assertNotNull($this->tagId('child'));

        $this->bulk('/api/admin/tags/bulk/delete', Persona::DELETER, ['ids' => $ids]);
        self::assertResponseStatusCodeSame(200);
        self::assertNull($this->tagId('parent'));
        self::assertNull($this->tagId('child'));
        self::assertNotNull($this->tagId('locked'));
        self::assertNotNull($this->tagId('with-locked'));
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function bulk(string $uri, Persona $persona, array $body, bool $readOnly = false): array
    {
        // The request must load fresh entities (inverse sides included).
        $this->em()->clear();
        $response = self::createClient()->request('POST', $uri, [
            'auth_bearer' => self::personaApiToken($persona, $readOnly)['secret'],
            'headers' => ['Accept' => 'application/json'],
            'json' => (object) $body,
        ]);

        return $response->toArray(false);
    }

    private function visible(int $id): bool
    {
        return (bool) $this->connection()->fetchOne('SELECT visible FROM tags WHERE id = ?', [$id]);
    }

    private function tagId(string $name): ?int
    {
        $id = $this->connection()->fetchOne('SELECT id FROM tags WHERE tag_name = ?', [$this->token.'-'.$name]);

        return false === $id ? null : (int) $id;
    }

    private function createTag(string $name, ?int $parent = null, bool $locked = false, bool $visible = true): int
    {
        $em = $this->em();
        $tag = (new Tag())->setTagName($this->token.'-'.$name);
        $tag->setLocked($locked);
        $tag->setVisible($visible);
        if (null !== $parent) {
            $tag->setParent($em->find(Tag::class, $parent));
        }
        $em->persist($tag);
        $em->flush();

        return (int) $tag->getId();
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
