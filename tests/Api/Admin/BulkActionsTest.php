<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\GeneratedEntity\NSPage;
use App\Story\Persona;
use App\Story\PersonaStory;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\ApiBundle\Admin\State\AdminBulkProcessor;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use RZ\Roadiz\CoreBundle\Entity\CustomFormFieldAttribute;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use Zenstruck\Foundry\Test\Factories;

/**
 * `POST /api/admin/{nodes|documents}/bulk/{action}`: every selected item is voted for the user, refused items are
 * left unchanged, and items the user cannot read (chroot, form attachments) are only counted.
 */
final class BulkActionsTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    private string $token;
    /** @var array{nodes: list<int>, sources: list<int>, documents: list<int>, folders: list<int>, custom_forms: list<int>, tags: list<int>} */
    private array $created = ['nodes' => [], 'sources' => [], 'documents' => [], 'folders' => [], 'custom_forms' => [], 'tags' => []];
    private int $maxLogId = 0;

    #[\Override]
    protected function setUp(): void
    {
        $this->token = 'apibulk'.substr(md5(uniqid('', true)), 0, 10);
        $this->maxLogId = (int) $this->connection()->fetchOne('SELECT COALESCE(MAX(id), 0) FROM log');
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        foreach (array_reverse($this->created['nodes']) as $id) {
            $node = $em->find(Node::class, $id);
            if (null !== $node) {
                $em->remove($node);
                $em->flush();
            }
        }
        $connection = $this->connection();
        $types = ['ids' => ArrayParameterType::INTEGER];
        $connection->executeStatement('DELETE FROM documents_folders WHERE document_id IN (:ids)', ['ids' => [0, ...$this->created['documents']]], $types);
        foreach (['custom_forms', 'documents', 'folders', 'tags'] as $table) {
            $connection->executeStatement(\sprintf('DELETE FROM %s WHERE id IN (:ids)', $table), ['ids' => [0, ...$this->created[$table]]], $types);
        }
        $connection->executeStatement('DELETE FROM log WHERE id > ?', [$this->maxLogId]);
        $connection->executeStatement(
            'DELETE FROM user_log_entries WHERE object_class IN (:classes) AND object_id IN (:ids)',
            ['classes' => [Node::class, NSPage::class], 'ids' => ['0', ...array_map(strval(...), [...$this->created['nodes'], ...$this->created['sources']])]],
            ['classes' => ArrayParameterType::STRING, 'ids' => ArrayParameterType::STRING],
        );

        parent::tearDown();
    }

    public function testPublisherPublishesSelectedNodes(): void
    {
        $first = $this->createNode();
        $second = $this->createNode();

        $result = $this->bulk('/api/admin/nodes/bulk/publish', Persona::PUBLISHER, ['ids' => [$first, $second, $second, 999999999]]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['publish', false, 3, 2, 1, []], [$result['action'], $result['dryRun'], $result['matched'], $result['accepted'], $result['refused'], $result['refusedIds']]);
        self::assertSame(['from' => 'DRAFT', 'to' => 'PUBLISHED'], $result['changes']['nodes/'.$first.'/status']);
        self::assertSame([NodeStatus::PUBLISHED, NodeStatus::PUBLISHED], [$this->status($first), $this->status($second)]);
    }

    public function testDryRunWritesNothingAndIsOpenToReadOnlyTokens(): void
    {
        $node = $this->createNode();

        $result = $this->bulk('/api/admin/nodes/bulk/publish?dryRun=1', Persona::PUBLISHER, ['ids' => [$node]], readOnly: true);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([true, 1, 1], [$result['dryRun'], $result['matched'], $result['accepted']]);
        self::assertArrayHasKey('nodes/'.$node.'/status', $result['changes']);
        self::assertSame(NodeStatus::DRAFT, $this->status($node));

        $this->bulk('/api/admin/nodes/bulk/publish', Persona::PUBLISHER, ['ids' => [$node]], readOnly: true);
        self::assertProblemJson(403);
        self::assertSame(NodeStatus::DRAFT, $this->status($node));
    }

    /**
     * `editor` reads the nodes but may not change their status: every node is refused, its id disclosed.
     */
    public function testRefusedNodesAreLeftUnchanged(): void
    {
        $first = $this->createNode();
        $second = $this->createNode();

        $result = $this->bulk('/api/admin/nodes/bulk/publish', Persona::EDITOR, ['ids' => [$first, $second]]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame([2, 0, 2, [$first, $second], []], [$result['matched'], $result['accepted'], $result['refused'], $result['refusedIds'], $result['changes']]);
        self::assertSame([NodeStatus::DRAFT, NodeStatus::DRAFT], [$this->status($first), $this->status($second)]);
    }

    /**
     * A chrooted user only sees its chroot: a node outside is counted as refused without its id, and filters only
     * select nodes inside.
     */
    public function testChrootIsRespected(): void
    {
        $chroot = $this->em()->getRepository(Node::class)->findOneBy(['nodeName' => PersonaStory::CHROOT_NODE_NAME]);
        self::assertInstanceOf(Node::class, $chroot);
        $inside = $this->createNode($chroot);
        $outside = $this->createNode();

        $result = $this->bulk('/api/admin/nodes/bulk/publish?dryRun=1', Persona::EDITOR_CHROOTED, ['ids' => [$inside, $outside]]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([2, 0, 2, [$inside]], [$result['matched'], $result['accepted'], $result['refused'], $result['refusedIds']]);

        $result = $this->bulk('/api/admin/nodes/bulk/publish?dryRun=1', Persona::EDITOR_CHROOTED, ['filters' => ['nodeName' => $this->nodeName($inside)]]);
        self::assertSame([1, [$inside]], [$result['matched'], $result['refusedIds']]);
        $result = $this->bulk('/api/admin/nodes/bulk/publish?dryRun=1', Persona::EDITOR_CHROOTED, ['filters' => ['nodeName' => $this->nodeName($outside)]]);
        self::assertSame([0, 0, []], [$result['matched'], $result['refused'], $result['refusedIds']]);
        $result = $this->bulk('/api/admin/nodes/bulk/publish?dryRun=1', Persona::EDITOR_CHROOTED, ['filters' => ['under' => (string) $inside, 'missingLocale' => 'fr', 'order' => ['title' => 'asc']]]);
        self::assertSame([1, [$inside]], [$result['matched'], $result['refusedIds']]);
        // A filter on a node outside the chroot is not revealed either.
        foreach (['parent', 'under'] as $filter) {
            $this->bulk('/api/admin/nodes/bulk/publish?dryRun=1', Persona::EDITOR_CHROOTED, ['filters' => [$filter => (string) $outside]]);
            self::assertProblemJson(404);
        }
    }

    public function testFiltersSelectTheListingItems(): void
    {
        $node = $this->createNode();
        $this->createNode();

        $result = $this->bulk('/api/admin/nodes/bulk/publish', Persona::PUBLISHER, ['filters' => ['nodeName' => $this->nodeName($node), 'status' => ['draft']]]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame([1, 1, 0], [$result['matched'], $result['accepted'], $result['refused']]);
        self::assertSame(NodeStatus::PUBLISHED, $this->status($node));
    }

    public function testInvalidRequests(): void
    {
        $node = $this->createNode();
        $uri = '/api/admin/nodes/bulk/publish';

        foreach ([
            [],
            ['ids' => [$node], 'filters' => ['nodeName' => 'x']],
            ['ids' => []],
            ['ids' => ['abc']],
            ['ids' => range(1, AdminBulkProcessor::MAX_ITEMS + 1)],
            ['filters' => ['unknown' => 'x']],
            ['filters' => ['visible' => ['a' => 'b']]],
            ['ids' => [$node], 'parameters' => ['a', 'b']],
        ] as $body) {
            $this->bulk($uri, Persona::PUBLISHER, $body);
            self::assertProblemJson(422);
        }
        $this->bulk('/api/admin/nodes/bulk/unknown', Persona::PUBLISHER, ['ids' => [$node]]);
        self::assertProblemJson(404);
        $this->bulk('/api/admin/documents/bulk/publish', Persona::PUBLISHER, ['ids' => [$node]]);
        self::assertProblemJson(404);
        $this->bulk($uri, Persona::BACKEND_MINIMAL, ['ids' => [$node]]);
        self::assertProblemJson(403);
        self::assertSame(NodeStatus::DRAFT, $this->status($node));
    }

    /**
     * `editor` edits documents, but may not read (private) attachments of custom form answers: such a document is
     * counted as refused, without its id, and stays out of the folder.
     */
    public function testDocumentsAreLinkedToFolders(): void
    {
        $folder = $this->createFolder();
        $document = $this->createDocument();
        $attachment = $this->attachToAnswer($this->createDocument(private: true));

        $result = $this->bulk('/api/admin/documents/bulk/link_folders', Persona::EDITOR, ['ids' => [$document, $attachment], 'parameters' => ['folders' => [$folder]]]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([2, 1, 1, []], [$result['matched'], $result['accepted'], $result['refused'], $result['refusedIds']]);
        self::assertSame(['from' => [], 'to' => [$folder]], $result['changes']['documents/'.$document.'/folders']);
        self::assertSame([$document], $this->folderDocuments($folder));

        $result = $this->bulk('/api/admin/documents/bulk/unlink_folders', Persona::EDITOR, ['filters' => ['folder' => (string) $folder], 'parameters' => ['folders' => [$folder]]]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([1, 1], [$result['matched'], $result['accepted']]);
        self::assertSame([], $this->folderDocuments($folder));

        $this->bulk('/api/admin/documents/bulk/link_folders', Persona::EDITOR, ['ids' => [$document]]);
        self::assertProblemJson(422);
        $this->bulk('/api/admin/documents/bulk/link_folders', Persona::EDITOR, ['ids' => [$document], 'parameters' => ['folders' => [999999999]]]);
        self::assertProblemJson(404);
        $this->bulk('/api/admin/documents/bulk/link_folders', Persona::PUBLISHER, ['ids' => [$document], 'parameters' => ['folders' => [$folder]]]);
        self::assertResponseStatusCodeSame(200);
        $this->bulk('/api/admin/documents/bulk/link_folders', Persona::BACKEND_MINIMAL, ['ids' => [$document], 'parameters' => ['folders' => [$folder]]]);
        self::assertProblemJson(403);
    }

    /**
     * `editor` reads the nodes but may not change their status flags (EDIT_STATUS): every node is refused.
     */
    public function testVisibilityIsVotedPerNode(): void
    {
        $first = $this->createNode();
        $second = $this->createNode();
        $this->bulk('/api/admin/nodes/bulk/show', Persona::PUBLISHER, ['ids' => [$first, $second]]);
        self::assertSame([true, true], [$this->node($first)->isVisible(), $this->node($second)->isVisible()]);

        $result = $this->bulk('/api/admin/nodes/bulk/hide', Persona::EDITOR, ['ids' => [$first, $second]]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([0, 2, [$first, $second], []], [$result['accepted'], $result['refused'], $result['refusedIds'], $result['changes']]);

        $result = $this->bulk('/api/admin/nodes/bulk/hide?dryRun=1', Persona::PUBLISHER, ['ids' => [$first, $second]]);
        self::assertSame([2, 0], [$result['accepted'], $result['refused']]);
        self::assertSame(['from' => true, 'to' => false], $result['changes']['nodes/'.$first.'/visible']);
        self::assertTrue($this->node($first)->isVisible());

        $result = $this->bulk('/api/admin/nodes/bulk/hide', Persona::PUBLISHER, ['ids' => [$first, $second]]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([false, false], [$this->node($first)->isVisible(), $this->node($second)->isVisible()]);
        // Already hidden: accepted, without change.
        $result = $this->bulk('/api/admin/nodes/bulk/hide', Persona::PUBLISHER, ['ids' => [$first]]);
        self::assertSame([1, []], [$result['accepted'], $result['changes']]);

        $result = $this->bulk('/api/admin/nodes/bulk/show', Persona::PUBLISHER, ['filters' => ['nodeName' => $this->nodeName($first)]]);
        self::assertSame([1, 1], [$result['matched'], $result['accepted']]);
        self::assertSame([true, false], [$this->node($first)->isVisible(), $this->node($second)->isVisible()]);

        $this->bulk('/api/admin/nodes/bulk/hide', Persona::PUBLISHER, ['ids' => range(1, AdminBulkProcessor::MAX_ITEMS + 1)]);
        self::assertProblemJson(422);
    }

    public function testTagsAreLinkedAndUnlinked(): void
    {
        $first = $this->createNode();
        $second = $this->createNode();
        $tag = $this->createTag();
        $other = $this->createTag();
        $uri = '/api/admin/nodes/bulk/';

        $result = $this->bulk($uri.'tag?dryRun=1', Persona::EDITOR, ['ids' => [$first, $second], 'parameters' => ['tags' => [$tag]]]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([2, 0], [$result['accepted'], $result['refused']]);
        self::assertSame(['from' => [], 'to' => [$tag]], $result['changes']['nodes/'.$first.'/tags']);
        self::assertSame([[], []], [$this->tagIds($first), $this->tagIds($second)]);

        $this->bulk($uri.'tag', Persona::EDITOR, ['ids' => [$first], 'parameters' => ['tags' => [$other]]]);
        $this->bulk($uri.'tag', Persona::EDITOR, ['ids' => [$first, $second], 'parameters' => ['tags' => [$tag]]]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([[$other, $tag], [$tag]], [$this->tagIds($first), $this->tagIds($second)]);

        // Already tagged: accepted, without change.
        $result = $this->bulk($uri.'tag', Persona::EDITOR, ['ids' => [$first, $second], 'parameters' => ['tags' => [$tag]]]);
        self::assertSame([2, []], [$result['accepted'], $result['changes']]);

        $result = $this->bulk($uri.'untag', Persona::EDITOR, ['ids' => [$first, $second], 'parameters' => ['tags' => [$tag]]]);
        self::assertSame(['from' => [$other, $tag], 'to' => [$other]], $result['changes']['nodes/'.$first.'/tags']);
        self::assertSame([[$other], []], [$this->tagIds($first), $this->tagIds($second)]);

        $this->bulk($uri.'tag', Persona::EDITOR, ['ids' => [$first], 'parameters' => ['tags' => [$tag, 999999999]]]);
        self::assertProblemJson(404);
        foreach ([[], ['tags' => []], ['tags' => ['abc']]] as $parameters) {
            $this->bulk($uri.'untag', Persona::EDITOR, ['ids' => [$first], 'parameters' => $parameters]);
            self::assertProblemJson(422);
        }
        self::assertSame([[$other], []], [$this->tagIds($first), $this->tagIds($second)]);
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

    private function createNode(?Node $parent = null): int
    {
        $container = static::getContainer();
        $nodeTypes = $container->get(NodeTypes::class);
        $generator = $container->get(UniqueNodeGenerator::class);
        self::assertInstanceOf(NodeTypes::class, $nodeTypes);
        self::assertInstanceOf(UniqueNodeGenerator::class, $generator);
        $nodeType = $nodeTypes->get('Page');
        self::assertNotNull($nodeType);
        $parent = null !== $parent ? $this->em()->find(Node::class, $parent->getId()) : null;
        $source = $generator->generate(nodeType: $nodeType, translation: $this->defaultTranslation(), parent: $parent, flush: true);
        $id = (int) $source->getNode()->getId();
        $this->created['nodes'][] = $id;
        $this->created['sources'][] = (int) $source->getId();

        return $id;
    }

    /**
     * @phpstan-impure
     */
    private function status(int $nodeId): NodeStatus
    {
        $this->em()->clear();
        $node = $this->em()->find(Node::class, $nodeId);
        self::assertInstanceOf(Node::class, $node);

        return $node->getStatus();
    }

    /**
     * @phpstan-impure
     */
    private function node(int $nodeId): Node
    {
        $this->em()->clear();
        $node = $this->em()->find(Node::class, $nodeId);
        self::assertInstanceOf(Node::class, $node);

        return $node;
    }

    /**
     * @return list<int>
     *
     * @phpstan-impure
     */
    private function tagIds(int $nodeId): array
    {
        return array_map(fn (Tag $tag) => (int) $tag->getId(), $this->node($nodeId)->getTags()->getValues());
    }

    private function createTag(): int
    {
        $tag = (new Tag())->setTagName($this->token.'-'.\count($this->created['tags']));
        $this->em()->persist($tag);
        $this->em()->flush();
        $this->created['tags'][] = (int) $tag->getId();

        return (int) $tag->getId();
    }

    private function nodeName(int $nodeId): string
    {
        $node = $this->em()->find(Node::class, $nodeId);
        self::assertInstanceOf(Node::class, $node);

        return $node->getNodeName();
    }

    private function createDocument(bool $private = false): int
    {
        $document = (new Document())
            ->setFilename($this->token.'_'.\count($this->created['documents']).'.pdf')
            ->setMimeType('application/pdf')
            ->setFolder('apitest')
            ->setPrivate($private);
        $this->em()->persist($document);
        $this->em()->flush();
        $this->created['documents'][] = (int) $document->getId();

        return (int) $document->getId();
    }

    private function createFolder(): int
    {
        $folder = (new Folder())->setFolderName($this->token);
        $this->em()->persist($folder);
        $this->em()->flush();
        $this->created['folders'][] = (int) $folder->getId();

        return (int) $folder->getId();
    }

    /**
     * @return list<int>
     */
    private function folderDocuments(int $folderId): array
    {
        return array_map(intval(...), $this->connection()->fetchFirstColumn('SELECT document_id FROM documents_folders WHERE folder_id = ? ORDER BY document_id', [$folderId]));
    }

    /**
     * Attaches the document to the answer of a new custom form.
     */
    private function attachToAnswer(int $documentId): int
    {
        $em = $this->em();
        $customForm = (new CustomForm())->setDisplayName('Attachment '.$this->token);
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
        $attribute->getDocuments()->add($em->getReference(Document::class, $documentId));
        $em->persist($attribute);
        $em->flush();
        $this->created['custom_forms'][] = (int) $customForm->getId();

        return $documentId;
    }

    private function defaultTranslation(): Translation
    {
        $translation = $this->em()->getRepository(Translation::class)->findOneBy(['defaultTranslation' => true]);
        self::assertInstanceOf(Translation::class, $translation);

        return $translation;
    }

    private function em(): EntityManagerInterface
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }

    private function connection(): Connection
    {
        return $this->em()->getConnection();
    }
}
