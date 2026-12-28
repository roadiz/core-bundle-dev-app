<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Admin\Metadata;

use ApiPlatform\Metadata\Extractor\ResourceExtractorInterface;
use ApiPlatform\Metadata\Get;
use PHPUnit\Framework\TestCase;
use RZ\Roadiz\ApiBundle\Admin\Metadata\AdminBehaviorResourceExtractor;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminEntityTranslations;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminLog;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminPreviewUrl;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminUsage;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminUsageCounts;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminVersion;
use RZ\Roadiz\ApiBundle\Admin\State\AdminTranslationsProcessor;
use RZ\Roadiz\ApiBundle\Admin\State\AdminUsageCountsProvider;
use RZ\Roadiz\ApiBundle\Admin\State\AdminVersionRevertProcessor;
use RZ\Roadiz\ApiBundle\Admin\State\PreviewUrlProvider;
use RZ\Roadiz\ApiBundle\Admin\Version\AdminVersionReverterInterface;
use RZ\Roadiz\ApiBundle\Tests\Behavior\Fixtures\Entity\BehaviorThing;
use RZ\Roadiz\ApiBundle\Tests\Behavior\Fixtures\Resource\AdminBehaviorThing;
use RZ\Roadiz\ApiBundle\Tests\Security\Fixtures\Resource\ValidResource;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Security\Actor;

final class AdminBehaviorResourceExtractorTest extends TestCase
{
    /**
     * Every locale Roadiz offers (Translation::$availableLocales) matches the {locale} requirement.
     */
    public function testLocaleRequirementAcceptsAvailableLocales(): void
    {
        foreach (['fr', 'fr_CA', 'zh_Hans', 'zh_Hant_TW', 'sr_Latn', 'az_Latn_AZ', 'es_419'] as $locale) {
            self::assertMatchesRegularExpression('#^'.AdminBehaviorResourceExtractor::LOCALE_REQUIREMENT.'$#', $locale);
        }
        self::assertDoesNotMatchRegularExpression('#^'.AdminBehaviorResourceExtractor::LOCALE_REQUIREMENT.'$#', '../fr');
    }

    public function testBehavioursAreExpanded(): void
    {
        $resources = $this->extract([
            'usage' => ['security' => 'custom', 'operations' => ['get' => ['security' => "is_granted('X', object.getEntity())", 'extraProperties' => ['foo' => true]], 'counts' => ['security' => "is_granted('Y')"]]],
            'logs' => null,
            'versions' => [[], ['uri' => '/admin/sub_categories/{id}', 'class' => \stdClass::class, 'name' => 'admin_sub']],
            'translations' => [],
        ]);

        $item = $resources[AdminBehaviorThing::class][0]['operations'][0];
        self::assertSame(['kept' => true], $item['extraProperties'], 'The declaration is removed.');
        // Appended to the existing target node.
        self::assertSame('AdminUsage', $resources[AdminUsage::class][0]['shortName']);
        $usage = $resources[AdminUsage::class][0]['operations'][1];
        self::assertSame('admin_behavior_thing_usage_get', $usage['name']);
        self::assertSame('/admin/behavior_things/{id}/usage', $usage['uriTemplate']);
        self::assertSame("is_granted('X', object.getEntity())", $usage['security']);
        self::assertSame(['roadiz_api.admin' => true, 'roadiz_api.usage' => ['class' => BehaviorThing::class, 'security' => 'custom'], 'roadiz_api.costly' => true, 'foo' => true], $usage['extraProperties']);

        // Usage counts on the collection URI, with the same subject.
        $counts = $resources[AdminUsageCounts::class][0]['operations'][0];
        self::assertSame(['admin_behavior_thing_usage_counts_get', '/admin/behavior_things/usage_counts', "is_granted('Y')", AdminUsageCountsProvider::class], [$counts['name'], $counts['uriTemplate'], $counts['security'], $counts['provider']]);
        self::assertSame(['roadiz_api.admin' => true, 'roadiz_api.usage' => ['class' => BehaviorThing::class, 'security' => 'custom'], 'roadiz_api.costly' => true], $counts['extraProperties']);

        self::assertSame(['admin_behavior_thing_logs_get_collection'], array_column($resources[AdminLog::class][0]['operations'], 'name'));
        self::assertSame([
            'admin_behavior_thing_versions_get_collection' => '/admin/behavior_things/{id}/versions',
            'admin_behavior_thing_version_get' => '/admin/behavior_things/{id}/versions/{version}',
            'admin_sub_versions_get_collection' => '/admin/sub_categories/{id}/versions',
            'admin_sub_version_get' => '/admin/sub_categories/{id}/versions/{version}',
        ], array_column($resources[AdminVersion::class][0]['operations'], 'uriTemplate', 'name'));
        self::assertSame(\stdClass::class, $resources[AdminVersion::class][0]['operations'][2]['extraProperties']['roadiz_api.versions']['class']);

        // Missing target resource: created.
        self::assertSame('AdminEntityTranslations', $resources[AdminEntityTranslations::class][0]['shortName']);
        self::assertSame(['admin_behavior_thing_translations_get'], array_column($resources[AdminEntityTranslations::class][0]['operations'], 'name'));
        // Writes on the declaring node, answering its item.
        [, $patch, $delete] = $resources[AdminBehaviorThing::class][0]['operations'];
        self::assertSame(['admin_behavior_thing_translation_patch', '/admin/behavior_things/{id}/translations/{locale}'], [$patch['name'], $patch['uriTemplate']]);
        self::assertSame(['groups' => ['thing'], 'item_uri_template' => 'admin_behavior_things_get'], $patch['normalizationContext']);
        self::assertSame(['class' => BehaviorThing::class, 'item' => 'admin_behavior_things_get'], $patch['extraProperties']['roadiz_api.translations']);
        self::assertSame(AdminTranslationsProcessor::class, $delete['processor']);
        self::assertTrue($delete['extraProperties']['roadiz_api.dry_run']);
    }

