<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Security;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\NotExposed;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceNameCollectionFactoryInterface;
use RZ\Roadiz\ApiBundle\Admin\Listing\AdminListingRegistry;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminResourceInterface;
use RZ\Roadiz\ApiBundle\Admin\State\AdminBulkProcessor;
use RZ\Roadiz\ApiBundle\Admin\State\AdminFilteredCollectionProviderInterface;
use RZ\Roadiz\ApiBundle\Admin\State\AdminLogProvider;
use RZ\Roadiz\ApiBundle\Admin\State\AdminUsageProvider;
use RZ\Roadiz\ApiBundle\Admin\State\AdminVersionProvider;
use RZ\Roadiz\ApiBundle\Tests\Security\Fixtures\Resource as Fixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * Security meta-test of the administration surface: walks the API Platform metadata and the
 * router of a kernel with the surface enabled (AdminSurfaceKernel), and applies the rules of
 * the operation types:
 *
 * - an admin operation is all of: a class implementing AdminResourceInterface, the
 *   `roadiz_api.admin: true` extra property, an API Platform route under /api/admin/ (each one
 *   requires the two others; AdminConventionsResourceMetadataCollectionFactory already rejects a
 *   flagged operation lacking one of the others when its metadata is built);
 * - a NotExposed operation (API Platform adds one to a class without item Get) declares an
 *   explicit uriTemplate under /admin/;
 * - item operation (Get, Put, Patch, Delete, `POST /{id}/{verb}`, current actor resources such
 *   as `me`): `security` votes `is_granted('<ATTR>', object.getEntity())`;
 * - creation (Post without URI variables): `securityPostDenormalize` votes on `object`;
 * - collection, or aggregate (a GET without URI variables served by an
 *   AdminFilteredCollectionProviderInterface):
 *   `security` is set (subject-less attribute or role) and the provider implements
 *   AdminFilteredCollectionProviderInterface;
 * - subject-less resource (read only): `security` is set, see $subjectlessOperations;
 * - an object vote never uses a role (RoleVoter ignores the subject), a negation nor a
 *   disjunction;
 * - a usage operation (path ending with `/usage`) is served by AdminUsageProvider, which votes
 *   on the subject and lets contributors filter their items;
 * - a logs operation (path with a URI variable ending with `/logs`) is served by AdminLogProvider and declares its
 *   subject (`roadiz_api.logs.class`), which the provider votes on before reading any log;
 * - a versions operation (path ending with `/versions` or `/versions/{version}`) is served by
 *   AdminVersionProvider and declares its subject (`roadiz_api.versions.class`), which the
 *   provider votes on before reading any version: the version item `security` is then a
 *   subject-less role, as the collections';
 * - a bulk operation (path ending with `/bulk/{action}`) is served by AdminBulkProcessor, which votes every
 *   selected item, sets `security` (subject-less attribute or role, the processor also checks the listing) and
 *   declares the admin listing it selects from (`roadiz_api.listing`), registered in AdminListingRegistry;
 * - a GetCollection operation, logs and versions of an entity (see below) excepted, declares the admin listing it serves
 *   (`roadiz_api.listing: {class, operation}`), registered in AdminListingRegistry, or is listed in
 *   $listingExceptions;
 * - an unsafe operation declares `roadiz_api.safe` or `roadiz_api.dry_run`, or is listed in
 *   $readOnlyRefusedOperations;
 * - a route under /api/admin/ or /api/cli/ is an API Platform operation (its
 *   `_api_resource_class` and `_api_operation_name` defaults match an operation), or is listed
 *   in $routeExceptions.
 *
 * Permanent fixtures (Fixtures/admin_resources/, Fixtures/routes.yaml) prove that each
 * rule detects its defect; they are then excluded from the controlled set.
 */
final class AdminSecurityMetaTest extends KernelTestCase
{
    private const string FIXTURES_NAMESPACE = 'RZ\Roadiz\ApiBundle\Tests\Security\Fixtures\\';
    private const string ADMIN_PATH = '#^/api/admin/#';
    // Also matches /api/admin, /api/admin.json…, which the ^/api/admin/ firewall would not cover.
    private const string SURFACE_PATH = '#^/api/(admin|cli)(?![\w-])#';

