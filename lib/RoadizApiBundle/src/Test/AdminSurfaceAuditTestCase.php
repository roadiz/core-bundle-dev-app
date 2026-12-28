<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Test;

use RZ\Roadiz\ApiBundle\Admin\Audit\AdminSurfaceAuditor;
use RZ\Roadiz\ApiBundle\Admin\Audit\AdminSurfaceViolation;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Runs the audit of the administration surface (AdminSurfaceAuditor) in the test suite of a bundle or
 * project, on its own resources, routes and entities only (getAuditedNamespaces()).
 *
 * The kernel is the usual one of KernelTestCase (`KERNEL_CLASS`, or getKernelClass()), with the
 * administration surface enabled. Requires phpunit/phpunit in the dev dependencies.
 */
abstract class AdminSurfaceAuditTestCase extends KernelTestCase
{
    /**
     * Class name prefixes of the audited resources, route classes (API Platform resource or controller) and
     * entities, e.g. `['Acme\EventsBundle\']`. An empty prefix audits every class, and routes without class.
     *
     * @return list<string>
     */
    abstract protected static function getAuditedNamespaces(): array;

    public function testAdminSurfaceHasNoViolation(): void
    {
        self::assertTrue(
            static::getContainer()->getParameter('roadiz_api.admin.enabled'),
            'The test kernel must enable the administration surface (roadiz_api.admin.enabled).'
        );

        self::assertSame([], array_map(
            fn (AdminSurfaceViolation $violation) => $violation->message,
            array_values(array_filter($this->getViolations(), $this->isAudited(...)))
        ));
    }

    protected function isAudited(AdminSurfaceViolation $violation): bool
    {
        foreach (static::getAuditedNamespaces() as $namespace) {
            if ('' === $namespace || (null !== $violation->class && str_starts_with($violation->class, $namespace))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every violation of the kernel, whatever its class.
     *
     * @return list<AdminSurfaceViolation>
     */
    protected function getViolations(): array
    {
        $auditor = static::getContainer()->get(AdminSurfaceAuditor::class);
        self::assertInstanceOf(AdminSurfaceAuditor::class, $auditor);

        return $auditor->audit();
    }
}
