<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Story\PersonaStory;
use App\Tests\Helper\PersonaClientTrait;
use RZ\Roadiz\ApiBundle\RoadizApiBundle;
use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use Zenstruck\Foundry\Test\Factories;

/**
 * `GET /api/admin/me` and `GET /api/admin/capabilities`: effective rights of the token serving
 * the request, without any personal or security data.
 */
final class MeTest extends ApiTestCase
{
    use PersonaClientTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    /**
     * @return iterable<string, array{Persona, bool}>
     */
    public static function personaProvider(): iterable
    {
        foreach ([Persona::BACKEND_MINIMAL, Persona::EDITOR, Persona::EDITOR_CHROOTED, Persona::ADMIN, Persona::SUPERADMIN] as $persona) {
            yield $persona->value => [$persona, false];
            yield $persona->value.' read-only' => [$persona, true];
        }
    }

    /**
     * @dataProvider personaProvider
     */
    public function testMe(Persona $persona, bool $readOnly): void
    {
        ['token' => $token, 'secret' => $secret] = self::personaApiToken($persona, $readOnly);
        $user = self::persona($persona);

        $response = self::createClient()->request('GET', '/api/admin/me', ['auth_bearer' => $secret]);

        self::assertResponseIsSuccessful();
        $me = $response->toArray();
        // Exact key set: no email, password, 2FA, confirmation token nor security dates.
        self::assertSame(['@context', '@id', '@type', 'apiVersion', 'extensions', 'id', 'username', 'roles', 'chroot', 'token', 'inbox'], array_keys($me));
        self::assertSame('/api/admin/me', $me['@id']);
        self::assertSame(RoadizApiBundle::API_VERSION, $me['apiVersion']);
        // No admin extension in the regular test container (see AdminExtensionsMeTest).
        self::assertSame([], $me['extensions']);
        self::assertSame($user->getId(), $me['id']);
        self::assertSame($user->getUserIdentifier(), $me['username']);
        self::assertEqualsCanonicalizing(
            self::getContainer()->get('security.role_hierarchy')->getReachableRoleNames($user->getRoles()),
            $me['roles'],
        );
        self::assertSame([
            'id' => $token->getId(),
            'name' => $token->getName(),
            'readOnly' => $readOnly,
            'administration' => true,
            'expiresAt' => $token->getExpiresAt()->format(\DATE_ATOM),
            'sessionExpiresAt' => null,
        ], $me['token']);

        $chroot = $user->getChroot();
        self::assertSame(
            $chroot instanceof Node ? ['id' => $chroot->getId(), 'nodeName' => $chroot->getNodeName()] : null,
            $me['chroot'],
        );
        if (Persona::EDITOR_CHROOTED === $persona) {
            self::assertNotNull($me['chroot']);
        }
        self::assertStringNotContainsString($secret, (string) $response->getContent());
    }

    /**
     * Persona × token mode ⇒ subject-less node attributes, whether the visible node-types are
     * creatable at the root, and the creatable entities.
     *
     * @return iterable<string, array{Persona, bool, array<string, bool>, bool, list<string>}>
     */
    public static function capabilitiesProvider(): iterable
    {
        $none = ['SEARCH' => false, 'READ_AT_ROOT' => false, 'CREATE_AT_ROOT' => false];
        $all = ['SEARCH' => true, 'READ_AT_ROOT' => true, 'CREATE_AT_ROOT' => true];
        $readOnly = array_merge($all, ['CREATE_AT_ROOT' => false]);
        $editor = ['documents', 'folders', 'tags'];
        $entities = ['attribute_groups', 'attributes', 'custom_forms', 'documents', 'folders', 'groups', 'node_type_decorators', 'realms', 'setting_groups', 'settings', 'tags', 'translations', 'users', 'webhooks'];

        yield 'backend_minimal' => [Persona::BACKEND_MINIMAL, false, $none, false, []];
        yield 'user_manager' => [Persona::USER_MANAGER, false, $none, false, ['groups', 'users']];
        yield 'editor' => [Persona::EDITOR, false, $all, true, $editor];
        yield 'editor read-only' => [Persona::EDITOR, true, $readOnly, false, []];
        yield 'editor_chrooted' => [Persona::EDITOR_CHROOTED, false, ['SEARCH' => true, 'READ_AT_ROOT' => false, 'CREATE_AT_ROOT' => false], false, $editor];
        yield 'admin' => [Persona::ADMIN, false, $all, true, $entities];
        yield 'superadmin' => [Persona::SUPERADMIN, false, $all, true, $entities];
        yield 'superadmin read-only' => [Persona::SUPERADMIN, true, $readOnly, false, []];
    }

