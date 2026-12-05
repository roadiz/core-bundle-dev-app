<?php

declare(strict_types=1);

namespace App\Tests;

use RZ\Roadiz\CoreBundle\SearchEngine\NodeSourceSearchHandlerInterface;
use RZ\Roadiz\SolrBundle\NodeSourceSearchHandler;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Search boost and highlighting options chosen by a request never apply to the
 * searches of a later request handled by the same kernel (long-running worker).
 */
final class SearchHandlerStateIsolationTest extends KernelTestCase
{
    public function testBoostAndHighlightingDoNotOutliveTheirRequest(): void
    {
        $container = static::getContainer();
        $handler = $container->get(NodeSourceSearchHandlerInterface::class);
        self::assertInstanceOf(NodeSourceSearchHandler::class, $handler);
        $boost = new \ReflectionMethod($handler, 'getBoostFunction');
        self::assertNull($boost->invoke($handler));
        $defaultFragmentSize = $handler->getHighlightingFragmentSize();

        // A back-office search boosts recent updates with a custom fragment size.
        $handler->boostByUpdateDate();
        $handler->setHighlightingFragmentSize($defaultFragmentSize + 50);

        $container->get('services_resetter')->reset();

        self::assertNull($boost->invoke($handler), 'A later request starts without boost.');
        self::assertSame($defaultFragmentSize, $handler->getHighlightingFragmentSize(), 'A later request starts with the default fragment size.');
    }
}