    /**
     * A read voting the declared attribute on the entity: no batch (writes only) nor dry run.
     */
    public function testPreviewUrl(): void
    {
        $operation = $this->extract(['preview_url' => ['attribute' => 'EDIT', 'route' => 'thing_object']])[AdminPreviewUrl::class][0]['operations'][0];

        self::assertSame(
            [Get::class, 'admin_behavior_thing_preview_url_get', '/admin/behavior_things/{id}/preview-url', "is_granted('EDIT', object.getEntity())", PreviewUrlProvider::class],
            [$operation['class'], $operation['name'], $operation['uriTemplate'], $operation['security'], $operation['provider']],
        );
        self::assertSame(['roadiz_api.admin' => true, 'roadiz_api.preview_url' => ['class' => BehaviorThing::class, 'attribute' => 'EDIT', 'route' => 'thing_object']], $operation['extraProperties']);
    }

    public function testTranslationsWithoutDelete(): void
    {
        $resources = $this->extract(['translations' => ['delete' => false]]);

        [, $patch] = $resources[AdminBehaviorThing::class][0]['operations'];
        self::assertSame(['admin_behavior_things_get', 'admin_behavior_thing_translation_patch'], array_column($resources[AdminBehaviorThing::class][0]['operations'], 'name'));
        self::assertSame(['class' => BehaviorThing::class, 'item' => 'admin_behavior_things_get'], $patch['extraProperties']['roadiz_api.translations']);
    }

    /**
     * Only the subjects a reverter supports get `revert`, with the edit vote by default.
     */
    public function testRevertOnlyForSupportedSubjects(): void
    {
        $reverter = new class implements AdminVersionReverterInterface {
            #[\Override]
            public function supports(string $class): bool
            {
                return BehaviorThing::class === $class;
            }

            #[\Override]
            public function check(Actor $actor, object $subject, int $version): CheckResult
            {
                return new CheckResult();
            }

            #[\Override]
            public function revert(Actor $actor, object $subject, int $version): void
            {
            }
        };
        $declaration = ['versions' => [
            ['operations' => ['revert' => ['security' => "is_granted('EDIT_CONTENT', object.getEntity())"]]],
            ['uri' => '/admin/sub_categories/{id}', 'class' => \stdClass::class],
        ]];

        $operations = $this->extract($declaration, reverters: [$reverter])[AdminVersion::class][0]['operations'];
        self::assertSame(['admin_behavior_thing_versions_get_collection', 'admin_behavior_thing_version_get', 'admin_behavior_thing_version_revert', 'admin_sub_category_versions_get_collection', 'admin_sub_category_version_get'], array_column($operations, 'name'));
        $revert = $operations[2];
        self::assertSame(['/admin/behavior_things/{id}/versions/{version}/revert', "is_granted('EDIT_CONTENT', object.getEntity())", AdminVersionRevertProcessor::class], [$revert['uriTemplate'], $revert['security'], $revert['processor']]);
        self::assertSame(['roadiz_api.admin' => true, 'roadiz_api.versions' => ['class' => BehaviorThing::class], 'roadiz_api.dry_run' => true], $revert['extraProperties']);

        self::assertNotContains('admin_behavior_thing_version_revert', array_column($this->extract(['versions' => null])[AdminVersion::class][0]['operations'], 'name'), 'No reverter, no revert.');
    }

