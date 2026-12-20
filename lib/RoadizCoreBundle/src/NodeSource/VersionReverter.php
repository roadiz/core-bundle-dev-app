<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\NodeSource;

use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Repository\UserLogEntryRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeTypeFieldVoter;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Restores a version of a node-source on behalf of an actor, who must be granted ROLE_ACCESS_VERSIONS, then
 * whatever NodesSourcesUpdater votes on the values that change (EDIT_CONTENT, EDIT_BASE_CONTENT for a base field…).
 *
 * The versioned values are replayed without touching the node-source, then saved by NodesSourcesUpdater as one
 * update, which creates a new version. Versioned values that cannot be edited any more (a field removed from the
 * node type, hidden, universal outside the translation where universal fields are edited, not viewable by the
 * actor, a publication date the node type does not manage) are skipped with a warning. Only the values that differ
 * from the current ones are restored, and `required` is only checked on them.
 */
final readonly class VersionReverter
{
    public function __construct(
        private UserLogEntryRepository $userLogEntryRepository,
        private NodesSourcesUpdater $nodesSourcesUpdater,
        private NodeSourceEditableFields $editableFields,
        private DecoratedNodeTypes $nodeTypes,
        private ActorAuthorizationChecker $authorizationChecker,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * The restorable values of a version, to preview it: the node-source is left untouched. Null when the version
     * does not exist.
     *
     * @throws AccessDeniedException when the actor may not access versions
     */
    public function versionInput(Actor $actor, NodesSources $source, int $version): ?NodesSourcesInput
    {
        return $this->plan($actor, $source, $version)[0];
    }

    /**
     * @throws AccessDeniedException when the actor may not access versions or make one of the changes
     */
    public function check(Actor $actor, NodesSources $source, int $version): CheckResult
    {
        [$input, $warnings] = $this->plan($actor, $source, $version);
        if (null === $input) {
            return new CheckResult(new ConstraintViolationList([
                new ConstraintViolation($this->translator->trans('This version does not exist.', [], 'validators'), 'This version does not exist.', [], $source, 'version', $version),
            ]));
        }
        $result = $this->nodesSourcesUpdater->check($actor, $source, $input);

        return new CheckResult($result->violations, $result->changes, [...$warnings, ...$result->warnings]);
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not access versions or make one of the changes
     * @throws ValidationFailedException when the version does not exist or a restored value is invalid
     */
    public function revert(Actor $actor, NodesSources $source, int $version): NodesSources
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->check($actor, $source, $version)->throwIfInvalid($version);
        [$input] = $this->plan($actor, $source, $version);
        \assert(null !== $input);

        return $this->nodesSourcesUpdater->update($actor, $source, $input);
    }

    /**
     * @return array{NodesSourcesInput|null, list<string>} the restorable values, null without such version, and
     *                                                     a warning for each value skipped
     */
    private function plan(Actor $actor, NodesSources $source, int $version): array
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, 'ROLE_ACCESS_VERSIONS');
        $state = $this->userLogEntryRepository->findVersionState($source, (string) $source->getId(), $version);
        if (null === $state) {
            return [null, []];
        }
        $nodeType = $this->nodeTypes->get($source->getNodeTypeName())
            ?? throw new \LogicException(sprintf('Node type "%s" does not exist.', $source->getNodeTypeName()));

        // Versioned properties are named after the node-type field variable names.
        $fields = [];
        foreach ($this->editableFields->fields($source, $nodeType) as $field) {
            $fields[$field->getVarName()] = $field;
        }
        $values = [];
        $warnings = [];
        foreach ($state[1] as $property => $value) {
            $property = (string) $property;
            // Only changed values are restored: `required` is not checked on the fields left as they are.
            if (self::isSame($value, self::current($source, $property))) {
                continue;
            }
            $field = $fields[$property] ?? null;
            $restorable = match (true) {
                'publishedAt' === $property => $nodeType->isPublishable(),
                'unpublishedAt' === $property => $nodeType->isUnpublishable(),
                \in_array($property, NodesSourcesInput::BASE_FIELDS, true) => true,
                null !== $field => $this->authorizationChecker->isGranted($actor, NodeTypeFieldVoter::VIEW, $field),
                default => false,
            };
            if (!$restorable) {
                $warnings[] = $this->translator->trans('node_source.field.%field%.is.not.edited.and.ignored', [
                    '%field%' => $field?->getName() ?? $property,
                ]);
                continue;
            }
            $values[$field?->getName() ?? $property] = $value;
        }

        return [new NodesSourcesInput($values, requiredOnSentFieldsOnly: true), $warnings];
    }

    /**
     * The value of a versioned property on the node-source, null when it has no getter any more.
     */
    private static function current(NodesSources $source, string $property): mixed
    {
        foreach (['get', 'is'] as $prefix) {
            if (method_exists($source, $getter = $prefix.ucfirst($property))) {
                return $source->{$getter}();
            }
        }

        return null;
    }

    /**
     * Strict for scalars (0 and null differ), to the second for dates (a version keeps the microseconds the database
     * drops), by value for other objects; null and '' are both empty.
     */
    private static function isSame(mixed $value, mixed $current): bool
    {
        if (\in_array($value, [null, ''], true) && \in_array($current, [null, ''], true)) {
            return true;
        }
        if ($value instanceof \DateTimeInterface && $current instanceof \DateTimeInterface) {
            return $value->getTimestamp() === $current->getTimestamp();
        }
        if (\is_object($value) || \is_object($current)) {
            return $value == $current;
        }

        return $value === $current;
    }
}
