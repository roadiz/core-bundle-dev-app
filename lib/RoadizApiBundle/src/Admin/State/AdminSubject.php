<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\ResourceAccessCheckerInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\Mapping\MappingException;
use Doctrine\Persistence\ObjectManager;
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
        [$manager, $class, $type] = $this->manager($operation, $property);
        $id = self::parseId($type, $id);
        $subject = null !== $id ? $manager->find($class, $id) : null;

        return null !== $subject && $this->isGranted($operation, $property, 'security', self::DEFAULT_SECURITY, $subject) ? $subject : null;
    }

    /**
     * The subjects granted by `security` among these ids, loaded in one query, in the order of
     * the ids; unknown, malformed and refused ids are left out.
     *
     * @param list<mixed> $ids
     *
     * @return list<object>
     */
    public function findMany(Operation $operation, string $property, array $ids): array
    {
        [$manager, $class, $type] = $this->manager($operation, $property);
        $parsed = [];
        foreach ($ids as $id) {
            $id = self::parseId($type, $id);
            if (null !== $id) {
                $parsed[(string) $id] = $id;
            }
        }
        if ([] === $parsed) {
            return [];
        }
        $metadata = $manager->getClassMetadata($class);
        $subjects = array_fill_keys(array_keys($parsed), null);
        foreach ($manager->getRepository($class)->findBy([$metadata->getIdentifierFieldNames()[0] => array_values($parsed)]) as $subject) {
            if ($this->isGranted($operation, $property, 'security', self::DEFAULT_SECURITY, $subject)) {
                $subjects[(string) $this->id($subject)] = $subject;
            }
        }

        return array_values(array_filter($subjects, fn (?object $subject) => null !== $subject));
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
     * Ids typed after the Doctrine identifier of the entity class (or of an interface resolved to it): integers, or RFC
     * 4122 strings for a UUID.
     *
     * @param class-string $class
     * @param list<mixed>  $ids
     *
     * @return list<int|string>|null null when one of them is malformed
     */
    public function parseIds(string $class, array $ids): ?array
    {
        $class = $this->resolveClass($class);
        $metadata = ($this->managerRegistry->getManagerForClass($class) ?? throw new \LogicException(\sprintf('%s is not a Doctrine entity.', $class)))->getClassMetadata($class);
        $type = $metadata->getTypeOfField($metadata->getIdentifierFieldNames()[0] ?? '');
        $parsed = [];
        foreach ($ids as $id) {
            $id = self::parseId($type, $id);
            if (null === $id) {
                return null;
            }
            $parsed[] = $id instanceof Uuid ? $id->toRfc4122() : $id;
        }

        return $parsed;
    }

    /**
     * Manager, class and identifier type of the subject.
     *
     * @return array{ObjectManager, class-string, string|null}
     */
    private function manager(Operation $operation, string $property): array
    {
        $class = $this->getClass($operation, $property);
        $manager = $this->managerRegistry->getManagerForClass($class) ?? throw new \LogicException(\sprintf('%s is not a Doctrine entity.', $class));
        $metadata = $manager->getClassMetadata($class);

        return [$manager, $class, $metadata->getTypeOfField($metadata->getIdentifierFieldNames()[0] ?? '')];
    }

    /**
     * An id typed after the Doctrine identifier, null when malformed.
     */
    private static function parseId(?string $type, mixed $id): int|string|Uuid|null
    {
        return match (true) {
            \in_array($type, self::INTEGER_TYPES, true) => \is_int($id) || (\is_string($id) && ctype_digit($id)) ? (int) $id : null,
            UuidType::NAME === $type => \is_string($id) && Uuid::isValid($id) ? Uuid::fromString($id) : null,
            default => \is_string($id) && '' !== $id ? $id : null,
        };
    }

    /**
     * The entity class of the declared subject.
     *
     * @return class-string
     */
    private function getClass(Operation $operation, string $property): string
    {
        $class = $this->getConfig($operation, $property)['class'] ?? null;
        if (!\is_string($class) || !(class_exists($class) || interface_exists($class))) {
            throw new \LogicException(\sprintf('The operation "%s" must declare its subject: extraProperties.%s.class.', $operation->getName(), $property));
        }

        return $this->resolveClass($class);
    }

    /**
     * An interface or an abstract class mapped by `resolve_target_entities` (e.g. an overridable entity of a bundle)
     * resolves to its entity.
     *
     * @param class-string $class
     *
     * @return class-string
     */
    private function resolveClass(string $class): string
    {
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
