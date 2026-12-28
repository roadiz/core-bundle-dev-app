<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Workflow;

use PHPUnit\Framework\TestCase;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Workflow\PreAuthorizedNodeTransitions;

final class PreAuthorizedNodeTransitionsTest extends TestCase
{
    private static function node(?int $id): Node
    {
        $node = new Node();
        if (null !== $id) {
            $node->setId($id);
        }

        return $node;
    }

    public function testMarkOnlyLivesDuringRunForItsNodeAndTransition(): void
    {
        $marks = new PreAuthorizedNodeTransitions();
        $node = self::node(1);

        self::assertFalse($marks->isPreAuthorized($node, 'publish'));
        $result = $marks->run($node, 'publish', function () use ($marks, $node): string {
            self::assertTrue($marks->isPreAuthorized($node, 'publish'));
            // Same id, another instance: the mark is bound to the node object the workflow guards receive.
            self::assertFalse($marks->isPreAuthorized(self::node(1), 'publish'));
            self::assertFalse($marks->isPreAuthorized($node, 'delete'));
            self::assertFalse($marks->isPreAuthorized(self::node(2), 'publish'));
            self::assertFalse($marks->isPreAuthorized(self::node(null), 'publish'));

            return 'done';
        });

        self::assertSame('done', $result);
        self::assertFalse($marks->isPreAuthorized($node, 'publish'));
    }

    public function testMarkIsClearedWhenCallbackThrows(): void
    {
        $marks = new PreAuthorizedNodeTransitions();
        $node = self::node(1);

        try {
            $marks->run($node, 'delete', fn () => throw new \RuntimeException('Transition failed'));
            self::fail('The callback exception must be thrown.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Transition failed', $exception->getMessage());
        }

        self::assertFalse($marks->isPreAuthorized($node, 'delete'));
    }

    public function testNestedRunKeepsOuterMark(): void
    {
        $marks = new PreAuthorizedNodeTransitions();
        $node = self::node(1);

        $marks->run($node, 'publish', function () use ($marks, $node): void {
            $marks->run($node, 'publish', fn () => null);
            self::assertTrue($marks->isPreAuthorized($node, 'publish'));
        });

        self::assertFalse($marks->isPreAuthorized($node, 'publish'));
    }

    /**
     * A worker reuses the service between requests: reset() drops any mark left by an interrupted request.
     */
    public function testResetClearsMarks(): void
    {
        $marks = new PreAuthorizedNodeTransitions();
        $node = self::node(1);

        $marks->run($node, 'publish', function () use ($marks, $node): void {
            $marks->reset();
            self::assertFalse($marks->isPreAuthorized($node, 'publish'));
        });
    }

    public function testMarksAreBoundToTheNodeObject(): void
    {
        $marks = new PreAuthorizedNodeTransitions();
        $unpersisted = self::node(null);

        $marks->run($unpersisted, 'publish', function () use ($marks, $unpersisted): void {
            self::assertTrue($marks->isPreAuthorized($unpersisted, 'publish'));
            self::assertFalse($marks->isPreAuthorized(self::node(null), 'publish'));
        });
        self::assertFalse($marks->isPreAuthorized($unpersisted, 'publish'));
    }
}
