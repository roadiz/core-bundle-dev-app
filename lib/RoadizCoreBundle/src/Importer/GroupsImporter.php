<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Importer;

use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\User\UserGroupManager;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Imports groups with UserGroupManager, as the system (installation fixtures).
 */
final readonly class GroupsImporter implements EntityImporterInterface
{
    public function __construct(private UserGroupManager $userGroupManager)
    {
    }

    #[\Override]
    public function supports(string $entityClass): bool
    {
        return Group::class === $entityClass;
    }

    /**
     * What import() skips, to show before running it.
     *
     * @return list<string> translated messages
     */
    public function getWarnings(string $serializedData): array
    {
        return $this->userGroupManager->checkImport(Actor::system(), $serializedData)->warnings;
    }

    /**
     * @throws ValidationFailedException when the file or one of its groups is invalid: nothing is imported
     */
    #[\Override]
    public function import(string $serializedData): bool
    {
        $this->userGroupManager->import(Actor::system(), $serializedData);

        return true;
    }
}
