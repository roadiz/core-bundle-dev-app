<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\NodeType;

use Psr\Log\NullLogger;
use RZ\Roadiz\Contracts\NodeType\NodeTypeClassLocatorInterface;
use RZ\Roadiz\CoreBundle\Api\Model\WebResponse;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use RZ\Roadiz\CoreBundle\NodeType\ApiResourceGenerator;
use RZ\Roadiz\CoreBundle\NodeType\ApiResourceOperationNameGenerator;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;

class ApiResourceGeneratorTest extends KernelTestCase
{
    protected static function getGeneratedPath(): string
    {
        return dirname(__DIR__).'/generated_api_resources';
    }

    protected function getApiResourceGenerator(): ApiResourceGenerator
    {
        $this->bootKernel();
        $this->assertTrue($this->getContainer()->has(ApiResourceOperationNameGenerator::class));
        /** @var ApiResourceOperationNameGenerator $apiResourceOperationNameGenerator */
        $apiResourceOperationNameGenerator = $this->getContainer()->get(ApiResourceOperationNameGenerator::class);
        /** @var NodeTypeClassLocatorInterface $nodeTypeClassLocator */
        $nodeTypeClassLocator = $this->getContainer()->get(NodeTypeClassLocatorInterface::class);

        return new ApiResourceGenerator(
            $apiResourceOperationNameGenerator,
            $nodeTypeClassLocator,
            static::getGeneratedPath(),
            new NullLogger(),
            WebResponse::class
        );
    }

    public function testGenerate(): void
    {
        $apiResourceGenerator = $this->getApiResourceGenerator();

        $nodeType = new NodeType();
        $nodeType->setName('Test');

        $apiResourceGenerator->generate($nodeType);
        $resourcePath = $apiResourceGenerator->getResourcePath($nodeType);
        $this->assertFileExists($resourcePath);
        $this->assertFileEquals(
            dirname(__DIR__).'/expected_api_resources/nstest.yml',
            $resourcePath
        );
    }

    public function testReachableGenerate(): void
    {
        $apiResourceGenerator = $this->getApiResourceGenerator();

        $nodeType = new NodeType();
        $nodeType->setName('Test');
        $nodeType->setReachable(true);

        $apiResourceGenerator->generate($nodeType);
        $resourcePath = $apiResourceGenerator->getResourcePath($nodeType);
        $this->assertFileExists($resourcePath);
        $this->assertFileExists(dirname(__DIR__).'/generated_api_resources/web_response.yml');
        $this->assertFileEquals(
            dirname(__DIR__).'/expected_api_resources/nstest.yml',
            $resourcePath
        );
        $this->assertFileEquals(
            dirname(__DIR__).'/expected_api_resources/web_response.yml',
            dirname(__DIR__).'/generated_api_resources/web_response.yml',
        );
    }

    public function testMultipleGenerate(): void
    {
        $apiResourceGenerator = $this->getApiResourceGenerator();

        $nodeType = new NodeType();
        $nodeType->setName('Test');
        $nodeType->setReachable(true);

        $nodeType2 = new NodeType();
        $nodeType2->setName('SecondTest');
        $nodeType2->setReachable(true);

        $apiResourceGenerator->generate($nodeType);
        $resourcePath = $apiResourceGenerator->getResourcePath($nodeType);
        $this->assertFileExists($resourcePath);
        $this->assertFileEquals(
            dirname(__DIR__).'/expected_api_resources/nstest.yml',
            $resourcePath
        );

        $apiResourceGenerator->generate($nodeType2);
        $resourcePath2 = $apiResourceGenerator->getResourcePath($nodeType2);
        $this->assertFileExists($resourcePath2);
        $this->assertFileEquals(
            dirname(__DIR__).'/expected_api_resources/nssecondtest.yml',
            $resourcePath2
        );

        $this->assertFileExists(dirname(__DIR__).'/generated_api_resources/web_response.yml');
        $this->assertFileEquals(
            dirname(__DIR__).'/expected_api_resources/web_response_multiple.yml',
            dirname(__DIR__).'/generated_api_resources/web_response.yml',
        );
    }

