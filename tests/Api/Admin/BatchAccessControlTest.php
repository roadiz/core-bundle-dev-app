<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use Zenstruck\Foundry\Test\Factories;

/**
 * Sub-requests skip the firewall: the batch applies the project's `access_control` rules to each operation
 * (BatchAccessControlKernel denies `PUT /api/admin/nodes/{id}/tags` to everybody).
 */
final class BatchAccessControlTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    private ?int $parent = null;

    #[\Override]
    protected static function getKernelClass(): string
    {
        return BatchAccessControlKernel::class;
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $node = null !== $this->parent ? $em->find(Node::class, $this->parent) : null;
        if (null !== $node) {
            $em->remove($node);
            $em->flush();
        }

        parent::tearDown();
    }

    public function testOperationsFollowAccessControl(): void
    {
        $parent = $this->createNode();
        $secret = self::personaApiToken(Persona::EDITOR)['secret'];

        // The rule applies to the request itself.
        self::createClient()->request('PUT', '/api/admin/nodes/'.$parent.'/tags', ['auth_bearer' => $secret, 'json' => ['tags' => []]]);
        self::assertProblemJson(403);

        self::createClient()->request('POST', '/api/admin/batch', [
            'auth_bearer' => $secret,
            'json' => ['operations' => [
                ['method' => 'POST', 'path' => '/api/admin/nodes/'.$parent.'/children', 'body' => ['nodeType' => 'Page']],
                ['method' => 'PUT', 'path' => '/api/admin/nodes/{{0.id}}/tags', 'body' => ['tags' => []]],
            ]],
        ]);
        self::assertSame(1, self::assertProblemJson(403)['operationIndex'] ?? null);
        $children = self::getContainer()->get(EntityManagerInterface::class)->getConnection()
            ->fetchFirstColumn('SELECT id FROM nodes WHERE parent_node_id = ?', [$parent]);
        self::assertSame([], $children);
    }

    /**
     * A token without administration is refused an operation requiring an administration role (403, everything
     * rolled back), which the same user's full token may run: the sub-requests see the reduced roles of the batch.
     */
    public function testTokenWithoutAdministrationIsRefusedAdministrationOperations(): void
    {
        $parent = $this->createNode();
        $operations = [
            ['method' => 'POST', 'path' => '/api/admin/nodes/'.$parent.'/children', 'body' => ['nodeType' => 'Page']],
            ['method' => 'POST', 'path' => '/api/admin/nodes/{{0.id}}/publish'],
        ];
        $children = fn () => self::getContainer()->get(EntityManagerInterface::class)->getConnection()
            ->fetchFirstColumn('SELECT id FROM nodes WHERE parent_node_id = ?', [$parent]);

        self::createClient()->request('POST', '/api/admin/batch', [
            'auth_bearer' => self::personaApiToken(Persona::SUPERADMIN, administration: false)['secret'],
            'json' => ['operations' => $operations],
        ]);
        self::assertSame(1, self::assertProblemJson(403)['operationIndex'] ?? null);
        self::assertSame([], $children());

        $response = self::createClient()->request('POST', '/api/admin/batch', [
            'auth_bearer' => self::personaApiToken(Persona::SUPERADMIN)['secret'],
            'json' => ['operations' => $operations],
        ]);
        self::assertResponseIsSuccessful();
        self::assertSame([201, 200], array_column($response->toArray()['results'], 'status'));
        $em = self::getContainer()->get(EntityManagerInterface::class);
        foreach ($children() as $id) {
            $child = $em->find(Node::class, $id);
            self::assertInstanceOf(Node::class, $child);
            $em->remove($child);
        }
        $em->flush();
    }

    private function createNode(): int
    {
        $container = static::getContainer();
        $type = $container->get(NodeTypes::class)->get('Page');
        self::assertNotNull($type);
        $translation = $container->get(EntityManagerInterface::class)->getRepository(Translation::class)->findOneBy(['defaultTranslation' => true]);
        self::assertInstanceOf(Translation::class, $translation);
        $source = $container->get(UniqueNodeGenerator::class)->generate(nodeType: $type, translation: $translation, flush: true);

        return $this->parent = (int) $source->getNode()->getId();
    }
}
