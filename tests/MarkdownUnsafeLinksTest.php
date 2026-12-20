<?php

declare(strict_types=1);

namespace App\Tests;

use RZ\Roadiz\Markdown\MarkdownInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Every Markdown converter refuses script URLs in links.
 */
final class MarkdownUnsafeLinksTest extends KernelTestCase
{
    public function testScriptLinksAreNotRendered(): void
    {
        /** @var MarkdownInterface $markdown */
        $markdown = self::getContainer()->get(MarkdownInterface::class);
        $input = '[x](javascript:alert(1)) [y](https://roadiz.io)';

        foreach ([
            'text' => $markdown->text($input),
            'textExtra' => $markdown->textExtra($input),
            'line' => $markdown->line($input),
            'text html' => $markdown->text($input, true),
            'textExtra html' => $markdown->textExtra($input, true),
        ] as $name => $html) {
            self::assertStringNotContainsStringIgnoringCase('javascript:', $html, $name);
            self::assertStringContainsString('href="https://roadiz.io"', $html, $name);
        }
    }
}
