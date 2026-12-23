<?php

declare(strict_types=1);

namespace App\Tests\Rozier;

use PHPUnit\Framework\TestCase;
use RZ\Roadiz\RozierBundle\Vite\JsonManifestResolver;
use Symfony\Component\Asset\Package;
use Symfony\Component\Asset\Packages;
use Symfony\Component\Asset\VersionStrategy\EmptyVersionStrategy;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class JsonManifestResolverCacheTest extends TestCase
{
    public function testManifestCachedByAPreviousVersionIsNotReused(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'manifest');
        $cache = new ArrayAdapter();

        try {
            $this->assertSame(['/bundles/roadizrozier/old.css'], $this->resolveCss($path, $cache, '2.7.63', 'old.css'));
            // Same version: manifest is still read from cache
            $this->assertSame(['/bundles/roadizrozier/old.css'], $this->resolveCss($path, $cache, '2.7.63', 'new.css'));
            $this->assertSame(['/bundles/roadizrozier/new.css'], $this->resolveCss($path, $cache, '2.7.70', 'new.css'));
        } finally {
            unlink($path);
        }
    }

    private function resolveCss(string $path, ArrayAdapter $cache, string $cmsVersion, string $css): array
    {
        file_put_contents($path, json_encode([
            'app/main.js' => ['file' => 'main.js', 'name' => 'main', 'isEntry' => true, 'css' => [$css]],
        ], JSON_THROW_ON_ERROR));

        return (new JsonManifestResolver(
            $path,
            new Packages(new Package(new EmptyVersionStrategy())),
            $cache,
            false,
            $cmsVersion,
        ))->getEntrypointCssFiles();
    }
}
