<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\DeleteOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminCustomForm;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminCustomFormInput;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\CustomForm\CustomFormInput;
use RZ\Roadiz\CoreBundle\CustomForm\CustomFormManager;
use RZ\Roadiz\CoreBundle\CustomForm\CustomFormWebhookInput;
use RZ\Roadiz\CoreBundle\CustomForm\Webhook\CustomFormWebhookProviderRegistry;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Repository\CustomFormAnswerRepository;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * Custom form writes through CustomFormManager, which votes, validates, saves and logs (see AdminDryRun):
 *
 * - `POST /api/admin/custom_forms`: create, 201 with the custom form;
 * - `PATCH /api/admin/custom_forms/{id}`: a merge-patch of its values (AdminMergePatch), the name excepted, 200;
 * - `DELETE /api/admin/custom_forms/{id}`: delete, with its fields and answers, 204;
 * - `POST /api/admin/custom_forms/{id}/duplicate`: copy, 201 with the copy;
 * - `PATCH /api/admin/custom_forms/{id}/webhook`: a merge-patch of its CRM webhook, 200 with the custom form.
 *
 * The webhook configuration may hold provider credentials: it is write-only. `extraConfig` is merged key by key
 * (`null` removes a key, `null` as a whole clears it) into the stored configuration, or into an empty one when the
 * provider changes, so that no credential of a previous provider is kept; a key must be one of the provider
 * configuration fields, with a value of its type, as in the back-office form.
 *
 * @implements ProcessorInterface<AdminCustomFormInput|AdminCustomForm, AdminCustomForm|JsonResponse|null>
 *
 * @internal
 */
final readonly class CustomFormProcessor implements ProcessorInterface
{
    public const string DUPLICATE = 'admin_custom_form_duplicate';
    public const string WEBHOOK = 'admin_custom_form_webhook_patch';
    private const array FIELDS = ['displayName', 'description', 'email', 'successMessage', 'confirmationEmailSubject', 'retentionTime', 'open', 'closeDate', 'color'];
    private const array WEBHOOK_FIELDS = ['enabled', 'provider', 'fieldMapping'];

    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private CustomFormManager $customFormManager,
        private AdminMergePatch $mergePatch,
        private CustomFormWebhookProviderRegistry $webhookProviderRegistry,
        private CustomFormAnswerRepository $answerRepository,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminCustomForm|JsonResponse|null
    {
        $actor = $this->adminAuthentication->getActor();
        if ($data instanceof AdminCustomFormInput) {
            $input = $data->toCoreInput();

            return AdminDryRun::run(
                $context,
                fn () => $this->customFormManager->checkCreate($actor, $input),
                fn () => $this->toResource($this->customFormManager->create($actor, $input)),
            );
        }
        if (!$data instanceof AdminCustomForm) {
            throw new \LogicException(\sprintf('Expected %s or %s.', AdminCustomFormInput::class, AdminCustomForm::class));
        }
        $customForm = $data->getEntity();
        if ($operation instanceof DeleteOperationInterface) {
            return AdminDryRun::run(
                $context,
                fn () => $this->customFormManager->checkDelete($actor, $customForm),
                function () use ($actor, $customForm): null {
                    $this->customFormManager->delete($actor, $customForm);

                    return null;
                },
            );
        }
        if (self::DUPLICATE === $operation->getName()) {
            return AdminDryRun::run(
                $context,
                fn () => $this->customFormManager->checkDuplicate($actor, $customForm),
                fn () => $this->toResource($this->customFormManager->duplicate($actor, $customForm)),
            );
        }
        $patch = AdminMergePatch::body($context['request'] ?? null);
        if (self::WEBHOOK === $operation->getName()) {
            $input = $this->webhookInput($customForm, $patch);

            return AdminDryRun::run(
                $context,
                fn () => $this->customFormManager->checkUpdateWebhook($actor, $customForm, $input),
                fn () => $this->toResource($this->customFormManager->updateWebhook($actor, $customForm, $input)),
            );
        }
        $input = $this->mergePatch->apply(CustomFormInput::fromCustomForm($customForm), $patch, self::FIELDS);

        return AdminDryRun::run(
            $context,
            fn () => $this->customFormManager->checkUpdate($actor, $customForm, $input),
            fn () => $this->toResource($this->customFormManager->update($actor, $customForm, $input)),
        );
    }

    private function toResource(CustomForm $customForm): AdminCustomForm
    {
        return AdminCustomForm::fromEntity($customForm, $this->answerRepository->countByCustomForm($customForm));
    }

    /**
     * @param array<string, mixed> $patch
     *
     * @throws ValidationException when `extraConfig` is not an object of the provider configuration fields
     */
    private function webhookInput(CustomForm $customForm, #[\SensitiveParameter] array $patch): CustomFormWebhookInput
    {
        $input = $this->mergePatch->apply(CustomFormWebhookInput::fromCustomForm($customForm), $patch, self::WEBHOOK_FIELDS);
        $config = $input->provider === $customForm->getWebhookProvider() ? $input->extraConfig ?? [] : [];
        $changes = $patch['extraConfig'] ?? [];
        if (\array_key_exists('extraConfig', $patch) && null === $patch['extraConfig']) {
            $config = [];
        }
        $schema = null !== $input->provider ? $this->webhookProviderRegistry->getProvider($input->provider)?->getConfigSchema() ?? [] : [];
        $violations = new ConstraintViolationList();
        if (!\is_array($changes) || ([] !== $changes && array_is_list($changes))) {
            $violations->add(self::violation('This value should be of type object.', 'extraConfig'));
            $changes = [];
        }
        foreach ($changes as $key => $value) {
            if (null === $value) {
                unset($config[$key]);
                continue;
            }
            /** @var array{type?: string, choices?: array<string>} $field */
            $field = $schema[$key] ?? [];
            $valid = match ([] === $field ? null : $field['type'] ?? 'text') {
                null => false,
                'choice' => \in_array($value, $field['choices'] ?? [], true),
                'number' => \is_int($value),
                default => \is_string($value),
            };
            if ($valid) {
                $config[$key] = $value;
            } else {
                // The value is never echoed: it may be a credential.
                $violations->add(self::violation([] === $field ? 'This field was not expected.' : 'This value is not valid.', \sprintf('extraConfig[%s]', $key)));
            }
        }
        if ($violations->count() > 0) {
            throw new ValidationException($violations);
        }
        $input->extraConfig = $config;
        $input->givenKeys = array_map(strval(...), array_keys(array_filter($changes, static fn (mixed $value) => null !== $value)));

        return $input;
    }

    private static function violation(string $message, string $path): ConstraintViolation
    {
        return new ConstraintViolation($message, $message, [], null, $path, null);
    }
}
