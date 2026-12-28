<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Importer;

use RZ\Roadiz\CoreBundle\Attribute\AttributeManager;
use RZ\Roadiz\CoreBundle\Entity\Attribute;
use RZ\Roadiz\CoreBundle\Security\Actor;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Imports a JSON file of attributes with AttributeManager, as the system actor (e.g. on app:install).
 */
final readonly class AttributeImporter implements EntityImporterInterface
{
    public function __construct(private AttributeManager $attributeManager)
    {
    }

    #[\Override]
    public function supports(string $entityClass): bool
    {
        return Attribute::class === $entityClass;
    }

    /**
     * @throws ValidationFailedException when the file or one of its attributes is invalid: nothing is imported
     */
    #[\Override]
    public function import(string $serializedData): bool
    {
        $this->attributeManager->import(Actor::system(), $serializedData);

        return true;
    }
}