    /**
     * Routes under /api/admin/ or /api/cli/ not served by API Platform (e.g. the json_login
     * check path): route name => reason and the test that covers its access control.
     *
     * @var array<string, string>
     */
    private static array $routeExceptions = [
        'roadiz_api_cli_token' => 'json_login check path of the api_cli firewall (PUBLIC_ACCESS on the exact path, '
            .'password + 2FA + login_throttling + UserChecker): tests/Api/Cli/CliTokenTest.php, CliAccessControlTest.php',
        'roadiz_api_cli_token_exchange' => 'browser login code exchange of the api_cli firewall (PUBLIC_ACCESS on the exact '
            .'path, single-use PKCE code, rate limited, ApiTokenIssuer conditions): tests/Api/Cli/CliBrowserAuthorizationTest.php, '
            .'CliAccessControlTest.php',
        'roadiz_api_admin_document_preview' => 'image of a private document for an <img> (PUBLIC_ACCESS on the exact path): '
            .'signed and expiring URL issued only in the resource of a readable document, re-encoded small image: '
            .'tests/Api/Admin/DocumentsTest.php',
    ];

    /**
     * Subject-less resources (node-type schema, translations, subject-less capabilities), and
     * subjects without voter, protected by a role in `security`: operation name => reason.
     *
     * @var array<string, string>
     */
    private static array $subjectlessOperations = [
        'admin_custom_form_usage_get' => 'custom forms have no voter: ROLE_ACCESS_CUSTOMFORMS, as the back-office usage page; '
            .'the provider answers 404 for an unknown custom form (tests/Api/Admin/UsageTest.php)',
        'admin_capabilities_get' => 'subject-less node attributes and creations of the current token: ROLE_BACKEND_USER; '
            .'with ?node=, the provider answers 404 unless NodeVoter::READ is granted on the node (tests/Api/Admin/NodesTest.php)',
        'admin_listing_facets_get' => 'counts of a listing, not an entity: ROLE_BACKEND_USER; the provider answers 404 for an '
            .'unknown listing and 403 unless the listing isGranted() the actor, as its collection, and counts only the items the '
            .'listing lets the actor read (tests/Api/Admin/ListingFacetsTest.php, AdminReadAccessTest.php)',
        'admin_node_types_get_collection' => 'node-type schemas, fields filtered by NodeTypeFieldVoter::VIEW: ROLE_ACCESS_NODES',
        'admin_node_types_get' => 'node-type schema, fields filtered by NodeTypeFieldVoter::VIEW: ROLE_ACCESS_NODES',
        'admin_node_type_parents_get' => 'node-types proposing a node-type, fields filtered by NodeTypeFieldVoter::VIEW: ROLE_ACCESS_NODES',
        'admin_translations_get_collection' => 'site translations, no per-item right: ROLE_BACKEND_USER',
        'admin_translations_get' => 'site translation, no per-item right: ROLE_BACKEND_USER',
    ];

    /**
     * GetCollection operations not served by an admin listing (AdminListingInterface): operation
     * name => reason.
     *
     * @var array<string, string>
     */
    private static array $listingExceptions = [
        'admin_report_rows_get_collection' => 'report items, one AdminReportInterface per key',
        'admin_reports_get_collection' => 'catalogue of the reports, not entities; `counts=true` counts each granted report for the actor (AdminReportInterface::run())',
        'admin_listings_get_collection' => 'catalogue of the listings, not entities',
        'admin_tree_get_collection' => 'node tree, depth-limited, not a filtered listing',
        'admin_node_children_get_collection' => 'node tree, depth-limited, not a filtered listing',
        'admin_folders_tree_get_collection' => 'folder tree, depth-limited, not a filtered listing',
        'admin_tags_tree_get_collection' => 'tag tree, depth-limited, not a filtered listing',
        'admin_node_type_field_candidates_get_collection' => 'values a relation field accepts, not a listing of one entity',
        'admin_me_tokens_get_collection' => 'tokens of the current user only',
        'admin_me_inbox_get_collection' => 'inbox entries of the current user only',
        'admin_node_types_get_collection' => 'node-type schemas, not entities',
        'admin_translations_get_collection' => 'site translations, no per-item right',
        'admin_views_get_collection' => 'saved views of the current user, not entities of a listing',
        'admin_view_items_get_collection' => 'items of the listing of a view, which the provider votes on (ViewVoter::READ, 404) '
            .'before its listing (isGranted(), 403): tests/Api/Admin/ViewsTest.php',
    ];

