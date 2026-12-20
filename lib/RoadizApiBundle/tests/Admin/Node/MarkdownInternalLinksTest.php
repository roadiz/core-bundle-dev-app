<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Admin\Node;

use RZ\Roadiz\ApiBundle\Admin\Node\MarkdownInternalLinks;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The parser is bounded: a pathological value (here, 2,000 nested list levels, about 10 s unbounded) is parsed
 * quickly, and its links are still found.
 */
final class MarkdownInternalLinksTest extends KernelTestCase
{
    public function testPathologicalValueIsParsedQuicklyAndKeepsItsLinks(): void
    {
        $links = self::getContainer()->get(MarkdownInternalLinks::class);
        self::assertInstanceOf(MarkdownInternalLinks::class, $links);
        $nested = implode("\n", array_map(static fn (int $level): string => str_repeat('  ', $level).'- item', range(0, 2000)));

        $start = microtime(true);
        $extracted = $links->extract([12 => ['body' => $nested."\n\nSee [the page](/about-us)."]]);

        self::assertLessThan(2.0, microtime(true) - $start);
        self::assertCount(1, $extracted[12] ?? []);
        self::assertSame(['body', '/about-us'], \array_slice($extracted[12][0], 0, 2));
        self::assertSame('about-us', $extracted[12][0][3]);
    }
}
