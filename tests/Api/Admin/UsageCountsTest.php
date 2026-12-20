<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Story\PersonaStory;
use App\Tests\Helper\CredentialPersona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodesSourcesDocuments;
use RZ\Roadiz\CoreBundle\Entity\TagTranslation;
use RZ\Roadiz\CoreBundle\Entity\TagTranslationDocuments;
use Zenstruck\Foundry\Test\Factories;

/**
 * `GET /api/admin/{documents|nodes|tags|custom_forms}/usage_counts?id[]=`: the totals of the usage
 * groups of many entities, as `/usage` computes them; unreadable entities are left out.
 */
final class UsageCountsTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    /** @var list<int> */
    private array $documents = [];

    #[\Override]
    protected function tearDown(): void
    {
        $this->connection()->executeStatement('DELETE FROM documents WHERE id IN (:ids)', ['ids' => [0, ...$this->documents]], ['ids' => ArrayParameterType::INTEGER]);

        parent::tearDown();
    }

    public function testAuthenticationIsRequired(): void
    {
        self::createClient()->request('GET', '/api/admin/documents/usage_counts?id[]=1');
        self::assertProblemJson(401);
    }

    /**
     * Counts equal the `/usage` totals, unused documents included, every group listed.
     */
    public function testDocumentCountsAreUsageTotals(): void
    {
        $used = $this->createDocument();
        foreach (['Page level 1', 'Page level 3', 'Page level 4'] as $title) {
            $this->useInNode($used, $title);
        }
        $this->useInTag($used, 'backend');
        $unused = $this->createDocument();

        $counts = $this->get(\sprintf('/api/admin/documents/usage_counts?id[]=%d&id[]=%d&id[]=%d', $used->getId(), $unused->getId(), \PHP_INT_MAX), Persona::ADMIN);

        self::assertSame('AdminUsageCounts', $counts['@type']);
        self::assertSame([(string) $used->getId(), (string) $unused->getId()], array_map(strval(...), array_keys($counts['items'])));
        self::assertSame(['nodes' => 3, 'tags' => 1], array_intersect_key($counts['items'][$used->getId()]['groups'], ['nodes' => true, 'tags' => true]));
        foreach ([$used, $unused] as $document) {
            self::assertSame($this->usageTotals('/api/admin/documents/'.$document->getId().'/usage', Persona::ADMIN), $counts['items'][$document->getId()]);
        }
        self::assertSame(0, $counts['items'][$unused->getId()]['total']);
    }

    /**
     * Counts are limited to what the user may read: the chroot node is referenced from outside the
     * chroot, and a node outside the chroot is left out.
     */
    public function testNodeCountsFollowTheChroot(): void
    {
        $chroot = (int) $this->connection()->fetchOne('SELECT id FROM nodes WHERE node_name = ?', [PersonaStory::CHROOT_NODE_NAME]);
        $outside = (int) $this->connection()->fetchOne('SELECT node_id FROM nodes_sources WHERE title = ?', ['Page level 1']);
        $uri = \sprintf('/api/admin/nodes/usage_counts?id[]=%d&id[]=%d', $chroot, $outside);

        $editor = $this->get($uri, Persona::EDITOR);
        self::assertGreaterThan(0, $editor['items'][$chroot]['groups']['nodes']);
        self::assertSame($this->usageTotals('/api/admin/nodes/'.$chroot.'/usage', Persona::EDITOR), $editor['items'][$chroot]);

        $chrooted = $this->get($uri, Persona::EDITOR_CHROOTED);
        self::assertSame([$chroot], array_keys($chrooted['items']));
        self::assertSame(0, $chrooted['items'][$chroot]['groups']['nodes']);
        self::assertSame($this->usageTotals('/api/admin/nodes/'.$chroot.'/usage', Persona::EDITOR_CHROOTED), $chrooted['items'][$chroot]);
    }

    public function testTagCountsAndReadOnlyToken(): void
    {
        $tag = (int) $this->connection()->fetchOne("SELECT id FROM tags WHERE tag_name = 'backend'");

        self::assertSame(['groups' => ['nodes' => 1], 'total' => 1], $this->get('/api/admin/tags/usage_counts?id[]='.$tag, Persona::EDITOR)['items'][$tag]);
        self::assertSame(['groups' => ['nodes' => 0], 'total' => 0], $this->get('/api/admin/tags/usage_counts?id='.$tag, Persona::EDITOR_CHROOTED)['items'][$tag]);

        self::createClient()->request('GET', '/api/admin/tags/usage_counts?id[]='.$tag, ['auth_bearer' => self::credential(CredentialPersona::TOKEN_READONLY)]);
        self::assertResponseIsSuccessful();
    }

    public function testUnreadableSubjectsAreLeftOut(): void
    {
        $document = $this->createDocument();
        $response = self::createClient()->request('GET', '/api/admin/documents/usage_counts?id[]='.$document->getId(), ['auth_bearer' => self::personaApiToken(Persona::BACKEND_MINIMAL)['secret']]);
        self::assertResponseIsSuccessful();
        // An empty JSON object, not a list.
        self::assertStringContainsString('"items":{}', $response->getContent());

        // Without ROLE_ACCESS_CUSTOMFORMS (CustomFormVoter::READ), custom forms are left out.
        $response = self::createClient()->request('GET', '/api/admin/custom_forms/usage_counts?id[]=1', ['auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret']]);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('"items":{}', $response->getContent());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidQueryProvider(): iterable
    {
        yield 'no id' => [''];
        yield 'empty id' => ['id='];
        yield 'id map' => ['id[a]=1'];
        yield 'too many ids' => [implode('&', array_map(fn (int $id) => 'id[]='.$id, range(1, 101)))];
    }

    /**
     * @dataProvider invalidQueryProvider
     */
    public function testInvalidQueryIs400(string $query): void
    {
        $this->request('/api/admin/documents/usage_counts?'.$query, Persona::EDITOR);

        self::assertProblemJson(400);
    }

    /**
     * `{groups: {key: total}, total}` of a `/usage` response.
     *
     * @return array{groups: array<string, int|null>, total: int|null}
     */
    private function usageTotals(string $uri, Persona $persona): array
    {
        $groups = array_column($this->get($uri, $persona)['groups'], 'total', 'key');

        return ['groups' => $groups, 'total' => \in_array(null, $groups, true) ? null : array_sum($groups)];
    }

    private function request(string $uri, Persona $persona): void
    {
        self::createClient()->request('GET', $uri, ['auth_bearer' => self::personaApiToken($persona)['secret']]);
    }

    /**
     * @return array<string, mixed>
     */
    private function get(string $uri, Persona $persona): array
    {
        $response = self::createClient()->request('GET', $uri, ['auth_bearer' => self::personaApiToken($persona)['secret']]);
        self::assertResponseIsSuccessful();

        return $response->toArray();
    }

    private function createDocument(): Document
    {
        $document = (new Document())->setFilename('usage_counts_'.uniqid().'.pdf')->setMimeType('application/pdf')->setFolder('apitest');
        $this->em()->persist($document);
        $this->em()->flush();
        $this->documents[] = (int) $document->getId();

        return $document;
    }

    private function useInNode(Document $document, string $title): void
    {
        $em = $this->em();
        $source = $em->find(NodesSources::class, (int) $this->connection()->fetchOne('SELECT id FROM nodes_sources WHERE title = ?', [$title]));
        self::assertInstanceOf(NodesSources::class, $source);
        $em->persist((new NodesSourcesDocuments($source, $em->getReference(Document::class, $document->getId())))->setFieldName('images')->setPosition(99));
        $em->flush();
    }

    private function useInTag(Document $document, string $tagName): void
    {
        $em = $this->em();
        $tagTranslation = $em->find(TagTranslation::class, (int) $this->connection()->fetchOne('SELECT tt.id FROM tags_translations tt INNER JOIN tags t ON t.id = tt.tag_id WHERE t.tag_name = ? ORDER BY tt.id LIMIT 1', [$tagName]));
        self::assertInstanceOf(TagTranslation::class, $tagTranslation);
        $em->persist((new TagTranslationDocuments($tagTranslation, $em->getReference(Document::class, $document->getId())))->setPosition(99));
        $em->flush();
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function connection(): Connection
    {
        return $this->em()->getConnection();
    }
}
