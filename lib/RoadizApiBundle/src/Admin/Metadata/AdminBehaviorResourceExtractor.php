<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Metadata;

use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Extractor\ResourceExtractorInterface;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminEntityTranslations;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminLog;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminPreviewUrl;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminUsage;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminUsageCounts;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminVersion;
use RZ\Roadiz\ApiBundle\Admin\State\AdminLogProvider;
use RZ\Roadiz\ApiBundle\Admin\State\AdminTranslationsProcessor;
use RZ\Roadiz\ApiBundle\Admin\State\AdminTranslationsProvider;
use RZ\Roadiz\ApiBundle\Admin\State\AdminUsageCountsProvider;
use RZ\Roadiz\ApiBundle\Admin\State\AdminUsageProvider;
use RZ\Roadiz\ApiBundle\Admin\State\AdminVersionProvider;
use RZ\Roadiz\ApiBundle\Admin\State\AdminVersionRevertProcessor;
use RZ\Roadiz\ApiBundle\Admin\State\PreviewUrlProvider;
use RZ\Roadiz\ApiBundle\Admin\Version\AdminVersionReverterInterface;
use RZ\Roadiz\ApiBundle\Security\AdminRateLimitListener;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\String\Inflector\EnglishInflector;

/**
 * Behaviours of an admin entity, declared on its item operation in YAML resource files and expanded into
 * operations before API Platform builds the metadata, as if they were written by hand: they get every admin
 * convention and guard (AdminConventionsResourceMetadataCollectionFactory) and the audit rules hold by construction.
 *
 * ```yaml
 * admin_events_get:
 *     class: ApiPlatform\Metadata\Get
 *     uriTemplate: /admin/events/{id}
 *     extraProperties:
 *         roadiz_api.behaviors:
 *             usage: ~
 *             logs: ~
 *             versions: ~
 *             translations: ~
 *             preview_url: { attribute: EDIT }
 * ```
 *
 * Each behaviour takes the options of its provider extra property (`class`, `security`, `logs_security`…, see
 * AdminUsageProvider, AdminLogProvider, AdminVersionProvider, AdminTranslationsProvider, PreviewUrlProvider), `class` defaulting to the
 * return type of the resource getEntity(), and:
 *
 * - `uri`: the item URI the operations are appended to (default: the declaring operation's, ending with `/{id}`),
 *   e.g. the versions of a sub-entity without item (`/admin/node_sources/{id}`);
 * - `name`: the operation name prefix (default: `admin_` and the singular last URI segment, `admin_node_source`);
 * - `operations`: `security`, `description` or `extraProperties` (merged) by generated operation key.
 *
 * A list of option maps declares several subjects of one behaviour. Generated operations (name, path, resource):
 *
 * - usage, `get`: `<name>_usage_get`, `GET {uri}/usage`, AdminUsage; `counts`: `<name>_usage_counts_get`,
 *   `GET {collection}/usage_counts?id[]=` (`{uri}` without `/{id}`, when no other URI variable is left), AdminUsageCounts:
 *   a declaring item without `requirements.id` gets ITEM_ID_REQUIREMENT so that its route does not match it; both are
 *   costly reads (AdminRateLimitListener::COSTLY);
 * - logs, `get_collection`: `<name>_logs_get_collection`, `GET {uri}/logs`, AdminLog;
 * - versions, `get_collection`: `<name>_versions_get_collection`, `GET {uri}/versions`, and `get`:
 *   `<name>_version_get`, `GET {uri}/versions/{version}`, AdminVersion; `revert`, only when an
 *   AdminVersionReverterInterface supports the subject class: `<name>_version_revert`,
 *   `POST {uri}/versions/{version}/revert`, `security` defaulting to `is_granted('EDIT', object.getEntity())`;
 * - translations (on the declaring item only), `get`: `<name>_translations_get`, `GET {uri}/translations`,
 *   AdminEntityTranslations; `patch`: `<name>_translation_patch` and `delete`: `<name>_translation_delete`,
 *   `{uri}/translations/{locale}`, on the declaring resource (the PATCH answers its item); `delete: false` generates
 *   no DELETE (translations removed with their entity only);
 * - preview_url, `get`: `<name>_preview_url_get`, `GET {uri}/preview-url`, AdminPreviewUrl. `attribute` is mandatory: the
 *   vote on the entity (never a role) allowing to issue its preview JWT, also the operation `security`.
 *
 * The declaration is removed from the declaring operation. A resource of another format (PHP attributes, XML) cannot
 * declare behaviours: AdminConventionsResourceMetadataCollectionFactory rejects it.
 *
 * @internal
 */
