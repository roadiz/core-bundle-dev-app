<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Listing;

use ApiPlatform\Metadata\Operation;
use Symfony\Contracts\Service\ServiceProviderInterface;

/**
 * Administration listings by (resource class, operation), built by AdminListingPass, which
 * refuses two listings with the same pair.
 *
 * @experimental the contract may still change
 */
final readonly class AdminListingRegistry
{
    /**
     * Extra property of an admin collection operation served by a listing:
     * `roadiz_api.listing: {class: <FQCN>, operation: <variant>}` (`operation` omitted for the main
     * collection).
     */
    public const string EXTRA_PROPERTY = 'roadiz_api.listing';

    /**
     * @param ServiceProviderInterface<AdminListingInterface> $listings indexed by key()
     */
    public function __construct(
        private ServiceProviderInterface $listings,
    ) {
    }

    public static function key(string $resourceClass, ?string $operation): string
    {
        return null === $operation ? $resourceClass : $resourceClass.'::'.$operation;
    }

    public function get(string $resourceClass, ?string $operation = null): ?AdminListingInterface
    {
        $key = self::key($resourceClass, $operation);

        return $this->listings->has($key) ? $this->listings->get($key) : null;
    }

    /**
     * @return array<string, AdminListingInterface> every listing by key(), sorted by key
     */
    public function all(): array
    {
        $keys = array_keys($this->listings->getProvidedServices());
        sort($keys, \SORT_STRING);

        return array_combine($keys, array_map($this->listings->get(...), $keys));
    }

    /**
     * Listing declared by an admin collection operation (see EXTRA_PROPERTY).
     *
     * @throws \LogicException when the operation declares no registered listing
     */
    public function forOperation(Operation $operation): AdminListingInterface
    {
        [$class, $variant] = self::declared($operation)
            ?? throw new \LogicException(\sprintf('Operation "%s" declares no extraProperties.%s.class.', $operation->getName(), self::EXTRA_PROPERTY));

        return $this->get($class, $variant) ?? throw new \LogicException(\sprintf('No admin listing is registered for "%s".', self::key($class, $variant)));
    }

    /**
     * (resource class, operation) of the listing an operation declares (see EXTRA_PROPERTY), null when it declares none.
     *
     * @return array{string, ?string}|null
     */
    public static function declared(Operation $operation): ?array
    {
        $declared = $operation->getExtraProperties()[self::EXTRA_PROPERTY] ?? null;
        $class = \is_array($declared) ? $declared['class'] ?? null : null;
        $variant = \is_array($declared) ? $declared['operation'] ?? null : null;

        return \is_string($class) && (null === $variant || \is_string($variant)) ? [$class, $variant] : null;
    }
}