    /**
     * Unsafe operations without dryRun support, refused to readOnly tokens by the readOnly
     * listener: operation name => reason and the test that proves the refusal.
     *
     * @var array<string, string>
     */
    private static array $readOnlyRefusedOperations = [
        'admin_me_inbox_read' => 'marks an inbox entry as read: tests/Api/Admin/MeInboxTest.php',
        'admin_me_inbox_unread' => 'marks an inbox entry as unread: tests/Api/Admin/MeInboxTest.php',
        'admin_me_inbox_archive' => 'archives an inbox entry: tests/Api/Admin/MeInboxTest.php',
        'admin_me_inbox_read_all' => 'marks every inbox entry as read: tests/Api/Admin/MeInboxTest.php',
        'admin_me_preferences_put' => 'replaces the preferences as a whole, nothing to check without writing: '
            .'tests/Api/Admin/MePreferencesTest.php',
        'admin_view_signal_subscribe' => 'subscribes the current user to a signal: tests/Api/Admin/SignalsTest.php',
        'admin_view_signal_mute' => 'mutes a signal for the current user: tests/Api/Admin/SignalsTest.php',
        'admin_view_signal_evaluate' => 'raises or resolves the inbox entry of the current user: tests/Api/Admin/SignalsTest.php',
    ];

    #[\Override]
    protected static function getKernelClass(): string
    {
        return AdminSurfaceKernel::class;
    }

    public function testControlledSetHasNoViolation(): void
    {
        self::assertTrue(static::getContainer()->getParameter('roadiz_api.admin.enabled'));

        $violations = array_filter(
            $this->audit(),
            fn (array $violation) => !$violation['fixture']
        );

        self::assertSame([], array_column($violations, 'message'));
    }

    public function testFixturesTriggerExactlyTheExpectedViolations(): void
    {
        $violations = array_values(array_filter(
            $this->audit(),
            fn (array $violation) => $violation['fixture']
        ));

        self::assertEqualsCanonicalizing([
            'security InsecureResource::admin_test_fixture_insecure_get',
            'security InsecureResource::admin_test_fixture_insecure_patch',
            'security InsecureResource::admin_test_fixture_insecure_delete',
            'security InsecureResource::admin_test_fixture_insecure_post',
            'security InsecureResource::admin_test_fixture_insecure_collection',
            'listing InsecureResource::admin_test_fixture_insecure_collection',
            'listing InsecureResource::admin_test_fixture_insecure_listing',
            'security InsecureResource::admin_test_fixture_insecure_put',
            'security InsecureResource::admin_test_fixture_insecure_filtered_get',
            'security InsecureResource::admin_test_fixture_insecure_parent_vote',
            'usage InsecureResource::admin_test_fixture_insecure_usage',
            'logs InsecureResource::admin_test_fixture_insecure_logs',
            'logs InsecureResource::admin_test_fixture_insecure_logs_class',
            'versions InsecureResource::admin_test_fixture_insecure_versions',
            'versions InsecureResource::admin_test_fixture_insecure_version',
            'security InsecureResource::admin_test_fixture_insecure_version_security',
            'admin_path UnmarkedResource::admin_test_fixture_unmarked_get',
            'read_only WriteWithoutReadOnlyPolicyResource::admin_test_fixture_write_patch',
            'bulk InsecureResource::admin_test_fixture_insecure_bulk',
            'bulk InsecureResource::admin_test_fixture_insecure_bulk_listing',
            'admin_path CollectionOnlyResource::<generated NotExposed>',
            'not_exposed CollectionOnlyResource::<generated NotExposed>',
            'route '.AdminSurfaceKernel::FIXTURE_ROUTE_PREFIX.'admin_plain_route',
            'route '.AdminSurfaceKernel::FIXTURE_ROUTE_PREFIX.'cli_plain_route',
            'route '.AdminSurfaceKernel::FIXTURE_ROUTE_PREFIX.'admin_format_route',
            'route '.AdminSurfaceKernel::FIXTURE_ROUTE_PREFIX.'fake_api_route',
        ], array_column($violations, 'key'), implode("\n", array_column($violations, 'message')));
        // Every fixture class is loaded: a missing one would hide its expected violations.
        self::assertContains(Fixture\ValidResource::class, iterator_to_array($this->getResourceNameCollectionFactory()->create()));
    }

