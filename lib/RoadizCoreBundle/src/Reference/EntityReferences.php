<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Reference;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\MappingException as ORMMappingException;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\Mapping\MappingException;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * References declared by every EntityReferenceProviderInterface, checked against Doctrine
 * metadata, without duplicates, in declaration order.
 */
final readonly class EntityReferences
{
    /**
     * @param iterable<EntityReferenceProviderInterface> $providers
     */
    public function __construct(
        #[AutowireIterator(EntityReferenceProviderInterface::TAG)]
        private iterable $providers,
        private ManagerRegistry $managerRegistry,
    ) {
    }

    /**
     * @return list<EntityReference>
     *
     * @throws \LogicException when a declaration is not an association of a Doctrine entity
     */
    public function all(): array
    {
        $references = [];
        foreach ($this->providers as $provider) {
            foreach ($provider->getEntityReferences() as $class => $associations) {
                foreach ((array) $associations as $association) {
                    $reference = $this->resolve($provider, $class, $association);
                    $references[$reference->source.'::'.$reference->association] = $reference;
                }
            }
        }

        return array_values($references);
    }

    /**
     * References to entities of `$class`: their association targets `$class`, one of its parents
     * or interfaces (an entity of `$class` may be referenced), or one of its subclasses (the
     * referenced entities are entities of `$class`).
     *
     * @param class-string $class an entity class, a Doctrine proxy class or a resolved interface
     *
     * @return list<EntityReference>
     */
    public function forTarget(string $class): array
    {
        $class = $this->metadata($class)?->getName() ?? $class;

        return array_values(array_filter(
            $this->all(),
            fn (EntityReference $reference) => is_a($class, $reference->target, true) || is_a($reference->target, $class, true),
        ));
    }

    /**
     * @param class-string $class
     */
    private function resolve(EntityReferenceProviderInterface $provider, string $class, string $association): EntityReference
    {
        $metadata = $this->metadata($class);
        if (null === $metadata) {
            throw new \LogicException(\sprintf('%s declares an entity reference on "%s", which is not a Doctrine entity.', $provider::class, $class));
        }
        if (!$metadata->hasAssociation($association)) {
            throw new \LogicException(\sprintf('%s declares an entity reference on "%s::$%s", which is not an association.', $provider::class, $class, $association));
        }
        /** @var class-string $target */
        $target = $metadata->getAssociationTargetClass($association);

        return new EntityReference($metadata->getName(), $association, $target);
    }

    /**
     * Metadata of an entity (an interface is resolved by `resolve_target_entities`), null for
     * anything else.
     *
     * @param class-string $class
     *
     * @return ClassMetadata<object>|null
     */
    private function metadata(string $class): ?ClassMetadata
    {
        if (!class_exists($class) && !interface_exists($class)) {
            return null;
        }
        // An interface has no manager of its own: the default one resolves it.
        $manager = $this->managerRegistry->getManagerForClass($class) ?? $this->managerRegistry->getManager();
        if (!$manager instanceof EntityManagerInterface) {
            return null;
        }
        try {
            $metadata = $manager->getClassMetadata($class);
        } catch (MappingException|ORMMappingException) {
            return null;
        }

        return $metadata->isMappedSuperclass || $metadata->isEmbeddedClass ? null : $metadata;
    }
}
