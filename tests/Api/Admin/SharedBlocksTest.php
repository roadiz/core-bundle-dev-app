<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Story\PersonaStory;
use App\Tests\Helper\DoctrineTrait;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\SharedBlockTrait;
use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Node\CachedNodeOffspringResolverInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * Shared blocks of node-types declaring `sharedBlock` (dev fixture: AliasBlock, `block` field, SharedBlocks container):
 * the `sharedBlock` filter of `GET /api/admin/nodes` and the `placements` usage group.
 */
final class SharedBlocksTest extends ApiTestCase
{
    use DoctrineTrait;
    use Factories;
    use PersonaClientTrait;
    use SharedBlockTrait;

    protected static ?bool $alwaysBootKernel = true;

    private string $prefix;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->prefix = 'sb'.bin2hex(random_bytes(5));
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->deleteNodes();

        parent::tearDown();
    }

    public function testFilterListsPlacedBlocksAndBlocksOfContainers(): void
    {
        $page = $this->titled('Page');
        $placed = $this->titled('BasicBlock', $page);
        $placement = $this->titled('AliasBlock', $page);
        $this->refer($placement, $placed, 'block');
        $container = $this->titled('SharedBlocks');
        $held = $this->titled('GroupBlock', $container, NodeStatus::DRAFT);
        $misplaced = $this->titled('AliasBlock', $container);
        // An ordinary reference, a placement in the trash and an unused block share nothing.
        $linked = $this->titled('Page');
        $this->refer($page, $linked, 'node_references');
        $trashed = $this->titled('BasicBlock', $page);
        $this->refer($this->titled('AliasBlock', $page, NodeStatus::DELETED), $trashed, 'block');
        $unused = $this->titled('BasicBlock', $page);

        self::assertSame($this->ids($placed, $held), $this->search('&sharedBlock=1', Persona::EDITOR));
        self::assertSame($this->ids($page, $placement, $container, $misplaced, $linked, $trashed, $unused), $this->search('&sharedBlock=0', Persona::EDITOR));
        self::assertSame($this->ids($held), $this->search('&sharedBlock=true&nodeType=GroupBlock', Persona::EDITOR));
        self::assertSame($this->ids($held), $this->search('&sharedBlock=1&itemsPerPage=1&page=2', Persona::EDITOR));
        // Placed by a node which is not under the block itself.
        self::assertSame($this->ids($placed), $this->search('&sharedBlock=1&under='.$placed->getId(), Persona::EDITOR));

        self::createClient()->request('GET', '/api/admin/nodes?sharedBlock=maybe', ['auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret']]);
        self::assertResponseStatusCodeSame(400);
    }

    /**
     * Neither the filter nor the usage reveals placements outside the chroot.
     */
    public function testPlacementsOutsideTheChrootAreNotRevealed(): void
    {
        $chroot = $this->em()->getRepository(Node::class)->findOneBy(['nodeName' => PersonaStory::CHROOT_NODE_NAME]);
        self::assertInstanceOf(Node::class, $chroot);
        $outside = $this->titled('Page');
        $block = $this->titled('BasicBlock', $chroot);
        $hidden = $this->titled('AliasBlock', $outside);
        $this->refer($hidden, $block, 'block');
        $held = $this->titled('BasicBlock', $this->titled('SharedBlocks'));
        $visible = $this->titled('AliasBlock', $chroot);
        // The nodes are written without the events purging this cache.
        static::getContainer()->get(CachedNodeOffspringResolverInterface::class)->purgeOffspringCache($chroot);

        self::assertSame($this->ids($block, $held), $this->search('&sharedBlock=1', Persona::EDITOR));
        self::assertSame([], $this->search('&sharedBlock=1', Persona::EDITOR_CHROOTED));
        self::assertSame($this->ids($block, $visible), $this->search('&sharedBlock=0', Persona::EDITOR_CHROOTED));
        self::assertSame(1, $this->placements($block, Persona::EDITOR)['total']);
        self::assertSame(['key' => 'placements', 'label' => 'Placements', 'total' => 0, 'items' => [], 'next' => null], $this->placements($block, Persona::EDITOR_CHROOTED));
        self::assertSame(0, $this->countPlaced($block, Persona::EDITOR_CHROOTED));

        $this->refer($visible, $block, 'block');
        self::assertSame($this->ids($block), $this->search('&sharedBlock=1', Persona::EDITOR_CHROOTED));
        self::assertSame($this->ids($visible), array_column($this->placements($block, Persona::EDITOR_CHROOTED)['items'], 'node'));
        self::assertSame(1, $this->countPlaced($block, Persona::EDITOR_CHROOTED));

        // The block itself is a 404 when it is outside the chroot.
        self::createClient()->request('GET', '/api/admin/nodes/'.$held->getId().'/usage?group=placements', ['auth_bearer' => self::personaApiToken(Persona::EDITOR_CHROOTED)['secret']]);
        self::assertResponseStatusCodeSame(404);
    }

    public function testPlacementsUsage(): void
    {
        $page = $this->titled('Page');
        $block = $this->titled('BasicBlock', $this->titled('SharedBlocks'));
        $first = $this->titled('AliasBlock', $page);
        $second = $this->titled('AliasBlock', $this->titled('SharedBlocks'), NodeStatus::DRAFT);
        $second->setVisible(false);
        $this->refer($first, $block, 'block');
        $this->refer($first, $block, 'block');
        $this->refer($second, $block, 'block');
        $this->refer($this->titled('AliasBlock', $page, NodeStatus::DELETED), $block, 'block');
        $this->refer($page, $block, 'node_references');

        $group = $this->placements($block, Persona::EDITOR);
        self::assertSame(2, $group['total']);
        self::assertSame([
            'node' => $first->getId(),
            'nodeName' => $first->getNodeName(),
            'nodeType' => 'AliasBlock',
            'title' => $this->prefix.' AliasBlock',
            'status' => 'published',
            'visible' => $first->isVisible(),
            'locales' => ['en'],
            'field' => 'block',
            'page' => $page->getId(),
        ], $group['items'][0]);
        self::assertSame([$second->getId(), 'draft', false, null], [$group['items'][1]['node'], $group['items'][1]['status'], $group['items'][1]['visible'], $group['items'][1]['page']]);
        self::assertSame(2, $this->countPlaced($block, Persona::EDITOR));

        $lastPage = $this->get(\sprintf('/api/admin/nodes/%d/usage?group=placements&itemsPerPage=1&page=2', $block->getId()), Persona::EDITOR)['groups'];
        self::assertSame([$second->getId()], array_column($lastPage[0]['items'], 'node'));
        // A placement cannot be shared.
        self::assertNotContains('placements', array_column($this->get('/api/admin/nodes/'.$first->getId().'/usage', Persona::EDITOR)['groups'], 'key'));
    }

    public function testNothingChangesWithoutDeclaration(): void
    {
        $page = $this->titled('Page');
        $block = $this->titled('BasicBlock', $page);
        $placement = $this->titled('AliasBlock', $page);
        $this->refer($placement, $block, 'block');

        $client = self::createClient();
        $client->disableReboot();
        $container = $client->getContainer()->get('test.service_container');
        $container->get(NodeTypes::class)->get('AliasBlock')?->setSharedBlock(null);
        $container->get(DecoratedNodeTypes::class)->reset();
        $options = ['auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret']];

        self::assertNull($client->request('GET', '/api/admin/node_types/AliasBlock', $options)->toArray()['sharedBlock']);
        $usage = $client->request('GET', '/api/admin/nodes/'.$block->getId().'/usage', $options)->toArray();
        self::assertEqualsCanonicalizing(['nodes', 'markdown_links'], array_column($usage['groups'], 'key'));
        self::assertSame(0, $client->request('GET', '/api/admin/nodes?sharedBlock=1', $options)->toArray()['hydra:totalItems']);
        self::assertSame(3, $client->request('GET', '/api/admin/nodes?sharedBlock=0&search='.$this->prefix, $options)->toArray()['hydra:totalItems']);
    }

    private function titled(string $nodeType, ?Node $parent = null, NodeStatus $status = NodeStatus::PUBLISHED): Node
    {
        return $this->node($nodeType, $parent, $status, $this->prefix.' '.$nodeType)->getNode();
    }

    /**
     * @return list<int>
     */
    private function ids(Node ...$nodes): array
    {
        $ids = array_map(fn (Node $node) => (int) $node->getId(), array_values($nodes));
        sort($ids);

        return $ids;
    }

    /**
     * @return list<int> ids of the nodes of this test matching the filters
     */
    private function search(string $filters, Persona $persona): array
    {
        return array_column($this->get('/api/admin/nodes?search='.$this->prefix.$filters, $persona)['hydra:member'], 'id');
    }

    /**
     * @return array<string, mixed>
     */
    private function placements(Node $node, Persona $persona): array
    {
        return $this->get('/api/admin/nodes/'.$node->getId().'/usage?group=placements', $persona)['groups'][0];
    }

    private function countPlaced(Node $node, Persona $persona): int
    {
        return $this->get('/api/admin/nodes/usage_counts?id[]='.$node->getId(), $persona)['items'][$node->getId()]['groups']['placements'];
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
}
