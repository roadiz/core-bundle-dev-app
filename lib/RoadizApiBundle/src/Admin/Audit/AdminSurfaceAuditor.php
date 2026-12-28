<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Audit;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\NotExposed;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceNameCollectionFactoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\Mapping\MappingException;
use Gedmo\Loggable\LoggableListener;
use RZ\Roadiz\ApiBundle\Admin\Listing\AdminListingRegistry;
use RZ\Roadiz\ApiBundle\Admin\Metadata\AdminBehaviorResourceExtractor;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminResourceInterface;
use RZ\Roadiz\ApiBundle\Admin\State\AdminBatchProcessor;
use RZ\Roadiz\ApiBundle\Admin\State\AdminBulkProcessor;
use RZ\Roadiz\ApiBundle\Admin\State\AdminFilteredCollectionProviderInterface;
use RZ\Roadiz\ApiBundle\Admin\State\AdminLogProvider;
use RZ\Roadiz\ApiBundle\Admin\State\AdminUsageCountsProvider;
use RZ\Roadiz\ApiBundle\Admin\State\AdminUsageProvider;
use RZ\Roadiz\ApiBundle\Admin\State\AdminVersionProvider;
use RZ\Roadiz\ApiBundle\Admin\State\AdminVersionRevertProcessor;
use RZ\Roadiz\ApiBundle\Admin\State\PreviewUrlProvider;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouterInterface;

/**
 * Audit of the administration surface: walks the API Platform metadata, the router and the Doctrine
 * metadata of the kernel, and returns the operations, routes and entities breaking a rule of the
 * operation types. AdminSurfaceAuditTestCase runs it in a test suite.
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
 * - subject-less resource (exemption `subjectless`): a read, or a write without URI variable (a maintenance action
 *   such as a cache clear, whose subject is the whole site), whose `security` is set (a role);
 * - an object vote never uses a role (RoleVoter ignores the subject), a negation nor a
 *   disjunction;
 * - a usage operation (path ending with `/usage`) is served by AdminUsageProvider, which votes
 *   on the subject and lets contributors filter their items;
 * - a usage counts operation (path ending with `/usage_counts`) is served by
 *   AdminUsageCountsProvider and declares its subject (`roadiz_api.usage.class`), which the
 *   provider votes on for each requested id;
 * - a logs operation (path with a URI variable ending with `/logs`) is served by AdminLogProvider and declares its
 *   subject (`roadiz_api.logs.class`), which the provider votes on before reading any log;
 * - a versions operation (path ending with `/versions` or `/versions/{version}`) is served by
 *   AdminVersionProvider and declares its subject (`roadiz_api.versions.class`), which the
 *   provider votes on before reading any version: the version item `security` is then a
 *   subject-less role, as the collections';
 * - a version revert (path ending with `/versions/{version}/revert`) is a Post served by AdminVersionProvider (same
 *   subject declaration), processed by AdminVersionRevertProcessor, whose `security` votes on the subject or one of
 *   its getters (`is_granted('<ATTR>', object.getEntity()…)`);
 * - a preview URL operation (path ending with `/preview-url`, or served by PreviewUrlProvider) is a Get served by
 *   PreviewUrlProvider and declares its subject and the vote issuing the preview JWT (`roadiz_api.preview_url.class` and
 *   `attribute`, not a role);
 * - a bulk operation (path ending with `/bulk/{action}`) is served by AdminBulkProcessor, which votes every
 *   selected item, sets `security` (subject-less attribute or role, the processor also checks the listing) and
 *   declares the admin listing it selects from (`roadiz_api.listing`), registered in AdminListingRegistry;
 * - a batch operation (path ending with `/batch`) is a Post served by AdminBatchProcessor, which handles each
 *   operation with its own security: its `security` is set (a role) and it declares `roadiz_api.dry_run`;
 * - a GetCollection operation, logs and versions of an entity excepted, declares the admin listing it serves
 *   (`roadiz_api.listing: {class, operation}`), registered in AdminListingRegistry (exemption `listing`);
 * - an unsafe operation declares `roadiz_api.safe` or `roadiz_api.dry_run` (exemption `read_only`: refused to
 *   read-only tokens);
 * - a route under /api/admin/ or /api/cli/ is an API Platform operation (its `_api_resource_class` and
 *   `_api_operation_name` defaults match an operation), or lifts the rule with `options: {roadiz_api.audit:
 *   {route: '<reason>'}}`;
 * - every Gedmo loggable entity has a versions collection (`roadiz_api.versions.class`, a parent class covers its
 *   children), and every admin item of an entity (`GET /admin/{resource}/{id}`) has its logs
 *   (`/admin/{resource}/{id}/logs`, exemption `logs_coverage`).
 *
 * Operations generated by the behaviours an admin item declares (`roadiz_api.behaviors`, AdminBehaviorResourceExtractor:
 * usage, logs, versions, translations, preview_url) follow these rules by construction.
 *
 * An operation lifts a rule next to its security, with a mandatory reason:
 * `extraProperties: {roadiz_api.audit: {<rule>: '<reason and the test covering it>'}}`. An exemption lifting a rule
 * the operation follows, or one that does not apply, is a violation (`audit`).
 */
