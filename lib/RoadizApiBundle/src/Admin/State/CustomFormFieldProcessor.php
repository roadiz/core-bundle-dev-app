<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\DeleteOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminCustomForm;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminCustomFormField;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminCustomFormFieldInput;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminCustomFormFieldMoveInput;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\CustomForm\CustomFormFieldInput;
use RZ\Roadiz\CoreBundle\CustomForm\CustomFormManager;
use RZ\Roadiz\CoreBundle\CustomForm\CustomFormWebhookInput;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use RZ\Roadiz\CoreBundle\Model\PositionPlacement;
use RZ\Roadiz\CoreBundle\Security\Actor;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * Custom form field writes through CustomFormManager, which votes, validates, saves and logs (see AdminDryRun):
 *
 * - `POST /api/admin/custom_forms/{id}/fields`: create, 201 with the field;
 * - `PATCH /api/admin/custom_form_fields/{id}`: a merge-patch of its values (AdminMergePatch), the name excepted, and
 *   of its `crmMapping`, 200;
 * - `DELETE /api/admin/custom_form_fields/{id}`: delete, with its answer values, 204;
 * - `POST /api/admin/custom_form_fields/{id}/move`: place it among the fields of its custom form, and optionally in
 *   another group, 200 with the field.
 *
 * `crmMapping` is stored in the webhook field mapping of the custom form (CustomFormManager::updateWebhook, which votes
 * EDIT_WEBHOOK): only a changed value is written, so that editing the field never needs that right otherwise. The field
 * and the mapping are saved in one transaction.
 *
 * @implements ProcessorInterface<AdminCustomFormFieldInput|AdminCustomFormFieldMoveInput|AdminCustomFormField, AdminCustomFormField|JsonResponse|null>
 */
