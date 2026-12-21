<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\DeleteOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminSetting;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminSettingInput;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\CoreBundle\Repository\SettingGroupRepository;
use RZ\Roadiz\CoreBundle\Setting\SettingInput;
use RZ\Roadiz\CoreBundle\Setting\SettingManager;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * Setting writes through SettingManager, which votes SettingVoter, validates the values as the back-office form and
 * never logs a value (see AdminDryRun):
 *
 * - `POST /api/admin/settings`: create, 201 with the setting;
 * - `PATCH /api/admin/settings/{id}`: a merge-patch of `name`, `description`, `visible`, `secret`, `type`,
 *   `defaultValues`, `settingGroup` (id or null, else 404) and `value` (a scalar or null), 200 with the setting;
 * - `DELETE /api/admin/settings/{id}`: delete, 204.
 *
 * A secret value is write-only: never answered, nor in a dry run, where a value given to a secret setting is always
 * validated and reported as a change (SettingInput::$valueGiven: whether it equals the stored value is not told).
 *
 * @implements ProcessorInterface<AdminSettingInput|AdminSetting, AdminSetting|JsonResponse|null>
 */
final readonly class SettingProcessor implements ProcessorInterface
{
    private const array FIELDS = ['name', 'description', 'visible', 'secret', 'type', 'defaultValues'];

    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private SettingManager $settingManager,
        private SettingGroupRepository $groupRepository,
        private AdminMergePatch $mergePatch,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminSetting|JsonResponse|null
    {
        $actor = $this->adminAuthentication->getActor();
        if ($data instanceof AdminSettingInput) {
            $type = FieldType::tryFrom($data->type) ?? throw self::invalid('type', 'The value you selected is not a valid choice.');
            $input = $this->references(
                new SettingInput($data->name, $data->description, $data->visible, $type, null, $data->defaultValues, null, $data->secret),
                ['settingGroup' => $data->settingGroup, 'value' => $data->value],
            );

            return AdminDryRun::run(
                $context,
                fn () => $this->settingManager->checkCreate($actor, $input),
                fn () => AdminSetting::fromEntity($this->settingManager->create($actor, $input)),
            );
        }
        if (!$data instanceof AdminSetting) {
            throw new \LogicException(\sprintf('Expected %s or %s.', AdminSettingInput::class, AdminSetting::class));
        }
        $setting = $data->getEntity();
        if ($operation instanceof DeleteOperationInterface) {
            return AdminDryRun::run(
                $context,
                fn () => $this->settingManager->checkDelete($actor, $setting),
                function () use ($actor, $setting): null {
                    $this->settingManager->delete($actor, $setting);

                    return null;
                },
            );
        }
        $patch = AdminMergePatch::body($context['request'] ?? null);
        $input = SettingInput::fromSetting($setting);
        // The stored string, not the typed value: an absent value is unchanged.
        $input->value = $setting->getRawValue();
        $input = $this->references(
            $this->mergePatch->apply($input, $patch, self::FIELDS),
            array_intersect_key($patch, ['settingGroup' => true, 'value' => true]),
        );

        return AdminDryRun::run(
            $context,
            fn () => $this->settingManager->checkUpdate($actor, $setting, $input),
            fn () => AdminSetting::fromEntity($this->settingManager->update($actor, $setting, $input)),
        );
    }

    /**
     * Sets the given references of the input, `settingGroup` (id or null) and `value` (scalar or null), and blank
     * texts to null, as the back-office form does.
     *
     * @param array<string, mixed> $references
     */
    private function references(SettingInput $input, array $references): SettingInput
    {
        if (\array_key_exists('settingGroup', $references)) {
            $id = $references['settingGroup'];
            if (null !== $id && !\is_int($id)) {
                throw self::invalid('settingGroup', 'This value should be of type int|null.');
            }
            $input->settingGroup = null !== $id
                ? $this->groupRepository->find($id) ?? throw new NotFoundHttpException(\sprintf('Setting group %d not found.', $id)) : null;
        }
        if (\array_key_exists('value', $references)) {
            $value = $references['value'];
            // The invalid value is not attached to the violation: it may be a secret.
            $input->value = null === $value || \is_scalar($value) ? $value : throw self::invalid('value', 'This value should be of type scalar|null.');
            $input->valueGiven = true;
        }
        $input->description = self::text($input->description);
        $input->defaultValues = self::text($input->defaultValues);

        return $input;
    }

    private static function text(?string $text): ?string
    {
        $text = null !== $text ? trim($text) : null;

        return '' !== $text ? $text : null;
    }

    private static function invalid(string $path, string $message): ValidationException
    {
        return new ValidationException(new ConstraintViolationList([new ConstraintViolation($message, null, [], null, $path, null)]));
    }
}
