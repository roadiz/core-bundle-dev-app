<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin\Usage;

use App\Story\Persona;
use App\Story\PersonaStory;
use App\Tests\Helper\PersonaClientTrait;
use RZ\Roadiz\ApiBundle\Admin\Usage\AdminUsageContributorInterface;
use RZ\Roadiz\ApiBundle\Admin\Usage\NodeReferencesUsageContributor;
use RZ\Roadiz\ApiBundle\Tests\Admin\Usage\AdminUsageContributorTestCase;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesToNodes;
use RZ\Roadiz\CoreBundle\Entity\User;

/**
 * Nodes referencing a node in a `nodes` field: readable nodes (chroot), viewable fields. The
 * fixture chroot node (Page level 2) is referenced by nodes outside the chroot (e.g. the home
 * page and the "Section link" menu link).
 */
final class NodeReferencesUsageContributorTest extends AdminUsageContributorTestCase
{
    use PersonaClientTrait;
    use UsageFixturesTrait;

    public function testItemsAreReferencingNodesAndFields(): void
    {
        $subject = $this->subject();
        self::assertInstanceOf(Node::class, $subject);
        $this->authenticate(self::persona(Persona::EDITOR));

        [$items, $total] = $this->getContributor()->getUsage($subject, 0, 50);
        $fields = $this->getEntityManager()->getConnection()->fetchFirstColumn('SELECT field_name FROM nodes_to_nodes WHERE node_b_id = ?', [$subject->getId()]);
        sort($fields);

        self::assertSame(\count($fields), $total);
        self::assertContains([
            'node' => $this->source('Page level 1')->getNode()->getId(),
            'nodeName' => 'page-level-1',
            'title' => 'Page level 1',
            'field' => 'node_references',
        ], $items);
        self::assertSame($fields, self::sortedFields($items));
    }

    public function testChrootedActorOnlyGetsItsScope(): void
    {
        $subject = $this->subject();
        $this->authenticate(self::persona(Persona::EDITOR_CHROOTED));

        self::assertSame([[[
            'node' => $this->source('Page level 4')->getNode()->getId(),
            'nodeName' => 'page-level-4',
            'title' => 'Page level 4',
            'field' => 'node_references',
        ]], 1], $this->getContributor()->getUsage($subject, 0, 50));
    }

    #[\Override]
    protected function getContributor(): AdminUsageContributorInterface
    {
        return static::getContainer()->get(NodeReferencesUsageContributor::class);
    }

    /**
     * The chroot node, also referenced by Page level 4 (inside the chroot).
     */
    #[\Override]
    protected function createSubject(): Node
    {
        $em = $this->getEntityManager();
        $node = $em->getRepository(Node::class)->findOneBy(['nodeName' => PersonaStory::CHROOT_NODE_NAME]);
        self::assertInstanceOf(Node::class, $node);
        $em->persist((new NodesToNodes($this->source('Page level 4')->getNode(), $node))->setFieldName('node_references')->setPosition(99));

        return $node;
    }

    #[\Override]
    protected function getUnprivilegedUser(): User
    {
        return self::persona(Persona::BACKEND_MINIMAL);
    }

    #[\Override]
    protected function getPrivilegedUser(): User
    {
        return self::persona(Persona::EDITOR);
    }

    /**
     * @param list<array<string, mixed>> $items
     *
     * @return list<mixed>
     */
    private static function sortedFields(array $items): array
    {
        $fields = array_column($items, 'field');
        sort($fields);

        return $fields;
    }
}