final readonly class AdminSurfaceAuditor
{
    public const string EXTRA_PROPERTY = 'roadiz_api.audit';
    /**
     * Rules an operation may lift: `subjectless` lets a read, or a write without URI variable, be protected by a role in
     * security.
     */
    public const array OPERATION_EXEMPTIONS = ['subjectless', 'listing', 'read_only', 'logs_coverage'];
    private const string ADMIN_PATH = '#^/api/admin/#';
    // Also matches /api/admin, /api/admin.json…, which the ^/api/admin/ firewall would not cover.
    private const string SURFACE_PATH = '#^/api/(admin|cli)(?![\w-])#';

    public function __construct(
        private ResourceNameCollectionFactoryInterface $resourceNameCollectionFactory,
        private ResourceMetadataCollectionFactoryInterface $resourceMetadataCollectionFactory,
        private RouterInterface $router,
        private AdminListingRegistry $listingRegistry,
        private EntityManagerInterface $entityManager,
        private LoggableListener $loggableListener,
    ) {
    }

    /**
     * @return list<AdminSurfaceViolation>
     */
    public function audit(): array
    {
        $violations = [];
        $operationPaths = [];
        // Surface routes claiming an API Platform operation, until the operation is found.
        $unmatchedApiRoutes = [];

        foreach ($this->router->getRouteCollection() as $routeName => $route) {
            $class = $this->getRouteClass($route);
            $errors = [];
            $exemptions = $this->getExemptions($route->getOption(self::EXTRA_PROPERTY), ['route'], $errors);
            $resourceClass = $route->getDefault('_api_resource_class');
            $operationName = $route->getDefault('_api_operation_name');
            $apiRoute = \is_string($resourceClass) && \is_string($operationName);
            $surface = 1 === preg_match(self::SURFACE_PATH, $route->getPath());
            if (isset($exemptions['route']) && (!$surface || $apiRoute)) {
                $errors[] = $this->obsolete('route');
            }
            foreach ($errors as $error) {
                $violations[] = new AdminSurfaceViolation('audit', $class, $routeName, \sprintf('Route "%s": options.%s', $routeName, $error));
            }
            $audited = $surface && !isset($exemptions['route']);

            if ($apiRoute) {
                $operationPaths[$resourceClass][$operationName] = $route->getPath();
                if ($audited) {
                    $unmatchedApiRoutes[$resourceClass.'::'.$operationName] = $routeName;
                }
            } elseif ($audited) {
                $violations[] = new AdminSurfaceViolation('route', $class, $routeName, \sprintf('Route "%s" is not an API Platform operation.', $routeName));
            }
        }

        $versioned = [];
        $logs = [];
        // Admin items of an entity: uri template, resource class, operation, context, logs exemption.
        $items = [];
        /** @var class-string $resourceClass */
        foreach ($this->resourceNameCollectionFactory->create() as $resourceClass) {
            foreach ($this->resourceMetadataCollectionFactory->create($resourceClass) as $resource) {
                foreach ($resource->getOperations() ?? [] as $operationName => $operation) {
                    if (!$operation instanceof HttpOperation) {
                        continue;
                    }
                    unset($unmatchedApiRoutes[$resourceClass.'::'.$operationName]);
                    $extraProperties = $operation->getExtraProperties();
                    $path = $operationPaths[$resourceClass][$operationName] ?? null;
                    $admin = true === ($extraProperties['roadiz_api.admin'] ?? null);
                    $markers = array_keys(array_filter([
                        'AdminResourceInterface' => is_a($resourceClass, AdminResourceInterface::class, true),
                        'roadiz_api.admin' => $admin,
                        'a route under /api/admin/' => null !== $path && 1 === preg_match(self::ADMIN_PATH, $path),
                    ]));
                    if ([] === $markers) {
                        continue;
                    }

                    $name = ($extraProperties['generated_operation'] ?? false) ? '<generated NotExposed>' : $operationName;
                    $context = \sprintf('%s::%s (%s, %s)', (new \ReflectionClass($resourceClass))->getShortName(), $name, $operation->getMethod(), $path ?? 'no route');
                    $errors = [];
                    $exemptions = $this->getExemptions($extraProperties[self::EXTRA_PROPERTY] ?? null, self::OPERATION_EXEMPTIONS, $errors);
                    foreach ($errors as $error) {
                        $violations[] = new AdminSurfaceViolation('audit', $resourceClass, $name, $context.': extraProperties.'.$error);
                    }
                    foreach ($this->checkOperation($operation, $markers, $exemptions) as [$rule, $message]) {
                        $violations[] = new AdminSurfaceViolation($rule, $resourceClass, $name, $context.': '.$message);
                    }

                    if (!$admin) {
                        continue;
                    }
                    $uriTemplate = preg_replace('#\{\._format\}$#', '', $operation->getUriTemplate() ?? '') ?? '';
                    if (\is_array($extraProperties[AdminLogProvider::EXTRA_PROPERTY] ?? null)) {
                        $logs[] = $uriTemplate;
                    }
                    $versionsClass = $this->getSubjectClass($operation, AdminVersionProvider::EXTRA_PROPERTY);
                    if ($operation instanceof GetCollection && null !== $versionsClass) {
                        $versioned[] = $versionsClass;
                    }
                    if ($this->isEntityItem($resourceClass, $operation, $uriTemplate)) {
                        $items[] = [$uriTemplate, $resourceClass, $name, $context, isset($exemptions['logs_coverage'])];
                    } elseif (isset($exemptions['logs_coverage'])) {
                        $violations[] = new AdminSurfaceViolation('audit', $resourceClass, $name, $context.': extraProperties.'.$this->obsolete('logs_coverage'));
                    }
                }
            }
        }

        foreach ($unmatchedApiRoutes as $operation => $routeName) {
            $route = $this->router->getRouteCollection()->get($routeName);
            $violations[] = new AdminSurfaceViolation('route', null !== $route ? $this->getRouteClass($route) : null, $routeName, \sprintf('Route "%s" declares the unknown API Platform operation %s.', $routeName, $operation));
        }

        foreach ($items as [$uriTemplate, $resourceClass, $name, $context, $exempted]) {
            $hasLogs = \in_array($uriTemplate.'/logs', $logs, true);
            if (!$hasLogs && !$exempted) {
                $violations[] = new AdminSurfaceViolation('logs_coverage', $resourceClass, $name, \sprintf(
                    '%s: an admin item of an entity has its logs (%s/logs): declare the behaviour on the item, extraProperties: {%s: {logs: ~}}.',
                    $context,
                    $uriTemplate,
                    AdminBehaviorResourceExtractor::EXTRA_PROPERTY
                ));
            } elseif ($hasLogs && $exempted) {
                $violations[] = new AdminSurfaceViolation('audit', $resourceClass, $name, $context.': extraProperties.'.$this->obsolete('logs_coverage'));
            }
        }

        foreach ($this->entityManager->getMetadataFactory()->getAllMetadata() as $metadata) {
            $class = $metadata->getName();
            if (
                $metadata->isMappedSuperclass
                || $metadata->isEmbeddedClass
                || true !== ($this->loggableListener->getConfiguration($this->entityManager, $class)['loggable'] ?? null)
            ) {
                continue;
            }
            // A parent class covers its children (NodesSources covers the NS* classes).
            if ([] === array_filter($versioned, fn (string $versionedClass) => is_a($class, $versionedClass, true))) {
                $violations[] = new AdminSurfaceViolation('versions_coverage', $class, null, \sprintf(
                    '%s is a Gedmo loggable entity without a versions collection (extraProperties.%s.class): declare the versions behaviour on its admin item, extraProperties: {%s: {versions: ~}}.',
                    $class,
                    AdminVersionProvider::EXTRA_PROPERTY,
                    AdminBehaviorResourceExtractor::EXTRA_PROPERTY
                ));
            }
        }

        return $violations;
    }

    /**
     * @param list<string>          $markers
     * @param array<string, string> $exemptions
     *
     * @return iterable<array{string, string}> rule and message
     */
    private function checkOperation(HttpOperation $operation, array $markers, array $exemptions): iterable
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

        $extraProperties = $operation->getExtraProperties();
        $uriTemplate = $operation->getUriTemplate() ?? '';
        $security = trim($operation->getSecurity() ?? '');
        $safeMethod = \in_array($operation->getMethod(), ['GET', 'HEAD', 'OPTIONS'], true);
        $provider = $operation->getProvider();
        $filteredProvider = \is_string($provider) && is_a($provider, AdminFilteredCollectionProviderInterface::class, true);
        $bulk = 1 === preg_match('#/bulk/\{action\}(\{\._format\})?$#', $uriTemplate);
        $batch = 1 === preg_match('#/batch(\{\._format\})?$#', $uriTemplate);
        $versionItem = 1 === preg_match('#/versions/\{version\}(\{\._format\})?$#', $uriTemplate);
        $versionRevert = 1 === preg_match('#/versions/\{version\}/revert(\{\._format\})?$#', $uriTemplate);

        if (isset($exemptions['subjectless'])) {
            // A write with a URI variable targets an item: it votes on it, never on a role alone.
            if ('' === $security || (!$safeMethod && [] !== ($operation->getUriVariables() ?? []))) {
                yield ['security', 'a subject-less operation is a read, or a write without URI variable, protected by a role in security.'];
            }
            // A write that denormalizes an input creates or changes something: it votes on it (securityPostDenormalize).
            $input = $operation->getInput();
            if (!$safeMethod && !(\is_array($input) && \array_key_exists('class', $input) && null === $input['class'])) {
                yield ['security', 'a subject-less write takes no input (input: false).'];
            }
            if ($this->votesOn($security, 'object\.getEntity\(\)\s*\)')) {
                yield ['audit', 'extraProperties.'.$this->obsolete('subjectless')];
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
        } elseif ($batch) {
            if (
                '' === $security
                || !$operation instanceof Post
                || true !== ($extraProperties['roadiz_api.dry_run'] ?? null)
                || AdminBatchProcessor::class !== $operation->getProcessor()
            ) {
                yield ['batch', 'a batch operation is a Post that sets security (a role) and extraProperties.roadiz_api.dry_run: true, and is processed by AdminBatchProcessor.'];
            }
        } elseif ($operation instanceof Post && [] === ($operation->getUriVariables() ?? [])) {
            if (!$this->votesOn($operation->getSecurityPostDenormalize(), 'object\b')) {
                yield ['security', 'a creation must vote on the denormalized target: securityPostDenormalize: "is_granted(\'<ATTR>\', object…)".'];
            }
        } elseif ($bulk) {
            if (
                '' === $security
                || !$operation instanceof Post
                || true !== ($extraProperties['roadiz_api.dry_run'] ?? null)
                || AdminBulkProcessor::class !== $operation->getProcessor()
                || !$this->declaresListing($operation)
            ) {
                yield ['bulk', \sprintf('a bulk operation is a Post that sets security and extraProperties.roadiz_api.dry_run: true, is processed by AdminBulkProcessor and declares extraProperties.%s.class of a registered admin listing.', AdminListingRegistry::EXTRA_PROPERTY)];
            }
        } elseif ($versionRevert) {
            if (!$operation instanceof Post || AdminVersionRevertProcessor::class !== $operation->getProcessor() || !$this->votesOn($security, 'object\.getEntity\(\)')) {
                yield ['versions', 'a version revert is a Post processed by AdminVersionRevertProcessor whose security votes on the subject: "is_granted(\'<ATTR>\', object.getEntity()…)".'];
            }
        } elseif ($versionItem) {
            if ('' === $security) {
                yield ['security', 'a version item needs a subject-less attribute or a role in security (the provider votes on the subject).'];
            }
        } elseif (!$this->votesOn($security, 'object\.getEntity\(\)\s*\)')) {
            yield ['security', 'an item operation must vote security: "is_granted(\'<ATTR>\', object.getEntity())".'];
        }

        if (1 === preg_match('#/usage(\{\._format\})?$#', $uriTemplate) && AdminUsageProvider::class !== $provider) {
            yield ['usage', 'a usage operation is served by AdminUsageProvider.'];
        }

        if (
            1 === preg_match('#/usage_counts(\{\._format\})?$#', $uriTemplate)
            && (AdminUsageCountsProvider::class !== $provider || null === $this->getSubjectClass($operation, AdminUsageProvider::EXTRA_PROPERTY))
        ) {
            yield ['usage', \sprintf('a usage counts operation is served by AdminUsageCountsProvider and declares extraProperties.%s.class.', AdminUsageProvider::EXTRA_PROPERTY)];
        }

        if (
            1 === preg_match('#\{\w+\}.*/logs(\{\._format\})?$#', $uriTemplate)
            && (AdminLogProvider::class !== $provider || null === $this->getSubjectClass($operation, AdminLogProvider::EXTRA_PROPERTY))
        ) {
            yield ['logs', \sprintf('a logs operation is served by AdminLogProvider and declares extraProperties.%s.class.', AdminLogProvider::EXTRA_PROPERTY)];
        }

        if (
            ($versionItem || $versionRevert || 1 === preg_match('#/versions(\{\._format\})?$#', $uriTemplate))
            && (AdminVersionProvider::class !== $provider || null === $this->getSubjectClass($operation, AdminVersionProvider::EXTRA_PROPERTY))
        ) {
            yield ['versions', \sprintf('a versions operation is served by AdminVersionProvider and declares extraProperties.%s.class.', AdminVersionProvider::EXTRA_PROPERTY)];
        }

        $previewUrl = 1 === preg_match('#/preview-url(\{\._format\})?$#', $uriTemplate);
        if (
            ($previewUrl || PreviewUrlProvider::class === $provider)
            && (
                !$previewUrl
                || !$operation instanceof Get
                || PreviewUrlProvider::class !== $provider
                || null === $this->getSubjectClass($operation, PreviewUrlProvider::EXTRA_PROPERTY)
                || !PreviewUrlProvider::isEntityVote($extraProperties[PreviewUrlProvider::EXTRA_PROPERTY]['attribute'] ?? null)
            )
        ) {
            yield ['preview_url', \sprintf('a preview URL operation (/preview-url) is a Get served by PreviewUrlProvider and declares extraProperties.%s.class and attribute (a vote on the entity, not a role).', PreviewUrlProvider::EXTRA_PROPERTY)];
        }

        if ($operation instanceof GetCollection && 1 !== preg_match('#\{\w+\}.*/(logs|versions)(\{\._format\})?$#', $uriTemplate)) {
            $listing = $this->declaresListing($operation);
            if (!$listing && !isset($exemptions['listing'])) {
                yield ['listing', \sprintf('a collection declares extraProperties.%s.class (and operation) of a registered admin listing, or lifts the rule: extraProperties.%s.listing: \'<reason>\'.', AdminListingRegistry::EXTRA_PROPERTY, self::EXTRA_PROPERTY)];
            } elseif ($listing && isset($exemptions['listing'])) {
                yield ['audit', 'extraProperties.'.$this->obsolete('listing')];
            }
        } elseif (isset($exemptions['listing'])) {
            yield ['audit', 'extraProperties.'.$this->obsolete('listing')];
        }

        $readOnlyPolicy = $safeMethod
            || true === ($extraProperties['roadiz_api.safe'] ?? null)
            || true === ($extraProperties['roadiz_api.dry_run'] ?? null);
        if (!$readOnlyPolicy && !isset($exemptions['read_only'])) {
            yield ['read_only', \sprintf('an unsafe operation declares roadiz_api.dry_run or roadiz_api.safe, or is refused to read-only tokens: extraProperties.%s.read_only: \'<reason>\'.', self::EXTRA_PROPERTY)];
        } elseif ($readOnlyPolicy && isset($exemptions['read_only'])) {
            yield ['audit', 'extraProperties.'.$this->obsolete('read_only')];
        }
    }

    /**
     * Valid exemptions of a declaration `{<rule>: '<reason>'}`; invalid entries are appended to $errors.
     *
     * @param list<string> $rules  rules that may be lifted
     * @param list<string> $errors
     *
     * @return array<string, string> rule => reason
     */
    private function getExemptions(mixed $declaration, array $rules, array &$errors): array
    {
        if (null === $declaration) {
            return [];
        }
        if (!\is_array($declaration)) {
            $errors[] = self::EXTRA_PROPERTY.' maps each lifted rule to its reason: {<rule>: \'<reason>\'}.';

            return [];
        }
        $exemptions = [];
        foreach ($declaration as $rule => $reason) {
            if (!\in_array($rule, $rules, true)) {
                $errors[] = \sprintf('%s cannot lift the rule "%s" (only %s).', self::EXTRA_PROPERTY, $rule, implode(', ', $rules));
            } elseif (!\is_string($reason) || '' === trim($reason)) {
                $errors[] = \sprintf('%s.%s lifts its rule without a reason.', self::EXTRA_PROPERTY, $rule);
            } else {
                $exemptions[$rule] = $reason;
            }
        }

        return $exemptions;
    }

    private function obsolete(string $rule): string
    {
        return \sprintf('%s.%s lifts a rule that does not apply or that is already followed: remove it.', self::EXTRA_PROPERTY, $rule);
    }

    private function declaresListing(HttpOperation $operation): bool
    {
        $listing = $operation->getExtraProperties()[AdminListingRegistry::EXTRA_PROPERTY] ?? null;
        $class = \is_array($listing) ? $listing['class'] ?? null : null;
        $variant = \is_array($listing) ? $listing['operation'] ?? null : null;

        return \is_string($class) && (null === $variant || \is_string($variant)) && null !== $this->listingRegistry->get($class, $variant);
    }

    /**
     * The existing class or interface of `extraProperties.<property>.class`, else null.
     */
    private function getSubjectClass(HttpOperation $operation, string $property): ?string
    {
        $config = $operation->getExtraProperties()[$property] ?? null;
        $class = \is_array($config) ? $config['class'] ?? null : null;

        return \is_string($class) && (class_exists($class) || interface_exists($class)) ? $class : null;
    }

    /**
     * Whether the operation is the item Get (`/admin/{resource}/{id}`) of an admin resource whose getEntity() returns
     * an entity (an interface mapped by resolve_target_entities is an entity too).
     *
     * @param class-string $resourceClass
     */
    private function isEntityItem(string $resourceClass, HttpOperation $operation, string $uriTemplate): bool
    {
        if (Get::class !== $operation::class || 1 !== preg_match('#^/admin/.+/\{id\}$#', $uriTemplate) || !is_a($resourceClass, AdminResourceInterface::class, true)) {
            return false;
        }
        $entity = (new \ReflectionMethod($resourceClass, 'getEntity'))->getReturnType();
        if (!$entity instanceof \ReflectionNamedType || !(class_exists($entity->getName()) || interface_exists($entity->getName()))) {
            return false;
        }
        try {
            $this->entityManager->getClassMetadata($entity->getName());

            return true;
        } catch (MappingException) {
            return false;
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

    /**
     * Class of a route: its API Platform resource class, else its controller class.
     */
    private function getRouteClass(Route $route): ?string
    {
        $class = $route->getDefault('_api_resource_class');
        if (\is_string($class)) {
            return $class;
        }
        $controller = $route->getDefault('_controller');
        if (\is_array($controller)) {
            $controller = $controller[0] ?? null;
        }

        return \is_string($controller) ? explode('::', $controller)[0] : null;
    }
}