    /**
     * @dataProvider capabilitiesProvider
     *
     * @param array<string, bool> $attributes
     * @param list<string>        $entities
     */
    public function testCapabilities(Persona $persona, bool $readOnly, array $attributes, bool $rootNodeTypes, array $entities): void
    {
        $user = self::persona($persona);

        $response = self::createClient()->request('GET', '/api/admin/capabilities', [
            'auth_bearer' => self::personaApiToken($persona, $readOnly)['secret'],
        ]);

        self::assertResponseIsSuccessful();
        $capabilities = $response->toArray();
        self::assertSame(['@context', '@id', '@type', 'apiVersion', 'extensions', 'roles', 'node', 'attributes', 'creatable'], array_keys($capabilities));
        self::assertNull($capabilities['node']);
        self::assertSame(RoadizApiBundle::API_VERSION, $capabilities['apiVersion']);
        self::assertSame([], $capabilities['extensions']);
        self::assertSame($attributes, $capabilities['attributes']);
        $visible = array_map(fn (NodeType $nodeType) => $nodeType->getName(), self::getContainer()->get(DecoratedNodeTypes::class)->allVisible());
        sort($visible);
        self::assertNotContains('BasicBlock', $visible);
        self::assertSame(['nodeTypes' => $rootNodeTypes ? $visible : [], 'entities' => $entities], $capabilities['creatable']);
        self::assertEqualsCanonicalizing(
            self::getContainer()->get('security.role_hierarchy')->getReachableRoleNames($user->getRoles()),
            $capabilities['roles'],
        );
    }

    /**
     * Under a node: the node-types proposed for its children (`children` field of Page), with
     * CREATE on the node; no entity.
     */
    public function testNodeCapabilitiesListProposedChildTypes(): void
    {
        $nodeId = self::getContainer()->get('doctrine')->getConnection()
            ->fetchOne('SELECT id FROM nodes WHERE node_name = ?', [PersonaStory::CHROOT_NODE_NAME]);
        $creatable = fn (Persona $persona, bool $readOnly = false) => self::createClient()->request('GET', '/api/admin/capabilities?node='.$nodeId, [
            'auth_bearer' => self::personaApiToken($persona, $readOnly)['secret'],
        ])->toArray()['creatable'];

        $blocks = ['nodeTypes' => ['AliasBlock', 'ArticleFeedBlock', 'BasicBlock', 'GroupBlock'], 'entities' => []];
        self::assertSame($blocks, $creatable(Persona::EDITOR));
        self::assertSame($blocks, $creatable(Persona::EDITOR_CHROOTED));
        self::assertSame(['nodeTypes' => [], 'entities' => []], $creatable(Persona::EDITOR, true));
    }

    /**
     * Under a node whose node-type has allowedChildren: only the proposed node-types it allows.
     */
    public function testNodeCapabilitiesFollowAllowedChildren(): void
    {
        $menuId = self::getContainer()->get('doctrine')->getConnection()
            ->fetchOne("SELECT id FROM nodes WHERE nodetype_name = 'Menu' ORDER BY id LIMIT 1");
        $creatable = self::createClient()->request('GET', '/api/admin/capabilities?node='.$menuId, [
            'auth_bearer' => self::personaApiToken(Persona::SUPERADMIN)['secret'],
        ])->toArray()['creatable'];

        self::assertSame(['nodeTypes' => ['Menu', 'MenuLink', 'Page'], 'entities' => []], $creatable);
    }

    /**
     * Under a node whose node-type allows none of its proposed node-types: nothing is creatable (not
     * everything), while the tree keeps proposing them as a hint.
     */
    public function testNodeCapabilitiesWithoutAllowedProposal(): void
    {
        $menuId = self::getContainer()->get('doctrine')->getConnection()
            ->fetchOne("SELECT id FROM nodes WHERE nodetype_name = 'Menu' ORDER BY id LIMIT 1");
        $client = self::createClient();
        $client->disableReboot();
        $secret = self::personaApiToken(Persona::SUPERADMIN)['secret'];
        // Not reset between requests, unlike DecoratedNodeTypes cloned from it.
        self::getContainer()->get(NodeTypes::class)->get('Menu')?->setAllowedChildren(['Neutral']);

        $creatable = $client->request('GET', '/api/admin/capabilities?node='.$menuId, ['auth_bearer' => $secret])->toArray()['creatable'];
        self::assertSame(['nodeTypes' => [], 'entities' => []], $creatable);
        $tree = $client->request('GET', '/api/admin/nodes/'.$menuId.'/tree', ['auth_bearer' => $secret])->toArray();
        self::assertSame(['Menu', 'MenuLink', 'Page', 'ArticleContainer', 'Fields'], $tree['proposedChildTypes']);
    }
}
