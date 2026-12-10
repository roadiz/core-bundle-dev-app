<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\GeneratedEntity\NSPage;
use App\Story\Persona;
use App\Story\PersonaStory;
use App\Tests\Helper\CredentialPersona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use RZ\Roadiz\CoreBundle\Entity\CustomFormFieldAttribute;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use Zenstruck\Foundry\Test\Factories;

/**
 * Access matrix of the current actor and subject-less resources: persona × operation ⇒ status.
 * Errors are problem+json documents, never stored by a cache. The admin persona's responses also
 * hold what the editor's do not.
 */
final class AdminReadAccessTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    private const array URIS = [
        'me' => '/api/admin/me',
        'capabilities' => '/api/admin/capabilities',
        'translations' => '/api/admin/translations',
        'translation' => '/api/admin/translations/{defaultTranslationId}',
        'node_types' => '/api/admin/node_types',
        'node_type' => '/api/admin/node_types/Page',
        'node_type_field_candidates' => '/api/admin/node_types/Page/fields/node_references/candidates',
        'nodes' => '/api/admin/nodes',
        // The chroot node of the chrooted personas, readable by every node editor.
        'node' => '/api/admin/nodes/{chrootNodeId}',
        'node_capabilities' => '/api/admin/capabilities?node={chrootNodeId}',
        'node_tree' => '/api/admin/nodes/{chrootNodeId}/tree',
        'node_children' => '/api/admin/nodes/{chrootNodeId}/children',
        'node_export' => '/api/admin/nodes/{chrootNodeId}/export?depth=2&locale[]=en',
        'node_usage' => '/api/admin/nodes/{chrootNodeId}/usage',
        'node_logs' => '/api/admin/nodes/{chrootNodeId}/logs',
        'node_versions' => '/api/admin/nodes/{chrootNodeId}/versions',
        'node_source_versions' => '/api/admin/node_sources/{chrootSourceId}/versions',
        // A French node-source of the chroot node is created for the test.
        'node_translation_diff' => '/api/admin/nodes/{chrootNodeId}/translation_diff?from=en&to=fr',
        'tree' => '/api/admin/tree?depth=0',
        'documents' => '/api/admin/documents',
        // A public document is created for the test.
        'document_usage' => '/api/admin/documents/{documentId}/usage',
        'folders' => '/api/admin/folders',
        'tags' => '/api/admin/tags',
        'tag' => '/api/admin/tags/{tagId}',
        'folders_tree' => '/api/admin/folders/tree',
        'tags_tree' => '/api/admin/tags/tree',
        'tag_tree' => '/api/admin/tags/{tagId}/tree',
        'tag_usage' => '/api/admin/tags/{tagId}/usage',
        'tag_export' => '/api/admin/tags/{tagId}/export?depth=2&locale[]=en',
        // Sections the user has no role for are null.
        'stats' => '/api/admin/stats',
        'stats_under' => '/api/admin/stats?under={chrootNodeId}',
        // Groups the user has no role for are empty.
        'search' => '/api/admin/search?search=page',
        'search_under' => '/api/admin/search?search=page&under={chrootNodeId}',
        // Reports the user may not run are left out.
        'reports' => '/api/admin/reports',
        'listing_facets' => '/api/admin/listings/RZ%5CRoadiz%5CCoreBundle%5CEntity%5CNode/facets?facets[]=status&facets[]=visible',
        'report_missing_translations' => '/api/admin/reports/missing_translations?locale=fr&under={chrootNodeId}',
        'report_unpublished_parents' => '/api/admin/reports/unpublished_parents',
        'report_documents_without_metadata' => '/api/admin/reports/documents_without_metadata?locale=en',
        'report_missing_required_content' => '/api/admin/reports/missing_required_content?locale=en&under={chrootNodeId}',
        'report_missing_seo_metadata' => '/api/admin/reports/missing_seo_metadata?locale=en',
        'report_broken_references' => '/api/admin/reports/broken_references?under={chrootNodeId}',
        'report_broken_markdown_links' => '/api/admin/reports/broken_markdown_links?locale=en',
    ];

    /** Operations needing the roles of the editor group (ROLE_ACCESS_NODES, _DOCUMENTS, _TAGS): 403, or 404 when an item is not readable. */
    private const array NODE_EDITOR_OPERATIONS = [
        'node_types' => 403,
        'node_type' => 403,
        'node_type_field_candidates' => 403,
        'nodes' => 403,
        'node' => 404,
        'node_capabilities' => 404,
        'node_tree' => 404,
        'node_children' => 403,
        'node_export' => 404,
        'node_usage' => 404,
        'node_translation_diff' => 404,
        'node_logs' => 403,
        'tree' => 403,
        'documents' => 403,
        'document_usage' => 404,
        'folders' => 403,
        'tags' => 403,
        'tag' => 404,
        'folders_tree' => 403,
        'tags_tree' => 403,
        'tag_tree' => 404,
        'tag_usage' => 404,
        'tag_export' => 404,
        'stats_under' => 404,
        'search_under' => 404,
        'listing_facets' => 403,
        'report_missing_translations' => 403,
        'report_unpublished_parents' => 403,
        'report_documents_without_metadata' => 403,
        'report_missing_required_content' => 403,
        'report_missing_seo_metadata' => 403,
        'report_broken_references' => 403,
        'report_broken_markdown_links' => 403,
    ];

    /**
     * Operations at the root of the tree (NodeVoter::READ_AT_ROOT), or excluding the chroot node
     * itself (NodeVoter::READ_LOGS): refused to chrooted users.
     */
    private const array ROOT_OPERATIONS = ['tree', 'node_logs'];

    /**
     * Operations needing ROLE_ACCESS_VERSIONS (admin group, superadmin) on a readable subject:
     * 403 to the other node editors, 404 to users who may not read the node.
     */
    private const array VERSIONS_OPERATIONS = ['node_versions', 'node_source_versions'];

    /** @var array<string, list<int>> rows created by the test, deleted by tearDown() in this order */
    private array $created = ['nodes_sources' => [], 'custom_forms' => [], 'documents' => []];

    #[\Override]
    protected function tearDown(): void
    {
        $connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        foreach ($this->created as $table => $ids) {
            $connection->executeStatement(\sprintf('DELETE FROM %s WHERE id IN (:ids)', $table), ['ids' => [0, ...$ids]], ['ids' => ArrayParameterType::INTEGER]);
        }

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{Persona|CredentialPersona|null, string, int}>
     */
    public static function matrixProvider(): iterable
    {
        $personas = [
            Persona::BACKEND_MINIMAL->value => [Persona::BACKEND_MINIMAL, false],
            Persona::USER_MANAGER->value => [Persona::USER_MANAGER, false],
            Persona::EDITOR->value => [Persona::EDITOR, true],
            Persona::EDITOR_CHROOTED->value => [Persona::EDITOR_CHROOTED, true],
            Persona::ADMIN->value => [Persona::ADMIN, true],
            Persona::SUPERADMIN->value => [Persona::SUPERADMIN, true],
            CredentialPersona::TOKEN_READONLY->value => [CredentialPersona::TOKEN_READONLY, true],
        ];
        foreach (array_keys(self::URIS) as $operation) {
            yield 'anonymous '.$operation => [null, $operation, 401];
            yield 'full_jwt '.$operation => [CredentialPersona::FULL_JWT, $operation, 401];
            foreach ($personas as $label => [$persona, $nodeEditor]) {
                yield $label.' '.$operation => [$persona, $operation, match (true) {
                    \in_array($operation, self::VERSIONS_OPERATIONS, true) => match (true) {
                        \in_array($persona, [Persona::ADMIN, Persona::SUPERADMIN], true) => 200,
                        $nodeEditor => 403,
                        default => 404,
                    },
                    !$nodeEditor && isset(self::NODE_EDITOR_OPERATIONS[$operation]) => self::NODE_EDITOR_OPERATIONS[$operation],
                    $persona instanceof Persona && $persona->isChrooted() && \in_array($operation, self::ROOT_OPERATIONS, true) => 403,
                    default => 200,
                }];
            }
        }
    }

    /**
     * @dataProvider matrixProvider
     */
    public function testMatrix(Persona|CredentialPersona|null $persona, string $operation, int $status): void
    {
        $options = match (true) {
            $persona instanceof Persona => ['auth_bearer' => self::personaApiToken($persona)['secret']],
            $persona instanceof CredentialPersona => ['auth_bearer' => self::credential($persona)],
            default => [],
        };
        $connection = self::getContainer()->get('doctrine')->getConnection();
        $uri = strtr(self::URIS[$operation], [
            '{defaultTranslationId}' => (string) $connection->fetchOne('SELECT id FROM translations WHERE default_translation = 1'),
            '{chrootNodeId}' => (string) $connection->fetchOne('SELECT id FROM nodes WHERE node_name = ?', [PersonaStory::CHROOT_NODE_NAME]),
            '{chrootSourceId}' => (string) $connection->fetchOne(
                'SELECT ns.id FROM nodes_sources ns INNER JOIN nodes n ON n.id = ns.node_id INNER JOIN translations t ON t.id = ns.translation_id WHERE n.node_name = ? AND t.locale = ?',
                [PersonaStory::CHROOT_NODE_NAME, 'en'],
            ),
            '{tagId}' => (string) $connection->fetchOne("SELECT id FROM tags WHERE tag_name = 'backend'"),
            '{documentId}' => str_contains(self::URIS[$operation], '{documentId}') ? (string) $this->createDocument('usage', 'application/pdf')->getId() : '',
        ]);
        if ('node_translation_diff' === $operation) {
            $this->translateChrootNode();
        }

        self::createClient()->request('GET', $uri, $options);

        if (200 === $status) {
            self::assertResponseIsSuccessful();
        } else {
            self::assertProblemJson($status);
        }
        self::assertResponseHeaderSame('cache-control', 'no-store, private');
    }

    /**
     * Content the admin persona reads and the editor does not: private custom form answer
     * attachments (ROLE_ACCESS_CUSTOMFORMS) in search and statistics, custom-form fields
     * (NodeTypeFieldVoter::VIEW) in exports, versions (ROLE_ACCESS_VERSIONS).
     */
    public function testAdminReadsWhatTheEditorCannot(): void
    {
        $token = 'adminread'.substr(md5(uniqid('', true)), 0, 10);
        $attachment = $this->attachToAnswer($this->createDocument($token, 'application/x-'.$token, private: true));
        $chrootId = (int) $this->connection()->fetchOne('SELECT id FROM nodes WHERE node_name = ?', [PersonaStory::CHROOT_NODE_NAME]);

        $documents = fn (Persona $persona) => self::group($this->get('/api/admin/search?search='.$token, $persona), 'documents');
        self::assertSame([$attachment->getId()], array_column($documents(Persona::ADMIN)['items'], 'id'));
        self::assertSame(0, $documents(Persona::EDITOR)['total']);

        $mimeTypes = fn (Persona $persona) => array_column($this->get('/api/admin/stats', $persona)['documents']['byMimeType'], 'count', 'mimeType');
        self::assertSame(1, $mimeTypes(Persona::ADMIN)['application/x-'.$token] ?? null);
        self::assertArrayNotHasKey('application/x-'.$token, $mimeTypes(Persona::EDITOR));

        $fields = fn (Persona $persona) => $this->get('/api/admin/nodes/'.$chrootId.'/export?depth=0', $persona)['sources'][0]['fields'];
        self::assertArrayHasKey('custom_form', $fields(Persona::ADMIN));
        self::assertArrayNotHasKey('custom_form', $fields(Persona::EDITOR));

        $versions = $this->get('/api/admin/node_sources/'.$this->chrootSourceId().'/versions', Persona::ADMIN);
        self::assertGreaterThanOrEqual(1, $versions['hydra:totalItems']);
        self::assertSame('create', $versions['hydra:member'][\count($versions['hydra:member']) - 1]['action']);
        self::createClient()->request('GET', '/api/admin/node_sources/'.$this->chrootSourceId().'/versions', ['auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret']]);
        self::assertProblemJson(403);
    }

    /**
     * @param array<string, mixed> $response
     *
     * @return array<string, mixed>
     */
    private static function group(array $response, string $key): array
    {
        foreach ($response['groups'] as $group) {
            if ($key === $group['key']) {
                return $group;
            }
        }
        self::fail('No '.$key.' group.');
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

    private function createDocument(string $name, string $mimeType, bool $private = false): Document
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $document = (new Document())->setFilename($name.'_'.uniqid().'.bin')->setMimeType($mimeType)->setFolder('apitest')->setPrivate($private);
        $em->persist($document);
        $em->flush();
        $this->created['documents'][] = (int) $document->getId();

        return $document;
    }

    /**
     * Attaches the document to the answer of a new custom form (removed with the custom form).
     */
    private function attachToAnswer(Document $document): Document
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $customForm = (new CustomForm())->setDisplayName('Admin read '.$document->getFilename());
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
        $attribute = new CustomFormFieldAttribute();
        $attribute->setCustomFormAnswer($answer);
        $attribute->setCustomFormField($field);
        $attribute->getDocuments()->add($document);
        $em->persist($attribute);
        $em->flush();
        $this->created['custom_forms'][] = (int) $customForm->getId();

        return $document;
    }

    /**
     * French node-source of the chroot node (removed by tearDown()).
     */
    private function translateChrootNode(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $node = $em->getRepository(Node::class)->findOneBy(['nodeName' => PersonaStory::CHROOT_NODE_NAME]);
        $french = $em->getRepository(Translation::class)->findOneBy(['locale' => 'fr']);
        self::assertInstanceOf(Node::class, $node);
        self::assertInstanceOf(Translation::class, $french);
        $source = (new NSPage($node, $french))->setSubTitle('Sous-titre');
        $source->setTitle('Page niveau 2');
        $em->persist($source);
        $em->flush();
        $this->created['nodes_sources'][] = (int) $source->getId();
    }

    private function chrootSourceId(): int
    {
        return (int) $this->connection()->fetchOne(
            'SELECT ns.id FROM nodes_sources ns INNER JOIN nodes n ON n.id = ns.node_id INNER JOIN translations t ON t.id = ns.translation_id WHERE n.node_name = ? AND t.locale = ?',
            [PersonaStory::CHROOT_NODE_NAME, 'en'],
        );
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(EntityManagerInterface::class)->getConnection();
    }
}
