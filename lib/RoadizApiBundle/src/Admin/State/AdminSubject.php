<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\ResourceAccessCheckerInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\Mapping\MappingException;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\AbstractUid;
use Symfony\Component\Uid\Uuid;

/**
 * Subject of an entity behaviour operation (`/api/admin/{resource}/{id}/{behaviour}`: usage,
 * logs, versions, translations). The operation declares the extra property
 * `<property>: {class: <entity class or resolved interface>, security: <expression>, …}`: the subject is loaded by its
 * id, typed after its Doctrine identifier (digits for an integer id, an RFC 4122 string for a
 * UUID), and must be granted by `security` (default `is_granted('READ', object)`, `object` being
 * the entity). Other expressions of the same property (e.g. the 403 step) are checked with
 * isGranted().
 */
final readonly class AdminSubject
{
    public const string DEFAULT_SECURITY = "is_granted('READ', object)";
    private const array INTEGER_TYPES = [Types::INTEGER, Types::SMALLINT, Types::BIGINT];

    public function __construct(
        private ManagerRegistry $managerRegistry,
        private ResourceAccessCheckerInterface $resourceAccessChecker,
    ) {
    }

    /**
     * The subject granted by `security`, null when unknown or refused (404 for the caller).
     */
    public function find(Operation $operation, string $property, mixed $id): ?object
    {
        $class = $this->getClass($operation, $property);
        $manager = $this->managerRegistry->getManagerForClass($class) ?? throw new \LogicException(\sprintf('%s is not a Doctrine entity.', $class));
        $metadata = $manager->getClassMetadata($class);
        $type = $metadata->getTypeOfField($metadata->getIdentifierFieldNames()[0] ?? '');
        $id = match (true) {
            \in_array($type, self::INTEGER_TYPES, true) => \is_int($id) || (\is_string($id) && ctype_digit($id)) ? (int) $id : null,
            UuidType::NAME === $type => \is_string($id) && Uuid::isValid($id) ? Uuid::fromString($id) : null,
            default => \is_string($id) && '' !== $id ? $id : null,
        };
        $subject = null !== $id ? $manager->find($class, $id) : null;

        return null !== $subject && $this->isGranted($operation, $property, 'security', self::DEFAULT_SECURITY, $subject) ? $subject : null;
    }

    /**
     * Whether the expression `<property>.<key>` (else `$default`) grants the subject.
     */
    public function isGranted(Operation $operation, string $property, string $key, string $default, object $subject): bool
    {
        $expression = $this->getConfig($operation, $property)[$key] ?? $default;
        if (!\is_string($expression)) {
            throw new \LogicException(\sprintf('The operation "%s" declares a non-string extraProperties.%s.%s.', $operation->getName(), $property, $key));
        }

        return $this->resourceAccessChecker->isGranted($this->getClass($operation, $property), $expression, ['object' => $subject]);
    }

    /**
     * Id of the subject: an integer, or a string as the log handler and Gedmo store it (RFC 4122
     * for a UUID).
     */
    public function id(object $subject): int|string
    {
        $values = $this->managerRegistry->getManagerForClass($subject::class)?->getClassMetadata($subject::class)->getIdentifierValues($subject) ?? [];
        $id = reset($values);

        return match (true) {
            \is_int($id), \is_string($id) => $id,
            $id instanceof AbstractUid => (string) $id,
            default => throw new \LogicException(\sprintf('%s has no single scalar or UID identifier.', $subject::class)),
        };
    }

    /**
     * The entity class of the declared subject: an interface or an abstract class mapped by
     * `resolve_target_entities` (e.g. an overridable entity of a bundle) resolves to its entity.
     *
     * @return class-string
     */
    private function getClass(Operation $operation, string $property): string
    {
        $class = $this->getConfig($operation, $property)['class'] ?? null;
        if (!\is_string($class) || !(class_exists($class) || interface_exists($class))) {
            throw new \LogicException(\sprintf('The operation "%s" must declare its subject: extraProperties.%s.class.', $operation->getName(), $property));
        }
        if (null !== $this->managerRegistry->getManagerForClass($class)) {
            return $class;
        }
        try {
            // ResolveTargetEntityListener answers the metadata of the target entity.
            return $this->managerRegistry->getManager()->getClassMetadata($class)->getName();
        } catch (MappingException) {
            return $class;
        }
    }

    /**
     * @return array<mixed>
     */
    private function getConfig(Operation $operation, string $property): array
    {
        $config = $operation->getExtraProperties()[$property] ?? null;

        return \is_array($config) ? $config : [];
    }
}