    public function testNoUsageCountsUnderAnotherUriVariable(): void
    {
        $resources = $this->extract(['usage' => ['uri' => '/admin/events/{event}/dates/{id}']]);

        self::assertSame(['/admin/events/{event}/dates/{id}/usage'], array_column(\array_slice($resources[AdminUsage::class][0]['operations'], 1), 'uriTemplate'));
        self::assertArrayNotHasKey(AdminUsageCounts::class, $resources);
    }

    public function testCategoryNamesAreSingular(): void
    {
        $resources = $this->extract(['logs' => ['uri' => '/admin/events_api/categories/{id}']]);

        self::assertSame('admin_category_logs_get_collection', $resources[AdminLog::class][0]['operations'][0]['name']);
    }

    /**
     * @return iterable<string, array{0: array<mixed>, 1: string, 2?: class-string}>
     */
    public static function invalidDeclarations(): iterable
    {
        yield 'unknown behaviour' => [['history' => null], 'unknown behaviour "history"'];
        yield 'unknown generated operation' => [['logs' => ['operations' => ['get' => []]]], 'logs.operations maps a generated operation (get_collection)'];
        yield 'override not allowed' => [['logs' => ['operations' => ['get_collection' => ['provider' => 'X']]]], 'only overrides security, description, extraProperties'];
        yield 'translations of another uri' => [['translations' => ['uri' => '/admin/others/{id}']], 'only an item Get declares them'];
        yield 'translations delete not a boolean' => [['translations' => ['delete' => 'no']], '`delete` is a boolean'];
        yield 'override of a translation delete not generated' => [['translations' => ['delete' => false, 'operations' => ['delete' => []]]], 'translations.operations maps a generated operation (get, patch)'];
        yield 'preview URL without vote' => [['preview_url' => null], '`attribute` is the vote on the entity'];
        yield 'preview URL for a role' => [['preview_url' => ['attribute' => 'ROLE_ACCESS_EVENTS']], '`attribute` is the vote on the entity'];
        yield 'preview URL for any user' => [['preview_url' => ['attribute' => 'IS_AUTHENTICATED_FULLY']], '`attribute` is the vote on the entity'];
        yield 'preview URL with an expression' => [['preview_url' => ['attribute' => "EDIT', object) or is_granted('READ"]], '`attribute` is the vote on the entity'];
        yield 'preview URL route not a name' => [['preview_url' => ['attribute' => 'EDIT', 'route' => false]], '`route` is a route name'];
        yield 'uri without id' => [['logs' => ['uri' => '/admin/things']], 'must be /admin/…/{resource}/{id}'];
        yield 'no subject class' => [['logs' => null], 'needs its subject `class`', ValidResource::class];
    }

    /**
     * @param array<mixed>      $declaration
     * @param class-string|null $resourceClass
     *
     * @dataProvider invalidDeclarations
     */
    public function testInvalidDeclarationsAreRejected(array $declaration, string $message, ?string $resourceClass = null): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage($message);

        $this->extract($declaration, $resourceClass ?? AdminBehaviorThing::class);
    }

    /**
     * @param array<mixed>                        $declaration
     * @param list<AdminVersionReverterInterface> $reverters
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function extract(array $declaration, string $resourceClass = AdminBehaviorThing::class, array $reverters = []): array
    {
        $inner = new class([$resourceClass => [['shortName' => 'Thing', 'operations' => [['class' => Get::class, 'name' => 'admin_behavior_things_get', 'uriTemplate' => '/admin/behavior_things/{id}{._format}', 'normalizationContext' => ['groups' => ['thing']], 'extraProperties' => [AdminBehaviorResourceExtractor::EXTRA_PROPERTY => $declaration, 'kept' => true]]]]], AdminUsage::class => [['shortName' => 'AdminUsage', 'operations' => [['class' => Get::class, 'name' => 'hand_written']]]], AdminLog::class => [['shortName' => 'AdminLog', 'operations' => []]], AdminVersion::class => [['shortName' => 'AdminVersion', 'operations' => []]]]) implements ResourceExtractorInterface {
            /**
             * @param array<string, mixed> $resources
             */
            public function __construct(private readonly array $resources)
            {
            }

            #[\Override]
            public function getResources(): array
            {
                return $this->resources;
            }
        };

        return new AdminBehaviorResourceExtractor($inner, $reverters)->getResources();
    }
}
