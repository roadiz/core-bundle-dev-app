<?php

declare(strict_types=1);

namespace App\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Translation\Loader\XliffFileLoader;

/**
 * Labels displayed by the bundles which work without RoadizRozierBundle must not be translated by its catalogues only.
 */
final class SharedTranslationKeysTest extends TestCase
{
    private const string LIB = __DIR__.'/../lib/';
    private const array BUNDLES = ['RoadizCoreBundle', 'RoadizUserBundle', 'RoadizTwoFactorBundle', 'RoadizApiBundle'];
    private const string KEY = '[\'"]((?:[^\'"\\\\\n]|\\\\.)+)[\'"]';

    /**
     * Literals matched by the patterns which are not message keys.
     */
    private const array NOT_KEYS = [
        'confirmation.token.has.expired', // constraint message: validators domain
        'confirmation.token.is.invalid', // constraint message: validators domain
        'submitted.date', // CSV column
        'translation.locale', // API filter
    ];

    /**
     * @dataProvider provideLocales
     */
    public function testSharedKeysAreNotOnlyInRozierCatalogues(string $locale): void
    {
        $rozierOnly = array_diff_key($this->catalogue('RoadizRozierBundle', $locale), $this->catalogue('RoadizCoreBundle', $locale));
        $missing = [];
        foreach (self::BUNDLES as $bundle) {
            $keys = array_flip($this->usedKeys($bundle));
            self::assertNotEmpty($keys);
            $missing[$bundle] = array_keys(array_intersect_key(array_diff_key($keys, $this->catalogue($bundle, $locale)), $rozierOnly));
        }

        self::assertSame(array_fill_keys(self::BUNDLES, []), $missing, 'Move these keys to the catalogues of RoadizCoreBundle.');
    }

    /**
     * @return iterable<array{string}>
     */
    public static function provideLocales(): iterable
    {
        yield ['en'];
        yield ['fr'];
    }

    /**
     * @return array<string, string>
     */
    private function catalogue(string $bundle, string $locale): array
    {
        $messages = [];
        foreach ((new Finder())->files()->in(self::LIB.$bundle.'/translations')->name('messages.'.$locale.'.xlf') as $file) {
            $messages += (new XliffFileLoader())->load($file->getPathname(), $locale)->all('messages');
        }

        return $messages;
    }

    /**
     * @return list<string>
     */
    private function usedKeys(string $bundle): array
    {
        $patterns = [
            'php' => [
                '/\'(?:label|help|placeholder|invalid_message)\'\s*=>\s*'.self::KEY.'/',
                '/new FormError\(\s*'.self::KEY.'/',
                // Labels of enumerations, entities and choices
                '/=>\s*\'([a-zA-Z_-]+(?:\.[a-zA-Z_-]+)+)\'/',
                '/\'([a-zA-Z_-]+(?:\.[a-zA-Z_-]+)+)\'\s*=>/',
            ],
            'twig' => [
                '/\{%-?\s*trans[^%]*%\}\s*(.*?)\s*\{%-?\s*endtrans/s',
                '/'.self::KEY.'\s*\|\s*trans(?!\(\{\}, \'SchebTwoFactorBundle\')/',
            ],
        ];
        $keys = [];
        foreach ((new Finder())->files()->in([self::LIB.$bundle.'/src', ...array_filter([self::LIB.$bundle.'/templates'], is_dir(...))])->name(['*.php', '*.twig']) as $file) {
            foreach ($patterns[$file->getExtension()] as $pattern) {
                preg_match_all($pattern, $file->getContents(), $matches);
                $keys = [...$keys, ...$matches[1]];
            }
        }

        return array_values(array_diff(array_unique($keys), self::NOT_KEYS));
    }
}
