<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\NodeTypeDecorator;
use RZ\Roadiz\CoreBundle\Enum\NodeTypeDecoratorProperty;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Body of `POST /api/admin/node_type_decorators` (NodeTypeDecoratorManager::create, which validates the values as the
 * back-office form).
 *
 * @internal
 */
final class AdminNodeTypeDecoratorInput
{
    public function __construct(
        /** `NodeTypeName.fieldName` for a field property, `NodeTypeName.` for a node-type property. */
        public string $path = '',
        /** The overridden property (NodeTypeDecoratorProperty). */
        public string $property = '',
        /** A string, an integer or a boolean, as the property types it. */
        public int|string|bool|null $value = null,
    ) {
    }

    /**
     * The decorator to create, not persisted: the subject of the CREATE vote.
     */
    #[Ignore]
    public function getEntity(): NodeTypeDecorator
    {
        return new NodeTypeDecorator($this->path, NodeTypeDecoratorProperty::tryFrom($this->property) ?? NodeTypeDecoratorProperty::NODE_TYPE_DESCRIPTION, null);
    }
}
