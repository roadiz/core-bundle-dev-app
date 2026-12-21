<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\DeleteOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminWebhook;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminWebhookInput;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use RZ\Roadiz\CoreBundle\Webhook\WebhookInput;
use RZ\Roadiz\CoreBundle\Webhook\WebhookManager;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * Webhook writes through WebhookManager, which votes WebhookVoter, validates the values as the back-office form and
 * logs each write (see AdminDryRun):
 *
 * - `POST /api/admin/webhooks`: create, 201 with the webhook;
 * - `PATCH /api/admin/webhooks/{id}`: a merge-patch of `messageType`, `description`, `uri`, `payload`,
 *   `throttleSeconds`, `automatic`, `rootNode` (id or null, readable, else 404) and `secret`, 200 with the webhook;
 * - `DELETE /api/admin/webhooks/{id}`: delete, 204;
 * - `POST /api/admin/webhooks/{id}/trigger`: trigger it now, throttled (422), 200 with the webhook.
 *
 * The secret is write-only: an absent secret is unchanged, `null` or an empty string removes it, a string replaces it.
 * It is never answered, nor in a dry run, which reports a given secret as a change whether it equals the stored one
 * or not, nor in a violation.
 *
 * @implements ProcessorInterface<AdminWebhookInput|AdminWebhook, AdminWebhook|JsonResponse|null>
 */
final readonly class WebhookProcessor implements ProcessorInterface
{
    public const string TRIGGER = 'admin_webhooks_trigger';
    private const array FIELDS = ['messageType', 'description', 'uri', 'payload', 'throttleSeconds', 'automatic'];

    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AuthorizationCheckerInterface $authorizationChecker,
        private WebhookManager $webhookManager,
        private AdminNodeRepository $nodeRepository,
        private AdminMergePatch $mergePatch,
        private WebhookProvider $provider,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminWebhook|JsonResponse|null
    {
        $actor = $this->adminAuthentication->getActor();
        if ($data instanceof AdminWebhookInput) {
            $input = new WebhookInput(
                $data->messageType,
                $data->description,
                $data->uri,
                $data->payload,
                $data->secret,
                $data->throttleSeconds,
                $data->automatic,
                $this->rootNode($data->rootNode),
            );

            return AdminDryRun::run(
                $context,
                fn () => $this->webhookManager->checkCreate($actor, $input),
                fn () => $this->provider->toResource($this->webhookManager->create($actor, $input)),
            );
        }
        if (!$data instanceof AdminWebhook) {
            throw new \LogicException(\sprintf('Expected %s or %s.', AdminWebhookInput::class, AdminWebhook::class));
        }
        $webhook = $data->getEntity();
        if ($operation instanceof DeleteOperationInterface) {
            return AdminDryRun::run(
                $context,
                fn () => $this->webhookManager->checkDelete($actor, $webhook),
                function () use ($actor, $webhook): null {
                    $this->webhookManager->delete($actor, $webhook);

                    return null;
                },
            );
        }
        if (self::TRIGGER === $operation->getName()) {
            return AdminDryRun::run(
                $context,
                fn () => $this->webhookManager->checkTrigger($actor, $webhook),
                fn () => $this->provider->toResource($this->webhookManager->trigger($actor, $webhook)),
            );
        }
        $patch = AdminMergePatch::body($context['request'] ?? null);
        $input = $this->mergePatch->apply(WebhookInput::fromWebhook($webhook), $patch, self::FIELDS);
        if (\array_key_exists('rootNode', $patch)) {
            $id = $patch['rootNode'];
            $input->rootNode = null === $id || \is_int($id) ? $this->rootNode($id) : throw self::invalid('rootNode', 'This value should be of type int|null.');
        }
        if (\array_key_exists('secret', $patch)) {
            // The invalid value is not attached to the violation: it may be a secret.
            $secret = $patch['secret'];
            $input->secret = null === $secret || \is_string($secret) ? $secret ?? '' : throw self::invalid('secret', 'This value should be of type string|null.');
        }

        return AdminDryRun::run(
            $context,
            fn () => $this->webhookManager->checkUpdate($actor, $webhook, $input),
            fn () => $this->provider->toResource($this->webhookManager->update($actor, $webhook, $input)),
        );
    }

    /**
     * @throws NotFoundHttpException when the node does not exist or is not readable
     */
    private function rootNode(?int $id): ?Node
    {
        if (null === $id) {
            return null;
        }
        $node = $this->nodeRepository->find($id);
        if (!$node instanceof Node || !$this->authorizationChecker->isGranted(NodeVoter::READ, $node)) {
            throw new NotFoundHttpException(\sprintf('Node %d not found.', $id));
        }

        return $node;
    }

    private static function invalid(string $path, string $message): ValidationException
    {
        return new ValidationException(new ConstraintViolationList([new ConstraintViolation($message, null, [], null, $path, null)]));
    }
}
