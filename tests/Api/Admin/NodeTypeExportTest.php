<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Symfony\Component\Filesystem\Filesystem;
use Zenstruck\Foundry\Test\Factories;

/**
 * `GET /api/admin/node_types/export/{documentation|typescript}`: the back-office exports, ROLE_ACCESS_NODETYPES.
 */
final class NodeTypeExportTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    public function testExportsDocumentation(): void
    {
        $response = $this->export('documentation', Persona::SUPERADMIN);

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/zip');
        self::assertMatchesRegularExpression('/^attachment; filename=documentation-\d{8}-\d{6}\.zip$/', (string) ($response->getHeaders()['content-disposition'][0] ?? ''));
        // API Platform's test response does not read file responses: read the sent one.
        $entries = $this->zipEntries((string) self::getClient()?->getInternalResponse()->getContent());
        self::assertContains('_sidebar.md', $entries);
        self::assertGreaterThan(1, \count($entries));
    }

    public function testExportsTypescriptDeclarations(): void
    {
        $response = $this->export('typescript', Persona::SUPERADMIN);

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/x-typescript');
        self::assertMatchesRegularExpression('/^attachment; filename=roadiz-app-\d{8}-\d{6}\.d\.ts$/', (string) ($response->getHeaders()['content-disposition'][0] ?? ''));
        self::assertStringContainsString('NSPage', $response->getContent());
    }

    /**
     * A read: allowed to read-only tokens.
     */
    public function testReadOnlyTokenExports(): void
    {
        $this->export('typescript', Persona::SUPERADMIN, readOnly: true);
        self::assertResponseStatusCodeSame(200);
    }

    public function testRequiresNodeTypesRole(): void
    {
        foreach (['documentation', 'typescript'] as $type) {
            $this->export($type, Persona::EDITOR);
            self::assertProblemJson(403);
        }
    }

    public function testUnknownTypeIs404(): void
    {
        $this->export('yaml', Persona::SUPERADMIN);
        self::assertProblemJson(404);
    }

    private function export(string $type, Persona $persona, bool $readOnly = false): \Symfony\Contracts\HttpClient\ResponseInterface
    {
        return self::createClient()->request('GET', '/api/admin/node_types/export/'.$type, [
            'auth_bearer' => self::personaApiToken($persona, $readOnly)['secret'],
        ]);
    }

    /**
     * @return list<string> entry names
     */
    private function zipEntries(string $content): array
    {
        $filesystem = new Filesystem();
        $path = $filesystem->tempnam(sys_get_temp_dir(), 'rz_test_zip_');
        $filesystem->dumpFile($path, $content);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path));
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $entries[] = (string) $zip->getNameIndex($i);
        }
        $zip->close();
        $filesystem->remove($path);

        return $entries;
    }
}
