<?php

declare(strict_types=1);

namespace App\Tests;

use RZ\Roadiz\CoreBundle\SearchEngine\NodeSourceSearchHandler;
use RZ\Roadiz\CoreBundle\SearchEngine\NodeSourceSearchHandlerInterface;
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
        $boostedByUpdateDate = new \ReflectionProperty($handler, 'boostByUpdateDate');
        self::assertFalse($boostedByUpdateDate->getValue($handler));
        $defaultFragmentSize = $handler->getHighlightingFragmentSize();
        $defaultBsType = $handler->getHighlightingBsType();

        // A back-office search boosts recent updates with custom highlighting.
        $handler->boostByUpdateDate();
        $handler->setHighlightingFragmentSize($defaultFragmentSize + 50);
        $handler->setHighlightingBsType('SENTENCE');

        $container->get('services_resetter')->reset();

        self::assertFalse($boostedByUpdateDate->getValue($handler), 'A later request starts without boost.');
        self::assertSame(
            $defaultFragmentSize,
            $handler->getHighlightingFragmentSize(),
            'A later request starts with the default fragment size.'
        );
        self::assertSame(
            $defaultBsType,
            $handler->getHighlightingBsType(),
            'A later request starts with the default break iterator type.'
        );
    }
}