    /**
     * @return list<array{key: string, message: string, fixture: bool}>
     */
    private function audit(): array
    {
        $violations = [];
        $operationPaths = [];
        // Surface routes claiming an API Platform operation, until the operation is found.
        $unmatchedApiRoutes = [];
        $router = static::getContainer()->get('router');
        self::assertInstanceOf(RouterInterface::class, $router);

        foreach ($router->getRouteCollection() as $routeName => $route) {
            if (1 !== preg_match(self::SURFACE_PATH, $route->getPath()) || isset(self::$routeExceptions[$routeName])) {
                $routeName = null;
            }
            $resourceClass = $route->getDefault('_api_resource_class');
            $operationName = $route->getDefault('_api_operation_name');
            if (\is_string($resourceClass) && \is_string($operationName)) {
                $operationPaths[$resourceClass][$operationName] = $route->getPath();
                if (null !== $routeName) {
                    $unmatchedApiRoutes[$resourceClass.'::'.$operationName] = $routeName;
                }
            } elseif (null !== $routeName) {
                $violations[] = $this->routeViolation($routeName, 'is not an API Platform operation');
            }
        }

        $metadataFactory = static::getContainer()->get(ResourceMetadataCollectionFactoryInterface::class);
        self::assertInstanceOf(ResourceMetadataCollectionFactoryInterface::class, $metadataFactory);
        /** @var class-string $resourceClass */
        foreach ($this->getResourceNameCollectionFactory()->create() as $resourceClass) {
            foreach ($metadataFactory->create($resourceClass) as $resource) {
                foreach ($resource->getOperations() ?? [] as $operationName => $operation) {
                    if (!$operation instanceof HttpOperation) {
                        continue;
                    }
                    unset($unmatchedApiRoutes[$resourceClass.'::'.$operationName]);
                    $path = $operationPaths[$resourceClass][$operationName] ?? null;
                    $markers = array_keys(array_filter([
                        'AdminResourceInterface' => is_a($resourceClass, AdminResourceInterface::class, true),
                        'roadiz_api.admin' => true === ($operation->getExtraProperties()['roadiz_api.admin'] ?? null),
                        'a route under /api/admin/' => null !== $path && 1 === preg_match(self::ADMIN_PATH, $path),
                    ]));
                    if ([] === $markers) {
                        continue;
                    }

                    $label = (new \ReflectionClass($resourceClass))->getShortName().'::'.(
                        ($operation->getExtraProperties()['generated_operation'] ?? false) ? '<generated NotExposed>' : $operationName
                    );
                    foreach ($this->checkOperation($operationName, $operation, $markers) as [$rule, $message]) {
                        $violations[] = [
                            'key' => $rule.' '.$label,
                            'message' => \sprintf('%s (%s, %s): %s', $label, $operation->getMethod(), $path ?? 'no route', $message),
                            'fixture' => str_starts_with($resourceClass, self::FIXTURES_NAMESPACE),
                        ];
                    }
                }
            }
        }

        foreach ($unmatchedApiRoutes as $operation => $routeName) {
            $violations[] = $this->routeViolation($routeName, \sprintf('declares the unknown API Platform operation %s', $operation));
        }

        return $violations;
    }

