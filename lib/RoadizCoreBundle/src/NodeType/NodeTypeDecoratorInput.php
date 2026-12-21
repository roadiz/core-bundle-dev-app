<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\NodeType;

use RZ\Roadiz\CoreBundle\Entity\NodeTypeDecorator;
use RZ\Roadiz\CoreBundle\Enum\NodeTypeDecoratorProperty;

/**
 * The values of a node-type decorator to create or update.
 *
 * The path is "nodeTypeName.fieldName" for a field property, "nodeTypeName." for a node-type property. The value is a
 * string, an integer or a boolean, as its property (NodeTypeDecoratorProperty) types it.
 */
final class NodeTypeDecoratorInput
{
    public function __construct(
        public string $path = '',
        public NodeTypeDecoratorProperty $property = NodeTypeDecoratorProperty::NODE_TYPE_DESCRIPTION,
        public int|string|bool|null $value = null,
    ) {
    }

    public static function fromNodeTypeDecorator(NodeTypeDecorator $decorator): self
    {
        return new self($decorator->getPath(), $decorator->getProperty(), $decorator->getValue());
    }
}
