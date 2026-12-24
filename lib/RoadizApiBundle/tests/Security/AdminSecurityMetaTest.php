<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Security;

use ApiPlatform\Metadata\Resource\Factory\ResourceNameCollectionFactoryInterface;
use RZ\Roadiz\ApiBundle\Admin\Audit\AdminSurfaceViolation;
use RZ\Roadiz\ApiBundle\Test\AdminSurfaceAuditTestCase;
use RZ\Roadiz\ApiBundle\Tests\Security\Fixtures\Resource as Fixture;

/**
 * Security and history meta-test of the administration surface (rules: AdminSurfaceAuditor), in a
 * kernel with the surface enabled and the meta-test fixtures loaded (AdminSurfaceKernel).
 *
 * Every class except the fixtures is audited. Permanent fixtures (Fixtures/admin_resources/,
 * Fixtures/routes.yaml, Fixtures/Entity/) prove that each rule detects its defect.
 */
final class AdminSecurityMetaTest extends AdminSurfaceAuditTestCase
{
    private const string FIXTURES_NAMESPACE = 'RZ\Roadiz\ApiBundle\Tests\Security\Fixtures\\';

    #[\Override]
    protected static function getKernelClass(): string
    {
        return AdminSurfaceKernel::class;
    }

    #[\Override]
    protected static function getAuditedNamespaces(): array
    {
        return [''];
    }

    #[\Override]
    protected function isAudited(AdminSurfaceViolation $violation): bool
    {
        return parent::isAudited($violation) && !$this->isFixture($violation);
    }

    public function testFixturesTriggerExactlyTheExpectedViolations(): void
    {
        $violations = array_values(array_filter($this->getViolations(), $this->isFixture(...)));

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
            'usage InsecureResource::admin_test_fixture_insecure_usage_counts',
            'preview_url InsecureResource::admin_test_fixture_insecure_preview_url',
            'preview_url InsecureResource::admin_test_fixture_insecure_preview_url_role',
            'preview_url InsecureResource::admin_test_fixture_insecure_preview_url_provider',
            'preview_url InsecureResource::admin_test_fixture_insecure_preview_url_path',
            'logs InsecureResource::admin_test_fixture_insecure_logs',
            'logs InsecureResource::admin_test_fixture_insecure_logs_class',
            'versions InsecureResource::admin_test_fixture_insecure_versions',
            'versions InsecureResource::admin_test_fixture_insecure_version',
            'security InsecureResource::admin_test_fixture_insecure_version_security',
            'versions InsecureResource::admin_test_fixture_insecure_version_revert',
            'audit InsecureResource::admin_test_fixture_insecure_exemption_reason',
            'listing InsecureResource::admin_test_fixture_insecure_exemption_reason',
            'audit InsecureResource::admin_test_fixture_insecure_exemption_unknown',
            'security InsecureResource::admin_test_fixture_insecure_exemption_unknown',
            'audit InsecureResource::admin_test_fixture_insecure_exemption_obsolete',
            'audit InsecureResource::admin_test_fixture_insecure_exemption_obsolete',
            'audit InsecureResource::admin_test_fixture_insecure_exemption_obsolete',
            'audit InsecureResource::admin_test_fixture_insecure_exemption_obsolete',
            'security InsecureResource::admin_test_fixture_insecure_subjectless_input',
            'security InsecureResource::admin_test_fixture_insecure_subjectless_write',
            'security InsecureResource::admin_test_fixture_insecure_subjectless_write',
            'admin_path UnmarkedResource::admin_test_fixture_unmarked_get',
            'read_only WriteWithoutReadOnlyPolicyResource::admin_test_fixture_write_patch',
            'bulk InsecureResource::admin_test_fixture_insecure_bulk',
            'bulk InsecureResource::admin_test_fixture_insecure_bulk_listing',
            'batch InsecureResource::admin_test_fixture_insecure_batch',
            'admin_path CollectionOnlyResource::<generated NotExposed>',
            'not_exposed CollectionOnlyResource::<generated NotExposed>',
            'logs_coverage HistoryResource::admin_test_fixture_history_get',
            'versions_coverage UnversionedLoggable',
            'route '.AdminSurfaceKernel::FIXTURE_ROUTE_PREFIX.'admin_plain_route',
            'route '.AdminSurfaceKernel::FIXTURE_ROUTE_PREFIX.'cli_plain_route',
            'route '.AdminSurfaceKernel::FIXTURE_ROUTE_PREFIX.'admin_format_route',
            'route '.AdminSurfaceKernel::FIXTURE_ROUTE_PREFIX.'fake_api_route',
            'audit '.AdminSurfaceKernel::FIXTURE_ROUTE_PREFIX.'obsolete_exemption_route',
            'audit '.AdminSurfaceKernel::FIXTURE_ROUTE_PREFIX.'unreasoned_route',
            'route '.AdminSurfaceKernel::FIXTURE_ROUTE_PREFIX.'unreasoned_route',
        ], array_map($this->key(...), $violations), implode("\n", array_map(fn (AdminSurfaceViolation $violation) => $violation->message, $violations)));
        // Every fixture class is loaded: a missing one would hide its expected violations.
        $resourceNames = static::getContainer()->get(ResourceNameCollectionFactoryInterface::class);
        self::assertInstanceOf(ResourceNameCollectionFactoryInterface::class, $resourceNames);
        self::assertContains(Fixture\ValidResource::class, iterator_to_array($resourceNames->create()));
    }

    private function isFixture(AdminSurfaceViolation $violation): bool
    {
        return str_starts_with($violation->class ?? '', self::FIXTURES_NAMESPACE)
            || str_starts_with($violation->operation ?? '', AdminSurfaceKernel::FIXTURE_ROUTE_PREFIX);
    }

    private function key(AdminSurfaceViolation $violation): string
    {
        $operation = $violation->operation ?? '';
        if (str_starts_with($operation, AdminSurfaceKernel::FIXTURE_ROUTE_PREFIX)) {
            return $violation->rule.' '.$operation;
        }

        return $violation->rule.' '.basename(str_replace('\\', '/', $violation->class ?? ''))
            .('' !== $operation ? '::'.$operation : '');
    }
}