final readonly class AdminBehaviorResourceExtractor implements ResourceExtractorInterface
{
    public const string EXTRA_PROPERTY = 'roadiz_api.behaviors';
    public const string ITEM_ID_REQUIREMENT = '(?!usage_counts\\b)[^/]+';
    public const string LOCALE_REQUIREMENT = '[a-z]{2,3}(_[A-Za-z0-9]{2,4}){0,2}';
    private const array OPTIONS = ['uri', 'name', 'operations'];
    private const array OVERRIDES = ['security', 'description', 'extraProperties'];

    /**
     * @param iterable<AdminVersionReverterInterface> $versionReverters
     */
    public function __construct(
        private ResourceExtractorInterface $decorated,
        #[AutowireIterator(AdminVersionReverterInterface::class)]
        private iterable $versionReverters = [],
    ) {
    }

    #[\Override]
    public function getResources(): array
    {
        $resources = $this->decorated->getResources();
        // Generated operations by target class, then by resource node ('' for the first node of another class).
        $generated = [];
        foreach ($resources as $class => $nodes) {
            foreach ($nodes as $index => $node) {
                foreach ($node['operations'] ?? [] as $key => $operation) {
                    if (!\array_key_exists(self::EXTRA_PROPERTY, $operation['extraProperties'] ?? [])) {
                        continue;
                    }
                    $declaration = $operation['extraProperties'][self::EXTRA_PROPERTY];
                    unset($resources[$class][$index]['operations'][$key]['extraProperties'][self::EXTRA_PROPERTY]);
                    // The item route must not capture the generated `{collection}/usage_counts`.
                    if (\is_array($declaration) && \array_key_exists('usage', $declaration) && !isset($operation['requirements']['id'])) {
                        $resources[$class][$index]['operations'][$key]['requirements'] = [...$operation['requirements'] ?? [], 'id' => self::ITEM_ID_REQUIREMENT];
                    }
                    foreach ($this->expand($class, $operation, $declaration) as [$target, $generatedOperation]) {
                        $generated[$target ?? $class][null === $target ? $index : ''][] = $generatedOperation;
                    }
                }
            }
        }

        foreach ($generated as $target => $byNode) {
            foreach ($byNode as $index => $operations) {
                if ('' === $index) {
                    $index = array_key_first($resources[$target] ?? []);
                    if (null === $index) {
                        $index = 0;
                        $resources[$target][0] = [
                            'shortName' => basename(str_replace('\\', '/', (string) $target)),
                            'extraProperties' => ['roadiz_api.admin' => true],
                        ];
                    }
                }
                $resources[$target][$index]['operations'] = [...$resources[$target][$index]['operations'] ?? [], ...$operations];
            }
        }

        return $resources;
    }

    /**
     * @param array<string, mixed> $item the declaring operation, as extracted
     *
     * @return iterable<array{class-string|null, array<string, mixed>}> target class (null: the declaring node) and operation
     */
    private function expand(string $resourceClass, array $item, mixed $declaration): iterable
    {
        $context = \sprintf('Operation "%s" of "%s": extraProperties.%s', \is_string($item['name'] ?? null) ? $item['name'] : '?', $resourceClass, self::EXTRA_PROPERTY);
        if (!\is_array($declaration)) {
            throw new \LogicException($context.' maps each behaviour to its options.');
        }
        $itemUri = preg_replace('#\{\._format\}$#', '', \is_string($item['uriTemplate'] ?? null) ? $item['uriTemplate'] : '') ?? '';

        foreach ($declaration as $behavior => $entries) {
            $entries ??= [];
            if (!\is_array($entries)) {
                throw new \LogicException(\sprintf('%s.%s takes an options map, a list of them or null.', $context, $behavior));
            }
            foreach ([] !== $entries && array_is_list($entries) ? $entries : [$entries] as $options) {
                $options ??= [];
                if (!\is_array($options)) {
                    throw new \LogicException(\sprintf('%s.%s takes an options map, a list of them or null.', $context, $behavior));
                }
                $uri = $options['uri'] ?? $itemUri;
                if (!\is_string($uri) || 1 !== preg_match('#^/admin/(?:.+/)?([a-z0-9_]+)/\{id\}$#', $uri, $matches)) {
                    throw new \LogicException(\sprintf('%s.%s: the item URI "%s" must be /admin/…/{resource}/{id} (option `uri`).', $context, $behavior, \is_string($uri) ? $uri : '?'));
                }
                $name = $options['name'] ?? self::name($matches[1]);
                $config = [
                    'class' => $options['class'] ?? self::entityClass($resourceClass)
                        ?? throw new \LogicException(\sprintf('%s.%s needs its subject `class`: %s::getEntity() does not return a class.', $context, $behavior, $resourceClass)),
                    ...array_diff_key($options, array_flip(self::OPTIONS)),
                ];
                if (!\is_string($name)) {
                    throw new \LogicException(\sprintf('%s.%s: `name` is a string.', $context, $behavior));
                }

                $operations = $this->operations((string) $behavior, $name, $uri, $config, $item, $uri === $itemUri, $context);
                $overrides = $options['operations'] ?? [];
                if (!\is_array($overrides) || [] !== $unknown = array_diff_key($overrides, $operations)) {
                    throw new \LogicException(\sprintf('%s.%s.operations maps a generated operation (%s) to its overrides%s.', $context, $behavior, implode(', ', array_keys($operations)), isset($unknown) && \is_array($overrides) ? ', not '.implode(', ', array_keys($unknown)) : ''));
                }
                foreach ($operations as $key => [$target, $operation]) {
                    $override = $overrides[$key] ?? [];
                    if (!\is_array($override) || [] !== array_diff_key($override, array_flip(self::OVERRIDES)) || !\is_array($override['extraProperties'] ?? [])) {
                        throw new \LogicException(\sprintf('%s.%s.operations.%s only overrides %s.', $context, $behavior, $key, implode(', ', self::OVERRIDES)));
                    }
                    $operation = [...$operation, ...array_diff_key($override, ['extraProperties' => true])];
                    $operation['extraProperties'] = ['roadiz_api.admin' => true, ...$operation['extraProperties'], ...$override['extraProperties'] ?? []];

                    yield [$target, $operation];
                }
            }
        }
    }

    /**
     * Operations of a behaviour by key, as the YAML extractor returns them, with their target class (null: the
     * declaring resource node).
     *
     * @param array<string, mixed> $config provider extra property
     * @param array<string, mixed> $item   the declaring operation
     *
     * @return array<string, array{class-string|null, array<string, mixed>}>
     */
    private function operations(string $behavior, string $name, string $uri, array $config, array $item, bool $onItem, string $context): array
    {
        $label = str_replace('_', ' ', preg_replace('#^admin_#', '', $name) ?? $name);
        $subject = "is_granted('READ', object.getEntity())";

        return match ($behavior) {
            'usage' => [
                'get' => [AdminUsage::class, [
                    'class' => Get::class,
                    'name' => $name.'_usage_get',
                    'uriTemplate' => $uri.'/usage',
                    'uriVariables' => self::subjectId(AdminUsage::class),
                    'description' => \sprintf('Where the %1$s is used, one group per usage contributor, at most `itemsPerPage` (default 50, 1 to 100) items per group; `?group={key}&page=` pages one group. 404 unless the %1$s is readable.', $label),
                    'security' => $subject,
                    'provider' => AdminUsageProvider::class,
                    'extraProperties' => [AdminUsageProvider::EXTRA_PROPERTY => $config, AdminRateLimitListener::COSTLY => true],
                ]],
                ...$this->usageCountsOperation($name, $uri, $label, $config),
            ],
            'logs' => [
                'get_collection' => [AdminLog::class, [
                    'class' => GetCollection::class,
                    'name' => $name.'_logs_get_collection',
                    'uriTemplate' => $uri.'/logs',
                    'description' => \sprintf('Logs of the %1$s, newest first. 404 unless the %1$s is readable, 403 without ROLE_ACCESS_LOGS.', $label),
                    // Bound to the string `entityId`, not the integer log `id`: a UUID subject id is not cast to an integer.
                    'uriVariables' => ['id' => ['from_class' => AdminLog::class, 'identifiers' => ['entityId']]],
                    'security' => "is_granted('ROLE_BACKEND_USER')",
                    'provider' => AdminLogProvider::class,
                    'extraProperties' => [AdminLogProvider::EXTRA_PROPERTY => $config],
                ]],
            ],
            'versions' => [
                'get_collection' => [AdminVersion::class, [
                    'class' => GetCollection::class,
                    'name' => $name.'_versions_get_collection',
                    'uriTemplate' => $uri.'/versions',
                    'itemUriTemplate' => $uri.'/versions/{version}',
                    'description' => \sprintf('Versions of the %1$s, newest first: number, action, date and username. 404 unless the %1$s is readable, 403 without ROLE_ACCESS_VERSIONS.', $label),
                    'uriVariables' => ['id' => 'id'],
                    'security' => "is_granted('ROLE_BACKEND_USER')",
                    'provider' => AdminVersionProvider::class,
                    'extraProperties' => [AdminVersionProvider::EXTRA_PROPERTY => $config],
                ]],
                'get' => [AdminVersion::class, [
                    'class' => Get::class,
                    'name' => $name.'_version_get',
                    'uriTemplate' => $uri.'/versions/{version}',
                    'description' => 'A version with its values in `data`. 404 for an unknown version.',
                    // Read from the version (`subjectId` for the entity id) to generate item IRIs.
                    'uriVariables' => [
                        'id' => ['from_class' => AdminVersion::class, 'identifiers' => ['subjectId']],
                        'version' => 'version',
                    ],
                    'security' => "is_granted('ROLE_BACKEND_USER')",
                    'provider' => AdminVersionProvider::class,
                    'extraProperties' => [AdminVersionProvider::EXTRA_PROPERTY => $config],
                ]],
                ...$this->revertOperation($name, $uri, $label, $config),
            ],
            'translations' => $onItem && Get::class === ($item['class'] ?? null) && \is_string($item['name'] ?? null)
                ? $this->translationOperations($name, $uri, $label, [...$config, 'item' => $item['name']], $item, $context)
                : throw new \LogicException($context.'.translations: only an item Get declares them, on its own URI (its PATCH answers the item).'),
            'preview_url' => $this->previewUrlOperation($name, $uri, $label, $config, $context),
            default => throw new \LogicException(\sprintf('%s: unknown behaviour "%s" (usage, logs, versions, translations, preview_url).', $context, $behavior)),
        };
    }

    /**
     * `GET {collection}/usage_counts`, none when the collection URI keeps a URI variable (the provider reads `id[]` only).
     *
     * @param array<string, mixed> $config
     *
     * @return array<string, array{class-string|null, array<string, mixed>}>
     */
    private function usageCountsOperation(string $name, string $uri, string $label, array $config): array
    {
        $collectionUri = substr($uri, 0, -\strlen('/{id}'));
        if (str_contains($collectionUri, '{')) {
            return [];
        }

        return [
            'counts' => [AdminUsageCounts::class, [
                'class' => Get::class,
                'name' => $name.'_usage_counts_get',
                'uriTemplate' => $collectionUri.'/usage_counts',
                'description' => \sprintf(
                    'Usage group totals (as `%s/usage`) of the %s ids `id[]` (at most %d), by id; those not readable as their usage are left out. 400 without `id` or with more ids.',
                    $uri,
                    $label,
                    AdminUsageCountsProvider::MAX_IDS
                ),
                'security' => "is_granted('ROLE_BACKEND_USER')",
                'provider' => AdminUsageCountsProvider::class,
                // An empty `groups` stays an object.
                'normalizationContext' => ['preserve_empty_objects' => true],
                'extraProperties' => [AdminUsageProvider::EXTRA_PROPERTY => $config, AdminRateLimitListener::COSTLY => true],
            ]],
        ];
    }

    /**
     * `POST {uri}/versions/{version}/revert`, none when no reverter supports the subject class.
     *
     * @param array<string, mixed> $config
     *
     * @return array<string, array{class-string|null, array<string, mixed>}>
     */
    private function revertOperation(string $name, string $uri, string $label, array $config): array
    {
        $class = $config['class'] ?? null;
        if (!\is_string($class) || !(class_exists($class) || interface_exists($class))) {
            return [];
        }
        $supported = false;
        foreach ($this->versionReverters as $reverter) {
            $supported = $supported || $reverter->supports($class);
        }
        if (!$supported) {
            return [];
        }

        return [
            'revert' => [AdminVersion::class, [
                'class' => Post::class,
                'name' => $name.'_version_revert',
                'uriTemplate' => $uri.'/versions/{version}/revert',
                'description' => \sprintf(
                    'Restores the values of the version as a new version of the %1$s, voted and validated as an edit; values that cannot be restored any more (e.g. a field removed since) are skipped with a warning. 200 with the applied `changes` and `warnings`; `dryRun=1` checks only. 404 unless the %1$s is readable or for an unknown version, 403 without ROLE_ACCESS_VERSIONS or the edit right.',
                    $label
                ),
                'uriVariables' => [
                    'id' => ['from_class' => AdminVersion::class, 'identifiers' => ['subjectId']],
                    'version' => 'version',
                ],
                'status' => 200,
                'throwOnNotFound' => true,
                'security' => "is_granted('EDIT', object.getEntity())",
                'provider' => AdminVersionProvider::class,
                'processor' => AdminVersionRevertProcessor::class,
                'input' => false,
                'extraProperties' => [AdminVersionProvider::EXTRA_PROPERTY => $config, 'roadiz_api.dry_run' => true],
            ]],
        ];
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $item
     *
     * @return array<string, array{class-string|null, array<string, mixed>}>
     */
    private function translationOperations(string $name, string $uri, string $label, array $config, array $item, string $context): array
    {
        $delete = $config['delete'] ?? true;
        unset($config['delete']);
        if (!\is_bool($delete)) {
            throw new \LogicException($context.'.translations: `delete` is a boolean.');
        }
        $write = [
            'uriTemplate' => $uri.'/translations/{locale}',
            // Declared: API Platform only derives the resource identifiers from the template.
            'uriVariables' => ['id' => 'id', 'locale' => 'locale'],
            'requirements' => ['locale' => self::LOCALE_REQUIREMENT],
            'security' => "is_granted('EDIT', object.getEntity())",
            'provider' => AdminTranslationsProvider::class,
            'processor' => AdminTranslationsProcessor::class,
            'deserialize' => false,
            'validate' => false,
            'extraProperties' => [AdminTranslationsProvider::EXTRA_PROPERTY => $config, 'roadiz_api.dry_run' => true],
        ];

        return [
            'get' => [AdminEntityTranslations::class, [
                'class' => Get::class,
                'name' => $name.'_translations_get',
                'uriTemplate' => $uri.'/translations',
                'uriVariables' => self::subjectId(AdminEntityTranslations::class),
                'description' => \sprintf('Translations of the %1$s, default locale first. 404 unless the %1$s is readable.', $label),
                'security' => "is_granted('READ', object.getEntity())",
                'provider' => AdminTranslationsProvider::class,
                'extraProperties' => [AdminTranslationsProvider::EXTRA_PROPERTY => $config],
            ]],
            'patch' => [null, [
                ...$write,
                'class' => Patch::class,
                'name' => $name.'_translation_patch',
                'description' => \sprintf(
                    'Creates (201) or updates (200) the translation of the %1$s in `{locale}`, in `application/merge-patch+json`: an absent property is unchanged. 404 for a locale unknown to the site, 422 for a disabled one or invalid values. Answers the %1$s item; `dryRun=1` checks only.',
                    $label
                ),
                // The answer is the item, with its IRI and serialization.
                'normalizationContext' => [...\is_array($item['normalizationContext'] ?? null) ? $item['normalizationContext'] : [], 'item_uri_template' => $item['name']],
            ]],
            ...$delete ? ['delete' => [null, [
                ...$write,
                'class' => Delete::class,
                'name' => $name.'_translation_delete',
                'description' => \sprintf('Deletes the translation of the %s in `{locale}` (204), a disabled locale included. 422 for the default locale, 404 for an unknown locale or a missing translation; `dryRun=1` checks only.', $label),
            ]]] : [],
        ];
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, array{class-string|null, array<string, mixed>}>
     */
    private function previewUrlOperation(string $name, string $uri, string $label, array $config, string $context): array
    {
        $attribute = $config['attribute'] ?? null;
        if (!PreviewUrlProvider::isEntityVote($attribute)) {
            throw new \LogicException($context.'.preview_url issues a credential: `attribute` is the vote on the entity allowing it (e.g. EDIT), not a role.');
        }
        if (!\is_string($config['route'] ?? '')) {
            throw new \LogicException($context.'.preview_url: `route` is a route name.');
        }

        return [
            'get' => [AdminPreviewUrl::class, [
                'class' => Get::class,
                'name' => $name.'_preview_url_get',
                'uriTemplate' => $uri.'/preview-url',
                'uriVariables' => self::subjectId(AdminPreviewUrl::class),
                'description' => \sprintf(
                    '`{url, expiresAt}`: the URL of the %1$s in preview mode (`_preview=1`), in `?locale=` when given, with a preview JWT (`token`, preview role only) valid until `expiresAt`. Open it, do not store it. 404 unless the %1$s is readable or when it has no URL; 400 for an unknown locale; 403 for a read-only token, a chrooted user, without %2$s or without the preview role.',
                    $label,
                    $attribute
                ),
                'security' => \sprintf("is_granted('%s', object.getEntity())", $attribute),
                'provider' => PreviewUrlProvider::class,
                'extraProperties' => [PreviewUrlProvider::EXTRA_PROPERTY => $config],
            ]],
        ];
    }

    /**
     * `{id}` bound to the string `subjectId` of a resource whose `id` is an integer or a string: a UUID is not cast to an
     * integer.
     *
     * @param class-string $resourceClass
     *
     * @return array<string, array{from_class: class-string, identifiers: list<string>}>
     */
    private static function subjectId(string $resourceClass): array
    {
        return ['id' => ['from_class' => $resourceClass, 'identifiers' => ['subjectId']]];
    }

    /**
     * `document_translations` → `admin_document_translation`.
     */
    private static function name(string $segment): string
    {
        $words = explode('_', $segment);
        $last = array_pop($words);

        return 'admin_'.implode('_', [...$words, (new EnglishInflector())->singularize($last)[0] ?? $last]);
    }

    /**
     * The class returned by the resource getEntity(), null for `object`.
     */
    private static function entityClass(string $resourceClass): ?string
    {
        if (!method_exists($resourceClass, 'getEntity')) {
            return null;
        }
        $type = (new \ReflectionMethod($resourceClass, 'getEntity'))->getReturnType();

        return $type instanceof \ReflectionNamedType && !$type->isBuiltin() ? $type->getName() : null;
    }
}
