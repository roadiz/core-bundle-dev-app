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
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminTag;
use RZ\Roadiz\CoreBundle\Entity\Attribute;
use RZ\Roadiz\CoreBundle\Entity\AttributeDocuments;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use RZ\Roadiz\CoreBundle\Entity\CustomFormFieldAttribute;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesCustomForms;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodesSourcesDocuments;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\TagTranslationDocuments;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use Zenstruck\Foundry\Test\Factories;

/**
 * `GET /api/admin/{documents|nodes|tags|custom_forms}/{id}/usage`: 404 unless the subject is
 * readable, then one group per usage contributor, each limited to the items the actor may read
 * (totals included), at most `itemsPerPage` items per group; `?group=&page=` pages one group.
 */
final class UsageTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    /** @var array<string, list<int>> ids to delete by table */
    private array $created = ['documents' => [], 'custom_forms' => [], 'attributes' => []];

    #[\Override]
    protected function tearDown(): void
    {
        $connection = $this->connection();
        foreach ($this->created as $table => $ids) {
            $connection->executeStatement(\sprintf('DELETE FROM %s WHERE id IN (:ids)', $table), ['ids' => [0, ...$ids]], ['ids' => ArrayParameterType::INTEGER]);
        }

        parent::tearDown();
    }

    public function testAuthenticationIsRequired(): void
    {
        foreach ($this->uris() as $uri) {
            self::createClient()->request('GET', $uri);
            self::assertProblemJson(401);
            self::createClient()->request('GET', $uri, ['auth_bearer' => self::credential(CredentialPersona::FULL_JWT)]);
            self::assertProblemJson(401);
        }
    }

    /**
     * The subject is not revealed: 404 when it is missing or not readable. Custom forms have no
     * voter: ROLE_ACCESS_CUSTOMFORMS, as the back-office usage page, refused before reading.
     */
    public function testUnreadableSubjectIs404(): void
    {
        $uris = $this->uris();
        foreach (['document', 'node', 'tag'] as $subject) {
            $this->request($uris[$subject], Persona::BACKEND_MINIMAL);
            self::assertProblemJson(404);
        }
        $this->request($uris['custom_form'], Persona::EDITOR);
        self::assertProblemJson(403);

        foreach (['documents', 'nodes', 'tags', 'custom_forms'] as $resource) {
            foreach ([(string) \PHP_INT_MAX, 'abc'] as $id) {
                $this->request('/api/admin/'.$resource.'/'.$id.'/usage', Persona::ADMIN);
                self::assertProblemJson(404);
            }
        }
    }

    public function testReadOnlyTokenReads(): void
    {
        $uris = $this->uris();
        foreach (['document', 'node', 'tag'] as $subject) {
            self::createClient()->request('GET', $uris[$subject], ['auth_bearer' => self::credential(CredentialPersona::TOKEN_READONLY)]);
            self::assertResponseIsSuccessful();
        }
    }

    /**
     * Each group is capped to `itemsPerPage`; `next` pages the group alone.
     */
    public function testGroupsArePaginated(): void
    {
        $document = $this->createDocument();
        foreach (['Page level 1', 'Page level 3', 'Page level 4'] as $title) {
            $this->useInNode($document, $title);
        }

        $usage = $this->get('/api/admin/documents/'.$document->getId().'/usage?itemsPerPage=2', Persona::EDITOR);

        self::assertSame('/api/admin/documents/'.$document->getId().'/usage', $usage['@id']);
        self::assertSame('AdminUsage', $usage['@type']);
        self::assertSame($document->getId(), $usage['id']);
        self::assertEqualsCanonicalizing(['nodes', 'tags', 'attributes', 'custom_form_answers'], array_column($usage['groups'], 'key'));
        $nodes = self::group($usage, 'nodes');
        self::assertSame(['key', 'label', 'total', 'items', 'next'], array_keys($nodes));
        self::assertSame('Node-sources', $nodes['label']);
        self::assertSame(3, $nodes['total']);
        self::assertCount(2, $nodes['items']);
        self::assertSame(['node', 'locale', 'title', 'field', 'page'], array_keys($nodes['items'][0]));
        self::assertSame('/api/admin/documents/'.$document->getId().'/usage?group=nodes&page=2&itemsPerPage=2', $nodes['next']);
        self::assertSame(['key' => 'tags', 'label' => 'Tags', 'total' => 0, 'items' => [], 'next' => null], self::group($usage, 'tags'));

        $page = $this->get($nodes['next'], Persona::EDITOR);
        self::assertSame(['nodes'], array_column($page['groups'], 'key'));
        self::assertSame(3, $page['groups'][0]['total']);
        self::assertCount(1, $page['groups'][0]['items']);
        self::assertNull($page['groups'][0]['next']);
        self::assertNotContains($page['groups'][0]['items'][0], $nodes['items']);

        // Default page size: 50 items per group.
        self::assertCount(3, self::group($this->get('/api/admin/documents/'.$document->getId().'/usage', Persona::EDITOR), 'nodes')['items']);
    }

    /**
     * Items of the document groups other than `nodes`: one per tag, attribute and answer (several
     * links to the same one count once), sorted by id.
     */
    public function testDocumentGroupItems(): void
    {
        $em = $this->em();
        $document = $this->createDocument();
        $tags = [];
        foreach (['backend', 'frontend'] as $tagName) {
            $tag = $em->getRepository(Tag::class)->findOneBy(['tagName' => $tagName]);
            self::assertInstanceOf(Tag::class, $tag);
            $tags[(int) $tag->getId()] = ['id' => $tag->getId(), 'label' => AdminTag::nameOf($tag)];
            foreach ($tag->getTranslatedTags() as $tagTranslation) {
                $em->persist((new TagTranslationDocuments($tagTranslation, $document))->setPosition(99));
            }
        }
        ksort($tags);
        $attribute = (new Attribute())->setCode('usage_'.uniqid());
        $em->persist($attribute);
        $em->persist((new AttributeDocuments($attribute, $document))->setPosition(1));
        $customForm = (new CustomForm())->setDisplayName('Usage '.uniqid());
        $em->persist($customForm);
        $field = new CustomFormField();
        $field->setCustomForm($customForm);
        $field->setName('file');
        $field->setLabel('File');
        $field->setType(FieldType::DOCUMENTS_T);
        $customForm->addField($field);
        $em->persist($field);
        $answer = new CustomFormAnswer();
        $answer->setCustomForm($customForm);
        $answer->setIp('127.0.0.1');
        $answer->setSubmittedAt(new \DateTime());
        $em->persist($answer);
        foreach ([1, 2] as $ignored) {
            $answerAttribute = new CustomFormFieldAttribute();
            $answerAttribute->setCustomFormAnswer($answer);
            $answerAttribute->setCustomFormField($field);
            $answerAttribute->getDocuments()->add($document);
            $em->persist($answerAttribute);
        }
        $em->flush();
        $this->created['attributes'][] = (int) $attribute->getId();
        $this->created['custom_forms'][] = (int) $customForm->getId();

        $usage = $this->get('/api/admin/documents/'.$document->getId().'/usage', Persona::ADMIN);

        self::assertSame(['attributes', 'custom_form_answers', 'nodes', 'tags'], array_column($usage['groups'], 'key'));
        self::assertSame(['key' => 'tags', 'label' => 'Tags', 'total' => 2, 'items' => array_values($tags), 'next' => null], self::group($usage, 'tags'));
        self::assertSame(['key' => 'attributes', 'label' => 'Attributes', 'total' => 1, 'items' => [['id' => $attribute->getId(), 'label' => $attribute->getCode()]], 'next' => null], self::group($usage, 'attributes'));
        self::assertSame([
            'key' => 'custom_form_answers',
            'label' => 'Custom form answers',
            'total' => 1,
            'items' => [['id' => $answer->getId(), 'customForm' => $customForm->getId(), 'label' => $customForm->getDisplayName()]],
            'next' => null,
        ], self::group($usage, 'custom_form_answers'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidQueryProvider(): iterable
    {
        yield 'unknown group' => ['group=unknown'];
        yield 'array group' => ['group[]=nodes'];
        yield 'page without group' => ['page=2'];
        yield 'page zero' => ['group=nodes&page=0'];
        yield 'page not an integer' => ['group=nodes&page=abc'];
        yield 'zero items per page' => ['itemsPerPage=0'];
        yield 'too many items per page' => ['itemsPerPage=101'];
        yield 'items per page not an integer' => ['itemsPerPage=ten'];
    }

    /**
     * @dataProvider invalidQueryProvider
     */
    public function testInvalidQueryIs400(string $query): void
    {
        $this->request($this->uris()['document'].'?'.$query, Persona::EDITOR);

        self::assertProblemJson(400);
    }

    /**
     * Nodes referencing the chroot node (e.g. home `node_references`, "Section link"
     * `link_internal_reference`), all outside the chroot.
     */
    public function testNodeUsage(): void
    {
        $uri = $this->uris()['node'];
        $references = $this->connection()->fetchAllAssociative(
            'SELECT field_name FROM nodes_to_nodes WHERE node_b_id = (SELECT id FROM nodes WHERE node_name = ?)',
            [PersonaStory::CHROOT_NODE_NAME],
        );

        $usage = $this->get($uri, Persona::EDITOR);
        self::assertEqualsCanonicalizing(['nodes', 'markdown_links'], array_column($usage['groups'], 'key'));
        $nodes = self::group($usage, 'nodes');
        self::assertSame(\count($references), $nodes['total']);
        self::assertContains('node_references', array_column($nodes['items'], 'field'));
        self::assertEqualsCanonicalizing(array_column($references, 'field_name'), array_column($nodes['items'], 'field'));
        self::assertSame(['node', 'nodeName', 'title', 'field', 'page'], array_keys($nodes['items'][0]));
        self::assertSame(['key' => 'markdown_links', 'label' => 'Markdown links', 'total' => 0, 'items' => [], 'next' => null], self::group($usage, 'markdown_links'));

        self::assertSame(0, self::group($this->get($uri, Persona::EDITOR_CHROOTED), 'nodes')['total']);
    }

    /**
     * Node-sources linking to the node in a Markdown field: a reference definition ending the text, or a
     * path with a trailing slash before its query, fragment or title (see NodeMarkdownLinksUsageContributorTest).
     */
    public function testNodeMarkdownLinksUsage(): void
    {
        $connection = $this->connection();
        $sourceId = (int) $connection->fetchOne('SELECT id FROM nodes_sources WHERE title = ?', ['Page level 3']);
        $content = $connection->fetchOne('SELECT content FROM nodes_sources WHERE id = ?', [$sourceId]);
        $linkings = [
            "See [level 2][two].\n\n[two]: /fr/page-level-2",
            'See [level 2](/fr/page-level-2/?ref=nav).',
            'See [level 2](/fr/page-level-2/#team).',
            'See [level 2](/fr/page-level-2/ "Level 2").',
        ];

        try {
            foreach ($linkings as $linking) {
                $connection->update('nodes_sources', ['content' => $linking], ['id' => $sourceId]);
                self::assertSame([[
                    'key' => 'markdown_links',
                    'label' => 'Markdown links',
                    'total' => 1,
                    'items' => [['node' => $this->nodeId('Page level 3'), 'locale' => 'en', 'title' => 'Page level 3', 'field' => 'content', 'page' => $this->nodeId('Page level 3')]],
                    'next' => null,
                ]], $this->get($this->uris()['node'].'?group=markdown_links', Persona::EDITOR_CHROOTED)['groups'], $linking);
            }
        } finally {
            $connection->update('nodes_sources', ['content' => $content], ['id' => $sourceId]);
        }
    }

    /**
     * The `backend` tag is on an article, outside the chroot.
     */
    public function testTagUsage(): void
    {
        $uri = $this->uris()['tag'];

        $usage = $this->get($uri, Persona::EDITOR);
        self::assertSame(['nodes'], array_column($usage['groups'], 'key'));
        self::assertSame(1, $usage['groups'][0]['total']);
        self::assertSame(['node', 'nodeName', 'title', 'page'], array_keys($usage['groups'][0]['items'][0]));

        self::assertSame(0, $this->get($uri, Persona::EDITOR_CHROOTED)['groups'][0]['total']);
    }

    public function testCustomFormUsage(): void
    {
        $em = $this->em();
        $customForm = (new CustomForm())->setDisplayName('Usage '.uniqid());
        $em->persist($customForm);
        $node = $em->find(Node::class, $this->nodeId('Page level 3'));
        self::assertInstanceOf(Node::class, $node);
        $em->persist((new NodesCustomForms($node, $customForm))->setFieldName('custom_form')->setPosition(1));
        $em->flush();
        $this->created['custom_forms'][] = (int) $customForm->getId();

        $usage = $this->get('/api/admin/custom_forms/'.$customForm->getId().'/usage', Persona::ADMIN);

        self::assertSame('/api/admin/custom_forms/'.$customForm->getId().'/usage', $usage['@id']);
        self::assertSame([[
            'key' => 'nodes',
            'label' => 'Nodes',
            'total' => 1,
            'items' => [['node' => $node->getId(), 'nodeName' => 'page-level-3', 'title' => 'Page level 3', 'field' => 'custom_form', 'page' => $node->getId()]],
            'next' => null,
        ]], $usage['groups']);
    }

    /**
     * @return array{document: string, node: string, tag: string, custom_form: string}
     */
    private function uris(): array
    {
        $connection = $this->connection();
        $customForm = $connection->fetchOne('SELECT id FROM custom_forms ORDER BY id LIMIT 1');
        if (false === $customForm) {
            $customForm = new CustomForm();
            $customForm->setDisplayName('Usage '.uniqid());
            $this->em()->persist($customForm);
            $this->em()->flush();
            $this->created['custom_forms'][] = $customForm = (int) $customForm->getId();
        }

        return [
            'document' => '/api/admin/documents/'.$this->createDocument()->getId().'/usage',
            'node' => '/api/admin/nodes/'.$connection->fetchOne('SELECT id FROM nodes WHERE node_name = ?', [PersonaStory::CHROOT_NODE_NAME]).'/usage',
            'tag' => '/api/admin/tags/'.$connection->fetchOne("SELECT id FROM tags WHERE tag_name = 'backend'").'/usage',
            'custom_form' => '/api/admin/custom_forms/'.$customForm.'/usage',
        ];
    }

    /**
     * @param array<string, mixed> $usage
     *
     * @return array<string, mixed>
     */
    private static function group(array $usage, string $key): array
    {
        foreach ($usage['groups'] as $group) {
            if ($key === $group['key']) {
                return $group;
            }
        }
        self::fail('No '.$key.' group.');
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
        $document = (new Document())->setFilename('usage_'.uniqid().'.pdf')->setMimeType('application/pdf')->setFolder('apitest');
        $this->em()->persist($document);
        $this->em()->flush();
        $this->created['documents'][] = (int) $document->getId();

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

    private function nodeId(string $title): int
    {
        return (int) $this->connection()->fetchOne('SELECT node_id FROM nodes_sources WHERE title = ?', [$title]);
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
