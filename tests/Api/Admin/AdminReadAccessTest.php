<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Story\PersonaStory;
use App\Tests\Helper\CredentialPersona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Zenstruck\Foundry\Test\Factories;

/**
 * Access matrix of the current actor and subject-less resources: persona × operation ⇒ status.
 * Errors are problem+json documents, never stored by a cache.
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
        'node_source_versions' => '/api/admin/node_sources/{chrootSourceId}/versions',
        'tree' => '/api/admin/tree?depth=0',
        'documents' => '/api/admin/documents',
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
        'node_logs' => 403,
        'tree' => 403,
        'documents' => 403,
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
    private const array VERSIONS_OPERATIONS = ['node_source_versions'];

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
        ]);

        self::createClient()->request('GET', $uri, $options);

        if (200 === $status) {
            self::assertResponseIsSuccessful();
        } else {
            self::assertProblemJson($status);
        }
        self::assertResponseHeaderSame('cache-control', 'no-store, private');
    }
}
