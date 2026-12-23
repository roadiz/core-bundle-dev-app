<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Yaml\Yaml;

/**
 * The Bruno collection has at least one request for each operation of the administration surface
 * (`/api/admin/*`, `/api/cli/*`), and no request for an operation that no longer exists.
 */
final class BrunoCollectionTest extends KernelTestCase
{
    private const string FOLDER = __DIR__.'/../../../bruno/Roadiz development app/Admin API';

    public function testEveryAdminOperationHasARequest(): void
    {
        if (!is_dir(self::FOLDER)) {
            self::markTestSkipped('The Bruno collection is left out of Docker images.');
        }

        $operations = $this->getOperations();
        $covered = [];
        $unknown = [];
        foreach ($this->getRequests() as $file => $request) {
            $operation = $this->findOperation($request, $operations);
            if (null === $operation) {
                $unknown[] = $file.' ('.$request.')';
            } else {
                $covered[] = $operation;
            }
        }

        self::assertSame(
            ['operations without Bruno request' => [], 'Bruno requests without operation' => []],
            ['operations without Bruno request' => array_values(array_diff(array_keys($operations), $covered)), 'Bruno requests without operation' => $unknown],
            'Update the requests of the "Admin API" folder of the Bruno collection.'
        );
    }

    /**
     * @return non-empty-array<string, string> pattern of the requests by operation, e.g. `GET /api/admin/nodes/{id}`
     */
    private function getOperations(): array
    {
        $router = self::getContainer()->get(RouterInterface::class);
        self::assertInstanceOf(RouterInterface::class, $router);
        $operations = [];
        foreach ($router->getRouteCollection() as $route) {
            // API Platform adds not exposed (404) items to give an IRI to resources without one.
            if (1 !== preg_match('#^/api/(admin|cli)/#', $route->getPath()) || 'api_platform.action.not_exposed' === $route->getDefault('_controller')) {
                continue;
            }
            $path = str_replace('.{_format}', '', $route->getPath());
            // A route variable is a Bruno variable or a value it accepts, a literal segment is itself.
            $pattern = preg_replace_callback(
                '#\\\\\{(\w+)\\\\\}#',
                static fn (array $variable): string => '(?:\{\{\w+\}\}|'.($route->getRequirement($variable[1]) ?? '[^/{]+').')',
                preg_quote($path, '#')
            );
            foreach ($route->getMethods() as $method) {
                $operations[$method.' '.$path] = '#^'.$method.' '.$pattern.'$#';
            }
        }
        ksort($operations);
        self::assertNotEmpty($operations);

        return $operations;
    }

    /**
     * @return array<string, string> method and path without query string, by file name
     */
    private function getRequests(): array
    {
        $requests = [];
        foreach ((new Finder())->files()->in(self::FOLDER)->name('*.yml')->notName('folder.yml')->sortByName() as $file) {
            $http = Yaml::parse($file->getContents())['http'];
            $requests[$file->getRelativePathname()] = $http['method'].' '.preg_replace('#^\{\{baseUrl\}\}|\?.*$#', '', $http['url']);
        }

        return $requests;
    }

    /**
     * The operation with the least variables wins, as `/nodes/usage_counts` over `/nodes/{id}`.
     *
     * @param array<string, string> $operations
     */
    private function findOperation(string $request, array $operations): ?string
    {
        $matches = array_keys(array_filter($operations, static fn (string $pattern): bool => 1 === preg_match($pattern, $request)));
        usort($matches, static fn (string $a, string $b): int => substr_count($a, '{') <=> substr_count($b, '{'));

        return $matches[0] ?? null;
    }
}
