<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\DeleteOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNodeTypeDecorator;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNodeTypeDecoratorInput;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Enum\NodeTypeDecoratorProperty;
use RZ\Roadiz\CoreBundle\NodeType\NodeTypeDecoratorInput;
use RZ\Roadiz\CoreBundle\NodeType\NodeTypeDecoratorManager;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * Node-type decorator writes through NodeTypeDecoratorManager, which votes NodeTypeDecoratorVoter, validates the path
 * and the value as the back-office form, saves and logs (see AdminDryRun):
 *
 * - `POST /api/admin/node_type_decorators`: create, 201 with the decorator;
 * - `PATCH /api/admin/node_type_decorators/{id}`: a merge-patch of `path`, `property` and `value` (AdminMergePatch),
 *   200 with the decorator;
 * - `DELETE /api/admin/node_type_decorators/{id}`: delete, 204.
 *
 * A text value is trimmed and stored as null when blank, as the back-office form does.
 *
 * @implements ProcessorInterface<AdminNodeTypeDecoratorInput|AdminNodeTypeDecorator, AdminNodeTypeDecorator|JsonResponse|null>
 *
 * @internal
 */
final readonly class NodeTypeDecoratorProcessor implements ProcessorInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private NodeTypeDecoratorManager $decoratorManager,
        private AdminMergePatch $mergePatch,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminNodeTypeDecorator|JsonResponse|null
    {
        $actor = $this->adminAuthentication->getActor();
        if ($data instanceof AdminNodeTypeDecoratorInput) {
            $property = NodeTypeDecoratorProperty::tryFrom($data->property) ?? throw self::invalid('property', $data->property);
            $input = self::text(new NodeTypeDecoratorInput($data->path, $property, $data->value));

            return AdminDryRun::run(
                $context,
                fn () => $this->decoratorManager->checkCreate($actor, $input),
                fn () => AdminNodeTypeDecorator::fromEntity($this->decoratorManager->create($actor, $input)),
            );
        }
        if (!$data instanceof AdminNodeTypeDecorator) {
            throw new \LogicException(\sprintf('Expected %s or %s.', AdminNodeTypeDecoratorInput::class, AdminNodeTypeDecorator::class));
        }
        $decorator = $data->getEntity();
        if ($operation instanceof DeleteOperationInterface) {
            return AdminDryRun::run(
                $context,
                fn () => $this->decoratorManager->checkDelete($actor, $decorator),
                function () use ($actor, $decorator): null {
                    $this->decoratorManager->delete($actor, $decorator);

                    return null;
                },
            );
        }
        $input = self::text($this->mergePatch->apply(
            NodeTypeDecoratorInput::fromNodeTypeDecorator($decorator),
            AdminMergePatch::body($context['request'] ?? null),
            ['path', 'property', 'value'],
        ));

        return AdminDryRun::run(
            $context,
            fn () => $this->decoratorManager->checkUpdate($actor, $decorator, $input),
            fn () => AdminNodeTypeDecorator::fromEntity($this->decoratorManager->update($actor, $decorator, $input)),
        );
    }

    private static function invalid(string $path, string $value): ValidationException
    {
        return new ValidationException(new ConstraintViolationList([new ConstraintViolation('The value you selected is not a valid choice.', null, [], null, $path, $value)]));
    }

    private static function text(NodeTypeDecoratorInput $input): NodeTypeDecoratorInput
    {
        if (\is_string($input->value)) {
            $input->value = '' !== trim($input->value) ? trim($input->value) : null;
        }

        return $input;
    }
}
