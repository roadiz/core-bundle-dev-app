<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\ApiBundle\Tests\Admin\Extension\AdminExtensionKernel;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Setting;
use RZ\Roadiz\CoreBundle\Entity\SettingGroup;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use Zenstruck\Foundry\Test\Factories;

/**
 * `GET /api/admin/context`: identity, features and URL rules of the website, and the menu entries of Rozier and of a
 * third-party provider (AdminExtensionKernel), filtered by the roles of the token.
 */
final class ContextTest extends ApiTestCase
{
    use PersonaClientTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    private const array EDITOR_MENU = [
        'test_tags' => [],
        'test_settings' => [],
        'dashboard' => [],
        'nodes' => ['all_nodes', 'draft_nodes', 'pending_nodes', 'archived_nodes', 'deleted_nodes', 'shadow_nodes', 'search_nodes'],
        'manage_documents' => ['all_documents', 'private_documents', 'unused_documents', 'duplicated_documents'],
        'manage_tags' => [],
    ];

    /** @var list<Setting|SettingGroup> entities created by the test */
    private array $created = [];

    #[\Override]
    protected static function getKernelClass(): string
    {
        return AdminExtensionKernel::class;
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        foreach ($this->created as $entity) {
            // Each request may reboot the kernel, hence change the entity manager.
            $entity = $em->find($entity::class, $entity->getId());
            if (null !== $entity) {
                $em->remove($entity);
            }
        }
        $em->flush();
        $this->setEditorLocale(null);

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{Persona, bool, array<string, list<string>>}>
     */
    public static function menuProvider(): iterable
    {
        yield 'backend_minimal' => [Persona::BACKEND_MINIMAL, true, ['test_settings' => [], 'dashboard' => []]];
        yield 'user_manager' => [Persona::USER_MANAGER, true, ['test_settings' => [], 'dashboard' => [], 'user_system' => ['manage_users', 'manage_groups']]];
        yield 'editor' => [Persona::EDITOR, true, self::EDITOR_MENU];
        yield 'editor_chrooted' => [Persona::EDITOR_CHROOTED, true, self::EDITOR_MENU];
        yield 'superadmin without administration' => [Persona::SUPERADMIN, false, [
            ...self::EDITOR_MENU,
            'construction' => ['manage_attributes', 'manage_redirections'],
            'manage_customForms' => [],
        ]];
    }

    /**
     * @dataProvider menuProvider
     *
     * @param array<string, list<string>> $expected
     */
    public function testMenuIsFilteredByRole(Persona $persona, bool $administration, array $expected): void
    {
        self::assertSame($expected, array_map(
            fn (array $entry) => array_column($entry['children'], 'key'),
            array_column($this->context($persona, $administration)['menu'], null, 'key'),
        ));
    }

    public function testSuperadminMenu(): void
    {
        $group = (new SettingGroup())->setName('Context group')->setInMenu(true);
        $this->create($group);
        $menu = array_column($this->context(Persona::SUPERADMIN)['menu'], null, 'key');

        self::assertSame(
            ['test_tags', 'articles', 'test_settings', 'test_section', 'dashboard', 'nodes', 'manage_documents', 'manage_tags', 'construction', 'user_system', 'manage_customForms', 'settings'],
            array_keys($menu),
        );
        // The third-party entry replaces the one of Rozier.
        self::assertSame(['key' => 'articles', 'label' => 'Restricted articles', 'listing' => null, 'filters' => [], 'link' => null, 'children' => []], $menu['articles']);
        self::assertSame([Setting::class, ['search' => 'a']], [$menu['test_settings']['listing'], $menu['test_settings']['filters']]);
        self::assertNull($menu['test_section']['children'][0]['listing']);

        // The dynamic entry is replaced by the setting groups shown in the menu.
        $settings = array_column($menu['settings']['children'], null, 'key');
        self::assertArrayNotHasKey('setting_groups_dynamic', $settings);
        self::assertSame([Setting::class, ['group' => (string) $group->getId()]], [
            $settings['setting_group_'.$group->getId()]['listing'],
            $settings['setting_group_'.$group->getId()]['filters'],
        ]);
    }

    public function testEntriesNameTheirListing(): void
    {
        $menu = array_column($this->context(Persona::EDITOR)['menu'], null, 'key');

        self::assertSame(
            ['key' => 'test_tags', 'label' => 'Tags', 'listing' => Tag::class, 'filters' => ['search' => 'a'], 'link' => 'https://events.test/', 'children' => []],
            $menu['test_tags'],
        );
        // An unreadable listing is not named.
        self::assertSame([null, []], [$menu['test_settings']['listing'], $menu['test_settings']['filters']]);
        self::assertSame([null, null], [$menu['nodes']['listing'], $menu['nodes']['link']]);
        $draft = $menu['nodes']['children'][1];
        self::assertSame([Node::class, ['status' => ['draft']]], [$draft['listing'], $draft['filters']]);
        self::assertStringStartsWith('/rz-admin/', $draft['link']);
        $unused = $menu['manage_documents']['children'][2];
        self::assertSame([Document::class, ['orphan' => 'true']], [$unused['listing'], $unused['filters']]);
    }

    /**
     * Each listing named by the menu exists, and accepts the filters of the entry.
     */
    public function testListingsAcceptTheFiltersOfTheMenu(): void
    {
        $secret = self::personaApiToken(Persona::SUPERADMIN)['secret'];
        $client = self::createClient([], ['auth_bearer' => $secret]);
        $listings = $client->request('GET', '/api/admin/listings?itemsPerPage=100')->toArray()['hydra:member'];
        $paths = array_column($listings, 'collectionPath', 'key');
        $menu = $client->request('GET', '/api/admin/context')->toArray()['menu'];
        $checked = 0;
        foreach (array_merge($menu, ...array_column($menu, 'children')) as $entry) {
            if (null === $entry['listing']) {
                continue;
            }
            self::assertArrayHasKey($entry['listing'], $paths, $entry['key']);
            $client->request('GET', $paths[$entry['listing']].'?'.http_build_query($entry['filters']));
            self::assertResponseIsSuccessful($entry['key']);
            ++$checked;
        }
        self::assertGreaterThan(20, $checked);
    }

    public function testLabelsAreInTheLanguageOfTheUser(): void
    {
        $label = fn () => array_column($this->context(Persona::EDITOR)['menu'], 'label', 'key')['dashboard'];
        self::assertSame('Dashboard', $label());

        $this->setEditorLocale('fr');
        self::assertSame('Tableau de bord', $label());
    }

    public function testSiteIdentityFeaturesAndUrls(): void
    {
        self::assertSame(['name' => null, 'mainColor' => null], $this->context(Persona::BACKEND_MINIMAL)['site']);

        $this->create((new Setting())->setName('site_name')->setValue('Context site'));
        $this->create((new Setting())->setName('main_color')->setValue('#ff0000'));
        $context = $this->context(Persona::BACKEND_MINIMAL);

        self::assertSame(['name' => 'Context site', 'mainColor' => '#ff0000'], $context['site']);
        self::assertSame(['rozier' => true, 'solr' => true, 'twoFactor' => true, 'users' => true], $context['features']);
        self::assertSame(['forceLocale' => false, 'forceLocaleWithUrlAliases' => false], $context['urls']);
        // Nothing else: a new key is a decision, every back-office user reads it.
        self::assertSame(['site', 'features', 'urls', 'menu'], array_values(array_filter(array_keys($context), fn (string $key) => !str_starts_with($key, '@'))));
    }

    public function testUnsafeColorIsLeftOut(): void
    {
        $this->create((new Setting())->setName('main_color')->setValue('red;} body {display: none'));

        self::assertNull($this->context(Persona::BACKEND_MINIMAL)['site']['mainColor']);
    }

    /**
     * @return array<string, mixed>
     */
    private function context(Persona $persona, bool $administration = true): array
    {
        $secret = self::personaApiToken($persona, administration: $administration)['secret'];
        $response = self::createClient()->request('GET', '/api/admin/context', ['auth_bearer' => $secret]);
        self::assertResponseIsSuccessful();

        // Same JSON type with or without filters
        self::assertStringNotContainsString('"filters":[]', $response->getContent());
        self::assertStringContainsString('"filters":{}', $response->getContent());

        return $response->toArray();
    }

    private function create(Setting|SettingGroup $entity): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($entity);
        $em->flush();
        $this->created[] = $entity;
    }

    private function setEditorLocale(?string $locale): void
    {
        self::getContainer()->get(EntityManagerInterface::class)->getConnection()
            ->update('users', ['locale' => $locale], ['username' => Persona::EDITOR->username()]);
    }
}
