<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Node;

use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;
use RZ\Roadiz\CoreBundle\Entity\StackType;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Node-types allowed and proposed for the children of a node.
 *
 * Allowed: the `allowedChildren` of the parent node-type (NodeType::getAllowedChildren(), null for no rule) plus the
 * parent stack types. The root has no rule. Proposed: the defaults of the `children-nodes` fields of the parent
 * node-type plus the parent stack types (a parent proposing nothing proposes everything), a hint only, the same
 * union as the admin API ProposedChildTypes.
 */
final readonly class ChildTypePolicy
{
    public const string NOT_ALLOWED_ERROR = 'node_type_not_allowed_under_parent';
    private const string MESSAGE = 'The "{{ type }}" node type is not allowed under the parent node.';

    public function __construct(
        private DecoratedNodeTypes $nodeTypes,
        private TranslatorInterface $translator,
    ) {
    }

    public function isAllowed(?Node $parent, string $nodeTypeName): bool
    {
        if (null === $parent) {
            return true;
        }

        return $this->isAllowedByNodeType($parent->getNodeTypeName(), $nodeTypeName)
            || $parent->getStackTypes()->exists(fn (int $key, StackType $stackType) => $stackType->getNodeTypeName() === $nodeTypeName);
    }

    /**
     * Whether the `allowedChildren` of the parent node-type allow the node-type, the stack types of a parent node
     * aside (they are allowed too).
     */
    public function isAllowedByNodeType(string $parentNodeTypeName, string $nodeTypeName): bool
    {
        $allowed = $this->nodeTypes->get($parentNodeTypeName)?->getAllowedChildren();

        return null === $allowed || \in_array($nodeTypeName, $allowed, true);
    }

    /**
     * @param mixed  $root the validated value (an input or the node)
     * @param string $path the property path of the violation
     */
    public function violation(?Node $parent, string $nodeTypeName, mixed $root, string $path): ?ConstraintViolation
    {
        if ($this->isAllowed($parent, $nodeTypeName)) {
            return null;
        }
        $parameters = ['{{ type }}' => $nodeTypeName];

        return new ConstraintViolation(
            $this->translator->trans(self::MESSAGE, $parameters, 'validators'),
            self::MESSAGE,
            $parameters,
            $root,
            $path,
            $nodeTypeName,
            code: self::NOT_ALLOWED_ERROR,
        );
    }

    public function isProposed(Node $parent, string $nodeTypeName): bool
    {
        $proposed = [];
        /** @var NodeTypeField $field */
        foreach ($this->nodeTypes->get($parent->getNodeTypeName())?->getFields() ?? [] as $field) {
            if ($field->isChildrenNodes()) {
                $proposed = [...$proposed, ...$field->getDefaultValuesAsArray()];
            }
        }
        foreach ($parent->getStackTypes() as $stackType) {
            $proposed[] = $stackType->getNodeTypeName();
        }

        return [] === $proposed || \in_array($nodeTypeName, $proposed, true);
    }
}
