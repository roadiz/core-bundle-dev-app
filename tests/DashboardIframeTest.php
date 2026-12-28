<?php

declare(strict_types=1);

namespace App\Tests;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Twig\Environment;

/**
 * The dashboard embed code setting only displays iframes, with their URL and presentation attributes.
 */
final class DashboardIframeTest extends KernelTestCase
{
    /**
     * @dataProvider embedCodeProvider
     */
    public function testIframesOnly(?string $embedCode, string $expected): void
    {
        /** @var Environment $twig */
        $twig = self::getContainer()->get('twig');

        self::assertSame($expected, $twig->createTemplate('{{ code|iframes_only }}')->render(['code' => $embedCode]));
    }

    /**
     * @return iterable<string, array{string|null, string}>
     */
    public static function embedCodeProvider(): iterable
    {
        yield 'no value' => [null, ''];
        yield 'blank' => [' ', ''];
        yield 'analytics embed code' => [
            '<iframe plausible-embed src="https://plausible.io/share/example.test?auth=abc&embed=true" scrolling="no" frameborder="0" loading="lazy" style="width: 1px; min-width: 100%; height: 1600px;"></iframe><div>Stats</div><script async src="https://plausible.io/js/embed.host.js"></script>',
            '<iframe src="https://plausible.io/share/example.test?auth=abc&amp;embed=true" style="width: 1px; min-width: 100%; height: 1600px;" loading="lazy" frameborder="0"></iframe>',
        ];
        yield 'local path and accents' => [
            '<iframe src="/stats" title="Fréquentation « été »" allowfullscreen></iframe>',
            '<iframe src="/stats" title="Fréquentation « été »" allowfullscreen=""></iframe>',
        ];
        yield 'other attributes' => [
            '<iframe src="https://example.test/" srcdoc="&lt;p&gt;text&lt;/p&gt;" onload="run()"></iframe>',
            '<iframe src="https://example.test/"></iframe>',
        ];
        yield 'not a web URL' => ['<iframe src="data:text/html,text"></iframe>', ''];
        yield 'no URL' => ['<iframe srcdoc="text"></iframe><p>Text</p>', ''];
    }
}
