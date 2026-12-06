<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodesToNodes;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Back-office node tree and node explorer stay inside the user chroot:
 * the Ajax tree requires read access on the requested parent node, the explorer
 * lists the chroot, its descendants and published nodes, the explorer list by ids
 * does not expose unpublished nodes outside the chroot (they are kept as anonymous
 * references), and a node reference field only accepts new published or readable nodes.
 * Nodes in the trash are listed and kept as references like any other unpublished node.
 */
final class NodeExplorerChrootTest extends WebTestCase
{
    private KernelBrowser $client;
    private string $token;
    private Node $chroot;
    private NodesSources $inside;
    private Node $outsideParent;
    private NodesSources $outside;
    private NodesSources $outsidePublished;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->token = substr(md5(uniqid('', true)), 0, 10);

        $this->chroot = $this->createSource('chroot')->getNode();
        $this->inside = $this->createSource('inside', $this->chroot);
        $this->outsideParent = $this->createSource('outparent')->getNode();
        $this->outside = $this->createSource('outside', $this->outsideParent);
        $this->outsidePublished = $this->createSource('outpublished', $this->outsideParent);
        $this->outsidePublished->getNode()->setStatus(NodeStatus::PUBLISHED);
        $this->em()->flush();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        // Reverse order: users (they reference their chroot), then child nodes before parents.
        foreach (array_reverse($this->created) as [$class, $id]) {
            $entity = $em->find($class, $id);
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }

        parent::tearDown();
    }

    public function testTreeOfNodeOutsideChrootIsDenied(): void
    {
        $this->loginChrooted();

        $this->requestTree($this->outsideParent->getId());
        self::assertResponseStatusCodeSame(403);
    }

    public function testTreeOfChrootListsItsChildren(): void
    {
        $this->loginChrooted();

        $tree = $this->requestTree($this->chroot->getId());
        self::assertResponseIsSuccessful();
        self::assertStringContainsString((string) $this->inside->getTitle(), $tree);
    }

    public function testTreeOfUnknownNodeFallsBackToChroot(): void
    {
        $this->loginChrooted();

        $tree = $this->requestTree(\PHP_INT_MAX);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString($this->outsideParent->getNodeName(), $tree);
        self::assertStringNotContainsString((string) $this->outside->getTitle(), $tree);
    }

    public function testExplorerListsChrootAndPublishedNodesOnly(): void
    {
        $this->loginChrooted();

        foreach ([['search' => ''], ['search' => $this->token]] as $query) {
            $this->client->request('GET', '/rz-admin/ajax/nodes/explore', $query, [], ['HTTP_ACCEPT' => 'application/json']);
            self::assertResponseIsSuccessful();
            $ids = array_column($this->json()['nodes'], 'id');

            self::assertContains($this->inside->getNode()->getId(), $ids);
            self::assertContains($this->chroot->getId(), $ids);
            self::assertContains($this->outsidePublished->getNode()->getId(), $ids);
            self::assertNotContains($this->outside->getNode()->getId(), $ids);
            self::assertNotContains($this->outsideParent->getId(), $ids);
            self::assertStringNotContainsString($this->token.' outparent', (string) $this->client->getResponse()->getContent());
        }
    }

    public function testExplorerListByIdsHidesUnpublishedNodesOutsideChroot(): void
    {
        $this->loginChrooted();

        $items = $this->requestList();
        self::assertSame([
            $this->inside->getNode()->getId(),
            $this->outside->getNode()->getId(),
            $this->outsidePublished->getNode()->getId(),
        ], array_column($items, 'id'));
        self::assertSame($this->inside->getTitle(), $items[0]['displayable']);
        self::assertNotNull($items[0]['editItem']);
        self::assertSame($this->outsidePublished->getTitle(), $items[2]['displayable']);

        $content = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString($this->token.' outside', $content);
        self::assertStringNotContainsString($this->token.' outparent', $content);
        self::assertNull($items[1]['editItem']);
    }

    public function testExplorerListByIdsIsUnchangedWithoutChroot(): void
    {
        $this->client->loginUser($this->createUser(), 'main');

        $items = $this->requestList();
        self::assertSame([
            $this->inside->getTitle(),
            $this->outside->getTitle(),
            $this->outsidePublished->getTitle(),
        ], array_column($items, 'displayable'));
    }

    public function testReferenceFieldAcceptsPublishedNodeOutsideChroot(): void
    {
        $this->loginChrooted();

        $this->submitReferences([$this->outsidePublished->getNode()->getId()]);
        self::assertResponseIsSuccessful();
    }

    public function testReferenceFieldRejectsNewUnpublishedNodeOutsideChroot(): void
    {
        $this->loginChrooted();

        $this->submitReferences([$this->outside->getNode()->getId()]);
        // The same field error as an unknown node: whether the node exists is not disclosed.
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('This value is not valid.', (string) $this->client->getResponse()->getContent());
        self::assertSame(0, $this->em()->getRepository(NodesToNodes::class)->count([
            'nodeA' => $this->inside->getNode()->getId(),
            'fieldName' => $this->referenceField()->getName(),
        ]));
    }

    /**
     * References set by a user without chroot survive an untouched save by a chrooted user.
     */
    public function testReferenceFieldKeepsExistingNodesOutsideChroot(): void
    {
        $this->assertUntouchedSaveKeepsReferences([$this->outside->getNode(), $this->outsidePublished->getNode()]);
    }

    /**
     * References to nodes in the trash, inside or outside the chroot, survive an untouched save.
     */
    public function testReferenceFieldKeepsDeletedNodes(): void
    {
        $deletedInside = $this->createSource('deletedinside', $this->chroot)->getNode();
        $deletedInside->setStatus(NodeStatus::DELETED);
        $this->outside->getNode()->setStatus(NodeStatus::DELETED);
        $this->em()->flush();

        $this->assertUntouchedSaveKeepsReferences([$deletedInside, $this->outside->getNode()]);
    }

    public function testExplorerListByIdsKeepsDeletedNodes(): void
    {
        $this->outside->getNode()->setStatus(NodeStatus::DELETED);
        $this->em()->flush();
        $this->client->loginUser($this->createUser(), 'main');

        $items = $this->requestList();
        self::assertSame([
            $this->inside->getNode()->getId(),
            $this->outside->getNode()->getId(),
            $this->outsidePublished->getNode()->getId(),
        ], array_column($items, 'id'));
        self::assertSame($this->outside->getTitle().' (Deleted)', $items[1]['displayable']);
        self::assertFalse($items[1]['published']);
        self::assertSame($this->inside->getTitle(), $items[0]['displayable']);
    }

    public function testExplorerListByIdsHidesDeletedNodesOutsideChroot(): void
    {
        $this->inside->getNode()->setStatus(NodeStatus::DELETED);
        $this->outside->getNode()->setStatus(NodeStatus::DELETED);
        $this->em()->flush();
        $this->loginChrooted();

        $items = $this->requestList();
        self::assertSame([
            $this->inside->getNode()->getId(),
            $this->outside->getNode()->getId(),
            $this->outsidePublished->getNode()->getId(),
        ], array_column($items, 'id'));
        self::assertSame($this->inside->getTitle().' (Deleted)', $items[0]['displayable']);
        self::assertNull($items[1]['editItem']);
        self::assertStringNotContainsString($this->token.' outside', (string) $this->client->getResponse()->getContent());
    }

    /**
     * The link edit form is submitted by a chrooted user as the back-office drawer does (initial ids,
     * then explorer list by ids, then one hidden input per listed item id), and references are checked
     * in database. MenuLink has no required field, so the form is valid and saved.
     *
     * @param list<Node> $targets
     */
    private function assertUntouchedSaveKeepsReferences(array $targets): void
    {
        $link = $this->createSource('link', $this->chroot, 'MenuLink');
        $field = static::getContainer()->get(NodeTypes::class)->get('MenuLink')?->getFieldByName('link_internal_reference');
        self::assertNotNull($field);
        $expectedIds = array_map(fn (Node $target) => $target->getId(), $targets);
        foreach ($targets as $position => $target) {
            $reference = new NodesToNodes($link->getNode(), $target, $field);
            $reference->setPosition($position + 1);
            $this->em()->persist($reference);
        }
        $this->em()->flush();
        $this->loginChrooted();

        $uri = sprintf('/rz-admin/nodes/edit/%d/source/%d', $link->getNode()->getId(), $link->getTranslation()->getId());
        $crawler = $this->client->request('GET', $uri);
        self::assertResponseIsSuccessful();
        $drawer = $crawler->filter('form#edit-node-source-form div.drawer-widget.entity-node');
        self::assertCount(1, $drawer);
        self::assertSame($expectedIds, json_decode((string) $drawer->attr('data-initial-items'), true, 512, \JSON_THROW_ON_ERROR));

        $this->client->request('GET', '/rz-admin/ajax/nodes/list', [
            '_action' => 'nodesByIds',
            'ids' => $expectedIds,
        ], [], ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertResponseIsSuccessful();
        // DrawerItem renders a hidden input only for items with an id.
        $submittedIds = array_values(array_filter(array_column($this->json()['items'], 'id')));

        $form = $crawler->filter('form#edit-node-source-form')->form();
        $values = $form->getPhpValues();
        foreach ($submittedIds as $index => $id) {
            parse_str($drawer->attr('name').'['.$index.']='.$id, $input);
            $values = array_replace_recursive($values, $input);
        }
        $this->client->request('POST', $uri, $values, [], ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertResponseIsSuccessful();
        self::assertSame('success', $this->json()['status']);

        $this->em()->clear();
        $references = $this->em()->getRepository(NodesToNodes::class)->findBy(
            ['nodeA' => $link->getNode()->getId(), 'fieldName' => $field->getName()],
            ['position' => 'ASC'],
        );
        self::assertSame($expectedIds, array_map(fn (NodesToNodes $ntn) => $ntn->getNodeB()->getId(), $references));
    }

    private function loginChrooted(): void
    {
        $this->client->loginUser($this->createUser($this->chroot), 'main');
    }

    private function requestTree(?int $parentNodeId): string
    {
        $this->client->request('GET', '/rz-admin/ajax/nodes/tree', [
            '_action' => 'requestNodeTree',
            'parentNodeId' => $parentNodeId,
        ], [], ['HTTP_ACCEPT' => 'application/json']);

        if (!$this->client->getResponse()->isSuccessful()) {
            return '';
        }

        return (string) $this->json()['nodeTree'];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function requestList(): array
    {
        $this->client->request('GET', '/rz-admin/ajax/nodes/list', [
            'ids' => [
                $this->inside->getNode()->getId(),
                $this->outside->getNode()->getId(),
                $this->outsidePublished->getNode()->getId(),
            ],
        ], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();

        return $this->json()['items'];
    }

    /**
     * Submits the inside node source edit form with the given node references.
     * Other required Page fields are left empty: the form answers 200 with validation
     * errors when references are accepted, 403 when they are refused.
     *
     * @param list<int|null> $nodeIds
     */
    private function submitReferences(array $nodeIds): void
    {
        $uri = sprintf('/rz-admin/nodes/edit/%d/source/%d', $this->inside->getNode()->getId(), $this->inside->getTranslation()->getId());
        $form = $this->client->request('GET', $uri)->filter('form#edit-node-source-form')->form();
        $values = $form->getPhpValues();
        $values[$form->getName()][$this->referenceField()->getVarName()] = $nodeIds;
        $this->client->request('POST', $uri, $values);
    }

    private function referenceField(): \RZ\Roadiz\CoreBundle\Entity\NodeTypeField
    {
        $field = static::getContainer()->get(NodeTypes::class)->get('Page')?->getFieldByName('node_references');
        self::assertNotNull($field);

        return $field;
    }

    /**
     * @return array<string, mixed>
     */
    private function json(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    private function createSource(string $suffix, ?Node $parent = null, string $nodeTypeName = 'Page'): NodesSources
    {
        $container = static::getContainer();
        $nodeType = $container->get(NodeTypes::class)->get($nodeTypeName);
        $translation = $container->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($nodeType);
        self::assertNotNull($translation);

        $source = $container->get(UniqueNodeGenerator::class)->generate(
            nodeType: $nodeType,
            translation: $translation,
            parent: $parent,
        );
        $source->getNode()->setNodeName('xplr-'.$this->token.'-'.$suffix);
        $source->setTitle($this->token.' '.$suffix);
        $this->em()->flush();
        $this->created[] = [Node::class, (int) $source->getNode()->getId()];

        return $source;
    }

    private function createUser(?Node $chroot = null): User
    {
        $user = new User();
        $user->setUsername('node-explorer-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES']);
        $user->setEnabled(true);
        $user->setChroot($chroot);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = [User::class, (int) $user->getId()];

        return $user;
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