    public function testRemoveGenerate(): void
    {
        $apiResourceGenerator = $this->getApiResourceGenerator();

        $nodeType = new NodeType();
        $nodeType->setName('Test');
        $nodeType->setReachable(true);

        $nodeType2 = new NodeType();
        $nodeType2->setName('SecondTest');
        $nodeType2->setReachable(true);

        $apiResourceGenerator->generate($nodeType);
        $apiResourceGenerator->generate($nodeType2);

        // Remove second node-type to check if operation
        // is removed from web_response
        $apiResourceGenerator->remove($nodeType2);
        $resourcePath2 = $apiResourceGenerator->getResourcePath($nodeType2);
        $this->assertFileDoesNotExist($resourcePath2);

        $this->assertFileExists(dirname(__DIR__).'/generated_api_resources/web_response.yml');
        $this->assertFileEquals(
            dirname(__DIR__).'/expected_api_resources/web_response.yml',
            dirname(__DIR__).'/generated_api_resources/web_response.yml',
        );
    }

    public function testExistingFileIsKeptAndDiffed(): void
    {
        $apiResourceGenerator = $this->getApiResourceGenerator();

        $nodeType = new NodeType();
        $nodeType->setName('Test');
        $resourcePath = $apiResourceGenerator->getResourcePath($nodeType);

        $this->assertSame($resourcePath, $apiResourceGenerator->generate($nodeType));
        // Identical file: nothing to write, no diff
        $this->assertNull($apiResourceGenerator->generate($nodeType));
        $this->assertNull($apiResourceGenerator->getResourceDiff($nodeType));

        $customized = str_replace('shortName: Test', 'shortName: CustomTest', (string) file_get_contents($resourcePath));
        file_put_contents($resourcePath, $customized);

        // Customized file: kept untouched
        $this->assertNull($apiResourceGenerator->generate($nodeType));
        $this->assertStringEqualsFile($resourcePath, $customized);

        $diff = $apiResourceGenerator->getResourceDiff($nodeType);
        $this->assertNotNull($diff);
        $this->assertStringStartsWith('--- '.$resourcePath."\n+++ ".$resourcePath." (generated)\n@@ -1,", $diff);
        $this->assertStringContainsString("\n-        shortName: CustomTest\n+        shortName: Test\n", $diff);
        $this->assertStringContainsString("\n-                shortName: CustomTest\n+                shortName: Test\n", $diff);
        $this->assertStringNotContainsString('document_display_sources', $diff, 'Unchanged lines far from changes are not in the diff');

        // Forced: overwritten with generated configuration
        $this->assertSame($resourcePath, $apiResourceGenerator->generate($nodeType, true));
        $this->assertFileEquals(dirname(__DIR__).'/expected_api_resources/nstest.yml', $resourcePath);
        $this->assertNull($apiResourceGenerator->getResourceDiff($nodeType));
    }

    public function testGenerateKeepsUnchangedWebResponseFile(): void
    {
        $apiResourceGenerator = $this->getApiResourceGenerator();

        $nodeType = new NodeType();
        $nodeType->setName('Test');
        $nodeType->setReachable(true);

        $apiResourceGenerator->generate($nodeType);
        $webResponsePath = static::getGeneratedPath().'/web_response.yml';
        $commented = "# Project comment\n".file_get_contents($webResponsePath);
        file_put_contents($webResponsePath, $commented);

        // Operation already exists: file content must be kept as is
        $apiResourceGenerator->generate($nodeType);
        $this->assertStringEqualsFile($webResponsePath, $commented);

        // Removing an unknown operation must not rewrite the file either
        $nodeType2 = new NodeType();
        $nodeType2->setName('SecondTest');
        $apiResourceGenerator->remove($nodeType2);
        $this->assertStringEqualsFile($webResponsePath, $commented);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $filesystem = new Filesystem();
        $filesystem->mkdir(static::getGeneratedPath());
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $filesystem = new Filesystem();
        $filesystem->remove(static::getGeneratedPath());
    }
}
