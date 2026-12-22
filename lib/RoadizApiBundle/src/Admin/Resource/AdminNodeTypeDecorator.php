<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\NodeTypeDecorator;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * A node-type decorator (`/api/admin/node_type_decorators`): a node-type or field property overridden without
 * changing the node-type files, applied by `/api/admin/node_types`.
 *
 * @internal
 */
final readonly class AdminNodeTypeDecorator implements AdminResourceInterface
{
    public function __construct(
        private NodeTypeDecorator $decorator,
        public int $id,
        /** `NodeTypeName.fieldName` for a field property, `NodeTypeName.` for a node-type property. */
        public string $path,
        /** The overridden property (NodeTypeDecoratorProperty). */
        public string $property,
        /** A string, an integer or a boolean, as the property types it; null when unset. */
        public int|string|bool|null $value,
    ) {
    }

    public static function fromEntity(NodeTypeDecorator $decorator): self
    {
        return new self(
            $decorator,
            $decorator->getId() ?? throw new \LogicException('Only persisted node-type decorators are exposed.'),
            $decorator->getPath(),
            $decorator->getProperty()->value,
            $decorator->getValue(),
        );
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): NodeTypeDecorator
    {
        return $this->decorator;
    }
}
