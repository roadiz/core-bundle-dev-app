<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeDecorator;
use RZ\Roadiz\CoreBundle\Enum\NodeTypeDecoratorProperty;
use Zenstruck\Foundry\Test\Factories;

/**
 * `GET /api/admin/node_types[/{name}]`: decorated schemas, fields filtered by
 * NodeTypeFieldVoter::VIEW, flags of D6, pagination and field selection.
 */
final class NodeTypesTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    public function testPageSchema(): void
    {
        $page = $this->getSchema('Page', Persona::EDITOR);

        self::assertSame('Page', $page['name']);
        self::assertTrue($page['reachable']);
        self::assertFalse($page['publishable']);
        self::assertTrue($page['nodesVisibleByDefault']);
        self::assertFalse($this->getSchema('Neutral', Persona::EDITOR)['nodesVisibleByDefault']);
        self::assertNull($page['allowedChildren']);
        self::assertSame(['Menu', 'MenuLink', 'Page'], $this->getSchema('Menu', Persona::EDITOR)['allowedChildren']);
        self::assertNull($page['sharedBlock']);
        self::assertSame(['field' => 'block', 'container' => 'SharedBlocks'], $this->getSchema('AliasBlock', Persona::EDITOR)['sharedBlock']);
        $fields = array_column($page['fields'], null, 'name');
        self::assertSame([
            '@type' => 'AdminNodeTypeField',
            'name' => 'sub_title',
            'label' => 'Sub-title',
            'description' => 'Sub-title description',
            'type' => 'string',
            'groupName' => null,
            'required' => true,
            'universal' => false,
            'translatable' => true,
            'excludeFromTranslation' => false,
            'visible' => true,
            'minLength' => null,
            'maxLength' => null,
            'allowedNodeTypes' => null,
            'proposedNodeTypes' => null,
            'choices' => null,
        ], $fields['sub_title']);
        self::assertArrayNotHasKey('@id', $fields['sub_title']);
        // Universal: shared by all translations.
        self::assertTrue($fields['color']['universal']);
        self::assertFalse($fields['color']['translatable']);
        self::assertSame('colour', $fields['color']['type']);
        // Proposed child types are a hint.
        self::assertSame(['BasicBlock', 'GroupBlock', 'ArticleFeedBlock', 'AliasBlock'], $fields['children']['proposedNodeTypes']);
        self::assertNull($fields['children']['allowedNodeTypes']);
    }

    public function testFlagsAndCardinalities(): void
    {
        $block = array_column($this->getSchema('AliasBlock', Persona::EDITOR)['fields'], null, 'name')['block'];
        self::assertSame('nodes', $block['type']);
        self::assertSame(['BasicBlock', 'GroupBlock', 'ArticleFeedBlock'], $block['allowedNodeTypes']);
        self::assertSame(1, $block['maxLength']);

        // Excluded from automatic translation only: still translatable.
        $url = array_column($this->getSchema('MenuLink', Persona::EDITOR)['fields'], null, 'name')['link_external_url'];
        self::assertTrue($url['excludeFromTranslation']);
        self::assertTrue($url['translatable']);

        $layout = array_column($this->getSchema('Fields', Persona::ADMIN)['fields'], null, 'name')['layout'];
        self::assertSame('single-choice', $layout['type']);
        self::assertSame(['dark', 'transparent'], $layout['choices']);
    }

    /**
     * NodeTypeFieldVoter::VIEW: custom-form fields need ROLE_ACCESS_CUSTOMFORMS, in the item and in
     * the collection.
     */
    public function testFieldsAreFilteredByViewVote(): void
    {
        self::assertNotContains('custom_form', array_column($this->getSchema('Page', Persona::EDITOR)['fields'], 'name'));
        self::assertContains('custom_form', array_column($this->getSchema('Page', Persona::ADMIN)['fields'], 'name'));

        $response = self::createClient()->request('GET', '/api/admin/node_types?itemsPerPage=50', [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
        ]);
        self::assertResponseIsSuccessful();
        $page = array_column($response->toArray()['hydra:member'], null, 'name')['Page'];
        self::assertNotContains('custom_form', array_column($page['fields'], 'name'));
    }

    /**
     * The schema reads the decorated node-types, as the back-office forms do.
     */
    public function testDecoratorsAreApplied(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $nodeType = self::getContainer()->get(NodeTypes::class)->get('Page');
        self::assertInstanceOf(NodeType::class, $nodeType);
        $decorators = [
            NodeTypeDecorator::withNodeType($nodeType, $nodeType->getFieldByName('content'), NodeTypeDecoratorProperty::NODE_TYPE_FIELD_UNIVERSAL, '1'),
            NodeTypeDecorator::withNodeType($nodeType, $nodeType->getFieldByName('content'), NodeTypeDecoratorProperty::NODE_TYPE_FIELD_MAX_LENGTH, '42'),
        ];
        foreach ($decorators as $decorator) {
            $em->persist($decorator);
        }
        $em->flush();

        try {
            self::ensureKernelShutdown();
            $content = array_column($this->getSchema('Page', Persona::EDITOR)['fields'], null, 'name')['content'];
            self::assertTrue($content['universal']);
            self::assertFalse($content['translatable']);
            self::assertSame(42, $content['maxLength']);
        } finally {
            $em = self::getContainer()->get(EntityManagerInterface::class);
            $em->getConnection()->executeStatement("DELETE FROM node_type_decorators WHERE path = 'Page.content'");
        }
    }

    public function testUnknownNameIs404(): void
    {
        $secret = self::personaApiToken(Persona::EDITOR)['secret'];
        // The node-type bag is also keyed by node-source class names.
        foreach (['DoesNotExist', 'App\GeneratedEntity\NSPage', 'page'] as $name) {
            self::createClient()->request('GET', '/api/admin/node_types/'.rawurlencode($name), ['auth_bearer' => $secret]);
            self::assertProblemJson(404);
        }
    }

    public function testCollectionIsSortedAndPaginated(): void
    {
        $secret = self::personaApiToken(Persona::EDITOR)['secret'];
        $names = array_map(fn (NodeType $nodeType) => $nodeType->getName(), self::getContainer()->get(NodeTypes::class)->all());
        sort($names);

        $response = self::createClient()->request('GET', '/api/admin/node_types?itemsPerPage=2&page=2', ['auth_bearer' => $secret]);

        self::assertResponseIsSuccessful();
        $collection = $response->toArray();
        self::assertSame(\count($names), $collection['hydra:totalItems']);
        self::assertSame(\array_slice($names, 2, 2), array_column($collection['hydra:member'], 'name'));
        self::assertSame('/api/admin/node_types?itemsPerPage=2&page=3', $collection['hydra:view']['hydra:next']);

        self::createClient()->request('GET', '/api/admin/node_types?page=0', ['auth_bearer' => $secret]);
        self::assertProblemJson(400);
    }

    public function testPropertySelection(): void
    {
        $response = self::createClient()->request('GET', '/api/admin/node_types/Page?properties[]=name&properties[fields][]=name', [
            'auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret'],
        ]);

        self::assertResponseIsSuccessful();
        $page = $response->toArray();
        self::assertSame(['@context', '@id', '@type', 'name', 'fields'], array_keys($page));
        self::assertSame(['@type', 'name'], array_keys($page['fields'][0]));
    }

    /**
     * @return array<string, mixed>
     */
    private function getSchema(string $name, Persona $persona): array
    {
        $response = self::createClient()->request('GET', '/api/admin/node_types/'.$name, [
            'auth_bearer' => self::personaApiToken($persona)['secret'],
        ]);
        self::assertResponseIsSuccessful();

        return $response->toArray();
    }
}
