<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\TwigExtension;

use PHPUnit\Framework\TestCase;
use RZ\Roadiz\CoreBundle\TwigExtension\RoadizExtension;

/**
 * The main color setting is printed as is in stylesheets, it must be a CSS color.
 */
final class RoadizExtensionTest extends TestCase
{
    /**
     * @dataProvider colorProvider
     */
    public function testIsSafeCssColorValue(?string $value, bool $expected): void
    {
        self::assertSame($expected, RoadizExtension::isSafeCssColorValue($value));
    }

    /**
     * @return iterable<string, array{string|null, bool}>
     */
    public static function colorProvider(): iterable
    {
        yield 'hexadecimal' => ['#d43ed1', true];
        yield 'name' => ['rebeccapurple', true];
        yield 'rgba()' => ['rgba(220, 20, 60, 0.5)', true];
        yield 'hsl()' => ['hsl(348deg 83% 47%)', true];
        yield 'no value' => [null, false];
        yield 'empty' => ['', false];
        yield 'more than a color' => ['red; color: blue', false];
        yield 'tag' => ['red</style>', false];
        yield 'quote' => ["red'", false];
    }
}