final readonly class CustomFormFieldProcessor implements ProcessorInterface
{
    private const array FIELDS = ['label', 'description', 'placeholder', 'type', 'required', 'expanded', 'defaultValues', 'groupName', 'autocomplete'];

    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private CustomFormManager $customFormManager,
        private AdminMergePatch $mergePatch,
        private TransactionRunner $transactionRunner,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminCustomFormField|JsonResponse|null
    {
        $actor = $this->adminAuthentication->getActor();
        $previous = $context['previous_data'] ?? null;
        if ($data instanceof AdminCustomFormFieldInput && $previous instanceof AdminCustomForm) {
            $customForm = $previous->getEntity();
            $input = $data->toCoreInput();

            return AdminDryRun::run(
                $context,
                fn () => $this->customFormManager->checkCreateField($actor, $customForm, $input),
                fn () => AdminCustomFormField::fromEntity($this->customFormManager->createField($actor, $customForm, $input)),
            );
        }
        if ($data instanceof AdminCustomFormFieldMoveInput && $previous instanceof AdminCustomFormField) {
            $field = $previous->getEntity();
            $placement = $this->placement($field, $data);

            return AdminDryRun::run(
                $context,
                fn () => $this->customFormManager->checkMoveField($actor, $field, $placement, $data->groupName),
                fn () => AdminCustomFormField::fromEntity($this->customFormManager->moveField($actor, $field, $placement, $data->groupName)),
            );
        }
        if (!$data instanceof AdminCustomFormField) {
            throw new \LogicException(\sprintf('Expected %s on a custom form, %s or %s.', AdminCustomFormFieldInput::class, AdminCustomFormFieldMoveInput::class, AdminCustomFormField::class));
        }
        $field = $data->getEntity();
        if ($operation instanceof DeleteOperationInterface) {
            return AdminDryRun::run(
                $context,
                fn () => $this->customFormManager->checkDeleteField($actor, $field),
                function () use ($actor, $field): null {
                    $this->customFormManager->deleteField($actor, $field);

                    return null;
                },
            );
        }

        $patch = AdminMergePatch::body($context['request'] ?? null);
        $input = $this->mergePatch->apply(CustomFormFieldInput::fromField($field), $patch, self::FIELDS);
        $webhook = $this->webhookInput($field, $patch);
        if (null === $webhook) {
            return AdminDryRun::run(
                $context,
                fn () => $this->customFormManager->checkUpdateField($actor, $field, $input),
                fn () => AdminCustomFormField::fromEntity($this->customFormManager->updateField($actor, $field, $input)),
            );
        }

        return AdminDryRun::run(
            $context,
            fn () => $this->checkUpdate($actor, $field, $input, $webhook),
            function () use ($actor, $field, $input, $webhook): AdminCustomFormField {
                // Both checked first, so that a violation of either is reported with the other's.
                $this->checkUpdate($actor, $field, $input, $webhook)->throwIfInvalid($input);

                return $this->transactionRunner->run(function () use ($actor, $field, $input, $webhook): AdminCustomFormField {
                    $this->customFormManager->updateField($actor, $field, $input);
                    $this->customFormManager->updateWebhook($actor, $field->getCustomForm(), $webhook);

                    return AdminCustomFormField::fromEntity($field);
                });
            },
        );
    }

    /**
     * The field check, then the webhook one (EDIT_WEBHOOK), whose violations of the field mapping are reported on
     * `crmMapping`.
     */
    private function checkUpdate(Actor $actor, CustomFormField $field, CustomFormFieldInput $input, CustomFormWebhookInput $webhook): CheckResult
    {
        $fieldResult = $this->customFormManager->checkUpdateField($actor, $field, $input);
        $webhookResult = $this->customFormManager->checkUpdateWebhook($actor, $field->getCustomForm(), $webhook);
        $violations = new ConstraintViolationList();
        $violations->addAll($fieldResult->violations);
        $mappingPath = \sprintf('fieldMapping[%s]', $field->getName());
        foreach ($webhookResult->violations as $violation) {
            $violations->add($mappingPath !== $violation->getPropertyPath() ? $violation : new ConstraintViolation(
                $violation->getMessage(),
                $violation->getMessageTemplate(),
                $violation->getParameters(),
                $violation->getRoot(),
                'crmMapping',
                $violation->getInvalidValue(),
            ));
        }

        return new CheckResult($violations, [...$fieldResult->changes, ...$webhookResult->changes], [...$fieldResult->warnings, ...$webhookResult->warnings]);
    }

    /**
     * The webhook of the custom form with the new `crmMapping` of the field, or null when it is absent or unchanged.
     *
     * @param array<string, mixed> $patch
     *
     * @throws ValidationException when `crmMapping` is neither a string nor null
     */
    private function webhookInput(CustomFormField $field, array $patch): ?CustomFormWebhookInput
    {
        if (!\array_key_exists('crmMapping', $patch)) {
            return null;
        }
        $mapping = $patch['crmMapping'];
        if (null !== $mapping && !\is_string($mapping)) {
            throw new ValidationException(new ConstraintViolationList([new ConstraintViolation('This value should be of type string.', null, [], $patch, 'crmMapping', $mapping)]));
        }
        $mapping = '' === $mapping ? null : $mapping;
        $customForm = $field->getCustomForm();
        if (($customForm->getWebhookFieldMapping()[$field->getName()] ?? null) === $mapping) {
            return null;
        }
        $input = CustomFormWebhookInput::fromCustomForm($customForm);
        $input->fieldMapping = [...$input->fieldMapping ?? [], $field->getName() => $mapping];

        return $input;
    }

    /**
     * @throws ValidationException when the sibling is not a field of the same custom form
     */
    private function placement(CustomFormField $field, AdminCustomFormFieldMoveInput $data): PositionPlacement
    {
        if (!\in_array($data->position, [PositionPlacement::BEFORE, PositionPlacement::AFTER], true)) {
            return PositionPlacement::FIRST === $data->position ? PositionPlacement::first() : PositionPlacement::last();
        }
        foreach ($field->getCustomForm()->getFields() as $sibling) {
            if ($sibling->getId() === $data->sibling) {
                return PositionPlacement::BEFORE === $data->position ? PositionPlacement::before($sibling) : PositionPlacement::after($sibling);
            }
        }

        throw new ValidationException(new ConstraintViolationList([new ConstraintViolation('The sibling must be another field of the same custom form.', null, [], $data, 'sibling', $data->sibling)]));
    }
}
