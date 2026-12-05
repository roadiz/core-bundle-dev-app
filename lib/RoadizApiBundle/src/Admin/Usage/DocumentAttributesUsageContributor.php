<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Usage;

use RZ\Roadiz\CoreBundle\Entity\AttributeDocuments;
use RZ\Roadiz\CoreBundle\Entity\Document;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `attributes` usage group of a document: attributes holding it, with ROLE_ACCESS_ATTRIBUTES
 * (empty otherwise), as `{id, label}` (attribute code) sorted by id.
 */
final readonly class DocumentAttributesUsageContributor implements AdminUsageContributorInterface
{
    public function __construct(
        private AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    #[\Override]
    public function supports(object $subject): bool
    {
        return $subject instanceof Document;
    }

    #[\Override]
    public function getKey(): string
    {
        return 'attributes';
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Attributes';
    }

    #[\Override]
    public function getUsage(object $subject, int $offset, int $limit): array
    {
        \assert($subject instanceof Document);
        if (!$this->authorizationChecker->isGranted('ROLE_ACCESS_ATTRIBUTES')) {
            return [[], 0];
        }

        // ponytail: loaded in memory, a document is held by few attributes.
        $attributes = [];
        foreach ($subject->getAttributeDocuments() as $usage) {
            if ($usage instanceof AttributeDocuments) {
                $attribute = $usage->getAttribute();
                $attributes[(int) $attribute->getId()] = ['id' => $attribute->getId(), 'label' => $attribute->getCode()];
            }
        }
        ksort($attributes);

        return [\array_slice(array_values($attributes), $offset, $limit), \count($attributes)];
    }
}
