<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Api\Metadata;

use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\UserVoter;

/**
 * User item operations are declared in each project config/api_resources YAML. Whatever their
 * security expression, a super admin User item can only be read by a super admin, as UserVoter does.
 */
final readonly class UserResourceMetadataCollectionFactory implements ResourceMetadataCollectionFactoryInterface
{
    public function __construct(
        private ResourceMetadataCollectionFactoryInterface $decorated,
    ) {
    }

    #[\Override]
    public function create(string $resourceClass): ResourceMetadataCollection
    {
        $resourceMetadataCollection = $this->decorated->create($resourceClass);
        if (!is_a($resourceClass, User::class, true)) {
            return $resourceMetadataCollection;
        }

        foreach ($resourceMetadataCollection as $index => $resource) {
            $operations = $resource->getOperations();
            if (null === $operations) {
                continue;
            }
            foreach ($operations as $name => $operation) {
                $security = $operation->getSecurity();
                // Operations without security expression are public by project choice.
                if (!$operation instanceof Get || null === $security || !$this->outputsUser($operation)) {
                    continue;
                }
                $operations->add($name, $operation->withSecurity(self::restrictToTargetUser($security)));
            }
            $resourceMetadataCollection[$index] = $resource->withOperations($operations);
        }

        return $resourceMetadataCollection;
    }

    private function outputsUser(Get $operation): bool
    {
        $outputClass = $operation->getOutput()['class'] ?? null;

        return null === $outputClass || is_a($outputClass, User::class, true);
    }

    private static function restrictToTargetUser(string $security): string
    {
        /*
         * `object == user` compares the User entity with the token user, which is not an entity
         * with JWT authentication: compare users through UserVoter instead.
         */
        $security = preg_replace(
            '/(?<![\w.])(?:object\s*===?\s*user|user\s*===?\s*object)(?![\w.(\[])/',
            \sprintf("is_granted('%s', object)", UserVoter::EDIT),
            $security
        ) ?? $security;

        return \sprintf("(%s) and (not object.isSuperAdmin() or is_granted('ROLE_SUPERADMIN'))", $security);
    }
}
