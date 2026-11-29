<?php

declare(strict_types=1);

namespace App\Tests;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Extractor\YamlResourceExtractor;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Operations;
use ApiPlatform\Metadata\Resource\Factory\ExtractorResourceMetadataCollectionFactory;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use PHPUnit\Framework\TestCase;
use RZ\Roadiz\CoreBundle\Api\Metadata\UserResourceMetadataCollectionFactory;
use RZ\Roadiz\CoreBundle\Entity\User;

/**
 * The User Get operation comes from each project YAML, copied from RoadizUserBundle config:
 * the target user check must apply whatever the project security expression is.
 */
final class UserResourceMetadataTest extends TestCase
{
    private const GUARD = " and (not object.isSuperAdmin() or is_granted('ROLE_SUPERADMIN'))";
    private const OWN_USER = 'object.getUserIdentifier() === user?.getUserIdentifier()';

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideProjectYamlFiles(): iterable
    {
        // Both files declare the same Get security on 2.3.
        yield 'user bundle config' => [
            'lib/RoadizUserBundle/config/api_resources/user.yaml',
            "(is_granted('ROLE_ACCESS_USERS') or " . self::OWN_USER . ')' . self::GUARD,
        ];
        yield 'project with object == user' => [
            'config/api_resources/user.yaml',
            "(is_granted('ROLE_ACCESS_USERS') or " . self::OWN_USER . ')' . self::GUARD,
        ];
    }

    /**
     * @dataProvider provideProjectYamlFiles
     */
    public function testProjectYamlGetOperationChecksTargetUser(string $file, string $expectedSecurity): void
    {
        $factory = new UserResourceMetadataCollectionFactory(
            new ExtractorResourceMetadataCollectionFactory(new YamlResourceExtractor([\dirname(__DIR__) . '/' . $file]))
        );

        $get = $this->findOperation($factory->create(User::class), Get::class);

        self::assertSame($expectedSecurity, $get->getSecurity());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideCustomSecurityExpressions(): iterable
    {
        yield 'members can read each other' => ["is_granted('ROLE_USER')", "(is_granted('ROLE_USER'))" . self::GUARD];
        yield 'reversed self comparison' => ['user == object', '(' . self::OWN_USER . ')' . self::GUARD];
        yield 'property comparison is kept' => [
            'object == user.getUser() or object.getId() == user.id',
            '(object == user.getUser() or object.getId() == user.id)' . self::GUARD,
        ];
    }

    /**
     * @dataProvider provideCustomSecurityExpressions
     */
    public function testCustomSecurityExpressionOnlyGetsTargetGuard(string $security, string $expectedSecurity): void
    {
        $operations = $this->createOperations(new Get(security: $security));

        self::assertSame($expectedSecurity, $operations['get']->getSecurity());
    }

    public function testPublicGetAndDtoOutputGetAreUnchanged(): void
    {
        self::assertNull($this->createOperations(new Get())['get']->getSecurity());
        self::assertSame(
            "is_granted('ROLE_USER')",
            $this->createOperations(new Get(security: "is_granted('ROLE_USER')", output: ['class' => \stdClass::class]))['get']->getSecurity()
        );
    }

    /**
     * @return array<string, Operation>
     */
    private function createOperations(Get $get): array
    {
        $inner = new class ($get) implements ResourceMetadataCollectionFactoryInterface {
            public function __construct(private readonly Get $get)
            {
            }

            public function create(string $resourceClass): ResourceMetadataCollection
            {
                return new ResourceMetadataCollection($resourceClass, [
                    (new ApiResource())->withOperations(new Operations(['get' => $this->get])),
                ]);
            }
        };
        $factory = new UserResourceMetadataCollectionFactory($inner);

        return iterator_to_array($factory->create(User::class)[0]->getOperations() ?? []);
    }

    /**
     * @param class-string<HttpOperation> $class
     */
    private function findOperation(ResourceMetadataCollection $collection, string $class): HttpOperation
    {
        foreach ($collection as $resource) {
            foreach ($resource->getOperations() ?? [] as $operation) {
                if ($operation instanceof $class) {
                    return $operation;
                }
            }
        }
        self::fail($class . ' operation not found.');
    }
}