    /**
     * @return array{key: string, message: string, fixture: bool}
     */
    private function routeViolation(string $routeName, string $message): array
    {
        return [
            'key' => 'route '.$routeName,
            'message' => \sprintf('Route "%s" %s.', $routeName, $message),
            'fixture' => str_starts_with($routeName, AdminSurfaceKernel::FIXTURE_ROUTE_PREFIX),
        ];
    }

    /**
     * @param list<string> $markers
     *
     * @return iterable<array{string, string}> rule and message
     */
    private function checkOperation(string $operationName, HttpOperation $operation, array $markers): iterable
    {
        if (3 !== \count($markers)) {
            yield ['admin_path', \sprintf(
                'an admin operation needs AdminResourceInterface, roadiz_api.admin: true and a route under /api/admin/, it only has %s.',
                implode(', ', $markers)
            )];
        }

        if ($operation instanceof NotExposed) {
            // 404 placeholder used for IRIs: no security, but it must stay in the admin surface.
            if (!str_starts_with($operation->getUriTemplate() ?? '', '/admin/')) {
                yield ['not_exposed', 'a NotExposed operation needs an explicit uriTemplate under /admin/ (or declare an item Get).'];
            }

            return;
        }

        $security = trim($operation->getSecurity() ?? '');
        $safeMethod = \in_array($operation->getMethod(), ['GET', 'HEAD', 'OPTIONS'], true);
        $provider = $operation->getProvider();
        $filteredProvider = \is_string($provider) && is_a($provider, AdminFilteredCollectionProviderInterface::class, true);
        $bulk = 1 === preg_match('#/bulk/\{action\}(\{\._format\})?$#', $operation->getUriTemplate() ?? '');
        $versionItem = 1 === preg_match('#/versions/\{version\}(\{\._format\})?$#', $operation->getUriTemplate() ?? '');

        if (isset(self::$subjectlessOperations[$operationName])) {
            if ('' === $security || !$safeMethod) {
                yield ['security', 'a subject-less operation is a read protected by a role in security.'];
            }
        } elseif (
            $operation instanceof CollectionOperationInterface
            || ($safeMethod && $filteredProvider && [] === ($operation->getUriVariables() ?? []))
        ) {
            if ('' === $security) {
                yield ['security', 'a collection or aggregate needs a subject-less attribute or a role in security.'];
            }
            if (!$filteredProvider) {
                yield ['security', 'a collection or aggregate provider must implement AdminFilteredCollectionProviderInterface.'];
            }
        } elseif ($operation instanceof Post && [] === ($operation->getUriVariables() ?? [])) {
            if (!$this->votesOn($operation->getSecurityPostDenormalize(), 'object\b')) {
                yield ['security', 'a creation must vote on the denormalized target: securityPostDenormalize: "is_granted(\'<ATTR>\', object…)".'];
            }
        } elseif ($bulk) {
            $listing = $operation->getExtraProperties()[AdminListingRegistry::EXTRA_PROPERTY] ?? null;
            $class = \is_array($listing) ? $listing['class'] ?? null : null;
            $variant = \is_array($listing) ? $listing['operation'] ?? null : null;
            if (
                '' === $security
                || !$operation instanceof Post
                || true !== ($operation->getExtraProperties()['roadiz_api.dry_run'] ?? null)
                || AdminBulkProcessor::class !== $operation->getProcessor()
                || !\is_string($class) || (null !== $variant && !\is_string($variant)) || null === $this->getListingRegistry()->get($class, $variant)
            ) {
                yield ['bulk', \sprintf('a bulk operation is a Post that sets security and extraProperties.roadiz_api.dry_run: true, is processed by AdminBulkProcessor and declares extraProperties.%s.class of a registered admin listing.', AdminListingRegistry::EXTRA_PROPERTY)];
            }
        } elseif ($versionItem) {
            if ('' === $security) {
                yield ['security', 'a version item needs a subject-less attribute or a role in security (the provider votes on the subject).'];
            }
        } elseif (!$this->votesOn($security, 'object\.getEntity\(\)\s*\)')) {
            yield ['security', 'an item operation must vote security: "is_granted(\'<ATTR>\', object.getEntity())".'];
        }

        if (1 === preg_match('#/usage(\{\._format\})?$#', $operation->getUriTemplate() ?? '') && AdminUsageProvider::class !== $provider) {
            yield ['usage', 'a usage operation is served by AdminUsageProvider.'];
        }

        if (1 === preg_match('#\{\w+\}.*/logs(\{\._format\})?$#', $operation->getUriTemplate() ?? '')) {
            $logsClass = $operation->getExtraProperties()[AdminLogProvider::EXTRA_PROPERTY]['class'] ?? null;
            if (AdminLogProvider::class !== $provider || !\is_string($logsClass) || !(class_exists($logsClass) || interface_exists($logsClass))) {
                yield ['logs', \sprintf('a logs operation is served by AdminLogProvider and declares extraProperties.%s.class.', AdminLogProvider::EXTRA_PROPERTY)];
            }
        }

        if ($versionItem || 1 === preg_match('#/versions(\{\._format\})?$#', $operation->getUriTemplate() ?? '')) {
            $versionsClass = $operation->getExtraProperties()[AdminVersionProvider::EXTRA_PROPERTY]['class'] ?? null;
            if (AdminVersionProvider::class !== $provider || !\is_string($versionsClass) || !(class_exists($versionsClass) || interface_exists($versionsClass))) {
                yield ['versions', \sprintf('a versions operation is served by AdminVersionProvider and declares extraProperties.%s.class.', AdminVersionProvider::EXTRA_PROPERTY)];
            }
        }

        $extraProperties = $operation->getExtraProperties();
        if (
            $operation instanceof GetCollection
            && 1 !== preg_match('#\{\w+\}.*/(logs|versions)(\{\._format\})?$#', $operation->getUriTemplate() ?? '')
            && !isset(self::$listingExceptions[$operationName])
        ) {
            $listing = $extraProperties[AdminListingRegistry::EXTRA_PROPERTY] ?? null;
            $class = \is_array($listing) ? $listing['class'] ?? null : null;
            $variant = \is_array($listing) ? $listing['operation'] ?? null : null;
            if (!\is_string($class) || (null !== $variant && !\is_string($variant)) || null === $this->getListingRegistry()->get($class, $variant)) {
                yield ['listing', \sprintf('a collection declares extraProperties.%s.class (and operation) of a registered admin listing, or is listed in $listingExceptions.', AdminListingRegistry::EXTRA_PROPERTY)];
            }
        }

        if (
            !$safeMethod
            && true !== ($extraProperties['roadiz_api.safe'] ?? null)
            && true !== ($extraProperties['roadiz_api.dry_run'] ?? null)
            && !isset(self::$readOnlyRefusedOperations[$operationName])
        ) {
            yield ['read_only', 'an unsafe operation declares roadiz_api.dry_run or roadiz_api.safe, or is listed in $readOnlyRefusedOperations.'];
        }
    }

    /**
     * Whether the expression votes a non-role attribute on the subject, without negation nor disjunction.
     */
    private function votesOn(?string $expression, string $subjectPattern): bool
    {
        $expression ??= '';
        $withoutStrings = preg_replace('/([\'"]).*?\1/', "''", $expression) ?? '';

        return 1 === preg_match('/\bis_granted\(\s*([\'"])(?!ROLE_|IS_AUTHENTICATED|PUBLIC_ACCESS)[^\'"]+\1\s*,\s*'.$subjectPattern.'/', $expression)
            && 0 === preg_match('/\b(or|xor|not)\b|\|\||\?|!(?!=)/i', $withoutStrings);
    }

    private function getListingRegistry(): AdminListingRegistry
    {
        $registry = static::getContainer()->get(AdminListingRegistry::class);
        self::assertInstanceOf(AdminListingRegistry::class, $registry);

        return $registry;
    }

    private function getResourceNameCollectionFactory(): ResourceNameCollectionFactoryInterface
    {
        $factory = static::getContainer()->get(ResourceNameCollectionFactoryInterface::class);
        self::assertInstanceOf(ResourceNameCollectionFactoryInterface::class, $factory);

        return $factory;
    }
}
