<?php

declare(strict_types=1);

namespace App\Tests;

use PHPUnit\Framework\TestCase;
use RZ\Roadiz\CoreBundle\Routing\NodePathTree;

final class NodePathTreeTest extends TestCase
{
    public function testBranchIsListedLevelByLevel(): void
    {
        $tree = new NodePathTree([1 => self::node('a', null), 2 => self::node('b', 1), 3 => self::node('c', 1), 4 => self::node('d', 2)]);

        self::assertSame([1, 2, 3, 4], $tree->subtree(1));
        self::assertSame('a/b/d', $tree->path(4, 1));
    }

    public function testCycleOfParentsEnds(): void
    {
        $tree = new NodePathTree([1 => self::node('a', 2), 2 => self::node('b', 1)]);

        self::assertSame([1, 2], $tree->subtree(1));
        self::assertSame('b/a', $tree->path(1, 1));
    }

    /**
     * @return array{parent: int|null, nodeName: string, nodeType: string, visible: bool, home: bool, shadow: bool, aliases: array<int, list<string>>}
     */
    private static function node(string $name, ?int $parent): array
    {
        return ['parent' => $parent, 'nodeName' => $name, 'nodeType' => 'Page', 'visible' => true, 'home' => false, 'shadow' => false, 'aliases' => [1 => []]];
    }
}
