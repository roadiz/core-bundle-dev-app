<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\NodeType;

use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\DeferredEffects;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Effect\UniqueViolations;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeDecorator;
use RZ\Roadiz\CoreBundle\Enum\NodeTypeDecoratorProperty;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeTypeDecoratorVoter;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Creates, updates and deletes node-type decorators on behalf of an actor.
 *
 * Votes NodeTypeDecoratorVoter (CREATE on the new decorator, EDIT on the decorator before and after the change,
 * DELETE). The path names an existing node-type and, for a field property, one of its fields; the value is typed by
 * the property (a string of at most 255 characters, a hexadecimal colour, an integer or a boolean), as the back-office
 * form does. A stored path is only checked when it changes, a stored value when it or the property changes. Changes
 * are saved in one transaction and DecoratedNodeTypes is read again: later reads of the same request see them.
 */
final readonly class NodeTypeDecoratorManager
{
    public function __construct(
        private ValidatorInterface $validator,
        private ManagerRegistry $managerRegistry,
        private ActorAuthorizationChecker $authorizationChecker,
        private TransactionRunner $transactionRunner,
        private DeferredEffects $deferredEffects,
        private NodeTypes $nodeTypes,
        private DecoratedNodeTypes $decoratedNodeTypes,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @throws AccessDeniedException when the actor may not create the decorator
     */
    public function checkCreate(Actor $actor, NodeTypeDecoratorInput $input): CheckResult
    {
        return $this->plan($actor, null, $input)[0];
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not create the decorator
     * @throws ValidationFailedException when the path, the property or the value is invalid
     */
    public function create(Actor $actor, NodeTypeDecoratorInput $input): NodeTypeDecorator
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        [$result, $decorator] = $this->plan($actor, null, $input);
        $result->throwIfInvalid($input);

        return $this->transactionRunner->run(function () use ($actor, $decorator): NodeTypeDecorator {
            $this->manager()->persist($decorator);
            $this->flush();
            $this->log($actor, 'nodeTypeDecorator.%item%.created', $decorator);

            return $decorator;
        });
    }

    /**
     * @throws AccessDeniedException when the actor may not change the decorator
     */
    public function checkUpdate(Actor $actor, NodeTypeDecorator $decorator, NodeTypeDecoratorInput $input): CheckResult
    {
        return $this->plan($actor, $decorator, $input)[0];
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not change the decorator
     * @throws ValidationFailedException when the path, the property or the value is invalid
     */
    public function update(Actor $actor, NodeTypeDecorator $decorator, NodeTypeDecoratorInput $input): NodeTypeDecorator
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        [$result] = $this->plan($actor, $decorator, $input);
        $result->throwIfInvalid($input);
        if ([] === $result->changes) {
            return $decorator;
        }

        return $this->transactionRunner->run(function () use ($actor, $decorator, $input): NodeTypeDecorator {
            self::apply($decorator, $input);
            $this->flush();
            $this->log($actor, 'nodeTypeDecorator.%item%.updated', $decorator);

            return $decorator;
        });
    }

    /**
     * @throws AccessDeniedException when the actor may not delete the decorator
     */
    public function checkDelete(Actor $actor, NodeTypeDecorator $decorator): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeTypeDecoratorVoter::DELETE, $decorator);

        return new CheckResult(changes: [
            self::path($decorator).'path' => ['from' => $decorator->getPath(), 'to' => null],
        ]);
    }

    /**
     * @throws ReadOnlyActorException when the actor is read-only
     * @throws AccessDeniedException  when the actor may not delete the decorator
     */
    public function delete(Actor $actor, NodeTypeDecorator $decorator): void
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkDelete($actor, $decorator);

        $this->transactionRunner->run(function () use ($actor, $decorator): void {
            $this->log($actor, 'nodeTypeDecorator.%item%.deleted', $decorator);
            $this->manager()->remove($decorator);
            $this->flush();
        });
    }

    /**
     * @return array{CheckResult, NodeTypeDecorator} the check result and the detached decorator holding the new values
     */
    private function plan(Actor $actor, ?NodeTypeDecorator $decorator, NodeTypeDecoratorInput $input): array
    {
        $copy = self::apply(new NodeTypeDecorator($input->path, $input->property, null), $input);
        if (null === $decorator) {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeTypeDecoratorVoter::CREATE, $copy);
        } else {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeTypeDecoratorVoter::EDIT, $decorator);
            $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeTypeDecoratorVoter::EDIT, $copy);
        }

        $pathChanged = $input->path !== $decorator?->getPath();
        $propertyChanged = $input->property !== $decorator?->getProperty();
        $violations = new ConstraintViolationList();
        if ($pathChanged || $propertyChanged) {
            $violations->addAll($this->pathViolations($copy, $pathChanged));
            $violations->addAll(UniqueViolations::withoutOwnDuplicates($this->validator->validate($copy), $decorator));
        }
        if ($propertyChanged || $input->value !== $decorator?->getValue()) {
            $violations->addAll($this->validator->startContext()->atPath('value')
                ->validate($input->value, self::valueConstraints($input->property))
                ->getViolations());
        }

        $from = null !== $decorator ? self::values($decorator) : [];
        $changes = [];
        foreach (self::values($copy) as $field => $to) {
            if (($from[$field] ?? null) !== $to) {
                $changes[self::path($decorator).$field] = ['from' => $from[$field] ?? null, 'to' => $to];
            }
        }

        return [new CheckResult($violations, $changes), $copy];
    }

    /**
     * The path names an existing node-type (when it changes) and a field for a field property, none for a node-type
     * property.
     */
    private function pathViolations(NodeTypeDecorator $copy, bool $pathChanged): ConstraintViolationList
    {
        $violations = new ConstraintViolationList();
        $parts = explode('.', $copy->getPath());
        if (2 !== \count($parts) || '' === $parts[0]) {
            $violations->add($this->violation($copy, 'node_type_decorator.path.invalid', 'path', $copy->getPath()));

            return $violations;
        }
        [$nodeTypeName, $fieldName] = $parts;
        if ($pathChanged) {
            $nodeType = $this->nodeTypes->get($nodeTypeName);
            if (!$nodeType instanceof NodeType || $nodeType->getName() !== $nodeTypeName) {
                $violations->add($this->violation($copy, 'This node type does not exist.', 'path', $copy->getPath()));
            } elseif ('' !== $fieldName && null === $nodeType->getFieldByName($fieldName)) {
                $violations->add($this->violation($copy, 'node_type_decorator.field.not_found', 'path', $copy->getPath()));
            }
        }
        $property = $copy->getProperty();
        if ($property->isNodeTypeProperty() && '' !== $fieldName) {
            $violations->add($this->violation($copy, 'node_type_decorator.property.needs_node_type', 'property', $property->value));
        } elseif (!$property->isNodeTypeProperty() && '' === $fieldName) {
            $violations->add($this->violation($copy, 'node_type_decorator.property.needs_field', 'property', $property->value));
        }

        return $violations;
    }

    /**
     * @return list<Constraint> the constraints of the back-office field of the property
     */
    private static function valueConstraints(NodeTypeDecoratorProperty $property): array
    {
        return match (true) {
            $property->isBooleanType() => [new Assert\NotNull(), new Assert\Type('bool')],
            $property->isIntegerType() => [new Assert\Type('int')],
            NodeTypeDecoratorProperty::NODE_TYPE_COLOR === $property => [new Assert\Type('string'), new Assert\CssColor(Assert\CssColor::HEX_LONG)],
            default => [new Assert\Type('string'), new Assert\Length(max: 255)],
        };
    }

    private static function apply(NodeTypeDecorator $decorator, NodeTypeDecoratorInput $input): NodeTypeDecorator
    {
        return $decorator->setPath($input->path)->setProperty($input->property)->setValue($input->value);
    }

    /**
     * @return array<string, mixed> the values compared by a check, the value typed by the property
     */
    private static function values(NodeTypeDecorator $decorator): array
    {
        return [
            'path' => $decorator->getPath(),
            'property' => $decorator->getProperty()->value,
            'value' => $decorator->getValue(),
        ];
    }

    private static function path(?NodeTypeDecorator $decorator): string
    {
        return sprintf('node_type_decorators/%s/', $decorator?->getId() ?? 'new');
    }

    /**
     * Flushes, then reads DecoratedNodeTypes again, and once more if the transaction is rolled back.
     */
    private function flush(): void
    {
        $this->manager()->flush();
        $this->decoratedNodeTypes->reset();
        $this->deferredEffects->onRollback(fn () => $this->decoratedNodeTypes->reset(), self::class);
    }

    private function log(Actor $actor, string $message, NodeTypeDecorator $decorator): void
    {
        $context = ['entity' => $decorator];
        if ($actor->isSystem()) {
            $context['username'] = 'system';
        }
        $item = sprintf('%s (%s)', $decorator->getPath(), $decorator->getProperty()->value);
        $this->logger->info($this->translator->trans($message, ['%item%' => $item]), $context);
    }

    private function violation(mixed $root, string $message, string $path, mixed $invalidValue): ConstraintViolation
    {
        return new ConstraintViolation($this->translator->trans($message, [], 'validators'), $message, [], $root, $path, $invalidValue);
    }

    private function manager(): ObjectManager
    {
        return $this->managerRegistry->getManagerForClass(NodeTypeDecorator::class)
            ?? throw new \LogicException('No entity manager for node-type decorators.');
    }
}
