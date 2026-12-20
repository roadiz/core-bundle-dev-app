<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Admin;

use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceNameCollectionFactoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\Mapping\MappingException;
use Gedmo\Loggable\LoggableListener;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminResourceInterface;
use RZ\Roadiz\ApiBundle\Admin\State\AdminLogProvider;
use RZ\Roadiz\ApiBundle\Admin\State\AdminVersionProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * History coverage of the administration surface: every Gedmo loggable entity has its versions
 * (`/admin/{resource}/{id}/versions`), and every admin item of an entity (`/admin/{resource}/{id}`)
 * has its logs (`/admin/{resource}/{id}/logs`).
 */
final class AdminHistoryCoverageTest extends KernelTestCase
{
    /**
     * Admin items of an entity without logs: item URI template => reason.
     *
     * @var array<string, string>
     */
    private const array LOGS_EXEMPTIONS = [
        '/admin/me/tokens/{id}' => 'personal tokens of the current user: never logged (their issue is notified by email)',
        '/admin/me/inbox/{id}' => 'inbox entries of the current user: personal read state, raised and resolved by producers, never logged',
        '/admin/views/{id}' => 'saved views: listing settings of their owner, like preferences, not content',
    ];

    public function testEveryLoggableEntityHasVersions(): void
    {
        $versioned = [];
        foreach ($this->adminOperations() as $operation) {
            $class = $operation->getExtraProperties()[AdminVersionProvider::EXTRA_PROPERTY]['class'] ?? null;
            if ($operation instanceof GetCollection && \is_string($class)) {
                $versioned[] = $class;
            }
        }

        $em = static::getContainer()->get(EntityManagerInterface::class);
        $listener = static::getContainer()->get(LoggableListener::class);
        $missing = [];
        $loggable = 0;
        foreach ($em->getMetadataFactory()->getAllMetadata() as $metadata) {
            if ($metadata->isMappedSuperclass || $metadata->isEmbeddedClass || true !== ($listener->getConfiguration($em, $metadata->getName())['loggable'] ?? null)) {
                continue;
            }
            ++$loggable;
            // A parent class covers its children (NodesSources covers the NS* classes).
            if ([] === array_filter($versioned, fn (string $class) => is_a($metadata->getName(), $class, true))) {
                $missing[] = $metadata->getName();
            }
        }

        self::assertGreaterThan(4, $loggable);
        self::assertSame([], $missing, 'Gedmo loggable entities without a versions collection (roadiz_api.versions.class).');
    }

    public function testEveryEntityItemHasLogs(): void
    {
        $items = [];
        $logs = [];
        $em = static::getContainer()->get(EntityManagerInterface::class);
        foreach ($this->adminOperations() as $resourceClass => $operation) {
            $uriTemplate = preg_replace('#\{\._format\}$#', '', $operation->getUriTemplate() ?? '') ?? '';
            if (\is_array($operation->getExtraProperties()[AdminLogProvider::EXTRA_PROPERTY] ?? null)) {
                $logs[] = $uriTemplate;
            }
            if (Get::class !== $operation::class || 1 !== preg_match('#^/admin/.+/\{id\}$#', $uriTemplate) || !is_a($resourceClass, AdminResourceInterface::class, true)) {
                continue;
            }
            $entity = (new \ReflectionMethod($resourceClass, 'getEntity'))->getReturnType();
            // An interface mapped by resolve_target_entities is an entity too.
            if ($entity instanceof \ReflectionNamedType && $this->isEntity($em, $entity->getName())) {
                $items[] = $uriTemplate;
            }
        }

        self::assertContains('/admin/nodes/{id}', $items);
        self::assertSame([], array_values(array_diff(array_keys(self::LOGS_EXEMPTIONS), $items)), 'Obsolete logs exemptions.');
        self::assertSame(
            [],
            array_values(array_filter($items, fn (string $item) => !isset(self::LOGS_EXEMPTIONS[$item]) && !\in_array($item.'/logs', $logs, true))),
            'Admin items of an entity without a logs operation (AdminLog served by AdminLogProvider).',
        );
    }

    private function isEntity(EntityManagerInterface $em, string $class): bool
    {
        if (!class_exists($class) && !interface_exists($class)) {
            return false;
        }
        try {
            $em->getClassMetadata($class);

            return true;
        } catch (MappingException) {
            return false;
        }
    }

    /**
     * @return iterable<class-string, HttpOperation> admin operations by resource class
     */
    private function adminOperations(): iterable
    {
        $names = static::getContainer()->get(ResourceNameCollectionFactoryInterface::class);
        $metadata = static::getContainer()->get(ResourceMetadataCollectionFactoryInterface::class);
        foreach ($names->create() as $resourceClass) {
            foreach ($metadata->create($resourceClass) as $resource) {
                foreach ($resource->getOperations() ?? [] as $operation) {
                    if ($operation instanceof HttpOperation && true === ($operation->getExtraProperties()['roadiz_api.admin'] ?? null)) {
                        yield $resourceClass => $operation;
                    }
                }
            }
        }
    }
}
