<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Extension;

use RZ\Roadiz\CoreBundle\Security\Actor;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The AdminExtensionInterface services, as listed by `/api/admin/me` and `/api/admin/capabilities`.
 *
 * @internal
 */
final readonly class AdminExtensions
{
    /**
     * @param iterable<AdminExtensionInterface> $extensions
     */
    public function __construct(
        #[AutowireIterator(AdminExtensionInterface::class)]
        private iterable $extensions,
    ) {
    }

    /**
     * Extensions sorted by name, each with the entities the actor may create (empty when
     * $creatable is false, e.g. for a read-only token).
     *
     * @return list<array{name: string, version: string, creatable: list<string>}>
     */
    public function describe(Actor $actor, bool $creatable): array
    {
        $described = [];
        foreach ($this->extensions as $extension) {
            $name = $extension->getName();
            if (isset($described[$name])) {
                throw new \LogicException(\sprintf('Two admin extensions are named "%s": an extension name is unique.', $name));
            }
            $entities = $creatable ? array_unique($extension->getCreatableEntities($actor)) : [];
            sort($entities);
            $described[$name] = ['name' => $name, 'version' => $extension->getVersion(), 'creatable' => $entities];
        }
        ksort($described);

        return array_values($described);
    }
}
