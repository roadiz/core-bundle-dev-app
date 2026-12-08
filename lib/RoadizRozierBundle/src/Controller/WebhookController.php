<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\Core\AbstractEntities\PersistableInterface;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Entity\Webhook;
use RZ\Roadiz\CoreBundle\Form\WebhookType;
use RZ\Roadiz\CoreBundle\ListManager\EntityListManagerFactoryInterface;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\LogTrail;
use RZ\Roadiz\CoreBundle\Webhook\WebhookInput;
use RZ\Roadiz\CoreBundle\Webhook\WebhookManager;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Webhooks are created, changed, deleted and triggered by WebhookManager, which votes and validates them: forms are
 * bound to a WebhookInput, never to the stored webhook, and never show its secret.
 */
final class WebhookController extends AbstractAdminWithBulkController
{
    use FormViolationsTrait;

    public function __construct(
        private readonly WebhookManager $webhookManager,
        FormFactoryInterface $formFactory,
        UrlGeneratorInterface $urlGenerator,
        EntityListManagerFactoryInterface $entityListManagerFactory,
        ManagerRegistry $managerRegistry,
        TranslatorInterface $translator,
        LogTrail $logTrail,
        EventDispatcherInterface $eventDispatcher,
    ) {
        parent::__construct($formFactory, $urlGenerator, $entityListManagerFactory, $managerRegistry, $translator, $logTrail, $eventDispatcher);
    }

    #[\Override]
    public function addAction(Request $request): Response
    {
        $this->denyAccessUnlessGranted($this->getRequiredCreationRole());
        $this->additionalAssignation($request);

        $input = new WebhookInput();
        $form = $this->createForm(WebhookType::class, $input);
        $form->handleRequest($request);

        if (
            $form->isSubmitted()
            && $form->isValid()
            && $this->addViolations($form, $this->webhookManager->checkCreate($this->getActor(), $input))
        ) {
            $webhook = $this->webhookManager->create($this->getActor(), $input);
            $this->addConfirmFlash('%namespace%.%item%.was_created', $webhook);

            return $this->getPostSubmitResponse($webhook, true, $request);
        }

        $this->assignation['form'] = $form->createView();
        $this->assignation['item'] = $this->createEmptyItem($request);

        return $this->render($this->getTemplateFolder().'/add.html.twig', $this->assignation);
    }

    #[\Override]
    public function editAction(Request $request, int|string $id): Response
    {
        $webhook = $this->findWebhook($id);
        $this->denyAccessUnlessGranted($this->getRequiredEditionRole(), $webhook);
        $this->additionalAssignation($request);
        $this->denyAccessUnlessItemGranted($webhook);

        $input = WebhookInput::fromWebhook($webhook);
        $form = $this->createForm(WebhookType::class, $input, ['allow_secret_removal' => null !== $webhook->getSecret()]);
        $form->handleRequest($request);

        if (
            $form->isSubmitted()
            && $form->isValid()
            && $this->addViolations($form, $this->webhookManager->checkUpdate($this->getActor(), $webhook, $input))
        ) {
            $this->webhookManager->update($this->getActor(), $webhook, $input);
            $this->addConfirmFlash('%namespace%.%item%.was_updated', $webhook);

            return $this->getPostSubmitResponse($webhook, false, $request);
        }

        $this->assignation['form'] = $form->createView();
        $this->assignation['item'] = $webhook;

        return $this->render($this->getTemplateFolder().'/edit.html.twig', $this->assignation);
    }

    #[\Override]
    public function deleteAction(Request $request, int|string $id): Response
    {
        $webhook = $this->findWebhook($id);
        $this->denyAccessUnlessGranted($this->getRequiredDeletionRole(), $webhook);
        $this->additionalAssignation($request);
        $this->denyAccessUnlessItemGranted($webhook);

        $form = $this->createForm(FormType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->webhookManager->delete($this->getActor(), $webhook);
            $this->addConfirmFlash('%namespace%.%item%.was_deleted', $webhook);

            return $this->getPostDeleteResponse($webhook);
        }

        $this->assignation['form'] = $form->createView();
        $this->assignation['item'] = $webhook;

        return $this->render($this->getTemplateFolder().'/delete.html.twig', $this->assignation);
    }

    public function triggerAction(Request $request, string $id): Response
    {
        $this->denyAccessUnlessGranted($this->getRequiredRole());
        $webhook = $this->findWebhook($id);
        $this->webhookManager->checkTrigger($this->getActor(), $webhook);

        $form = $this->createForm(FormType::class);
        $form->handleRequest($request);

        if (
            $form->isSubmitted()
            && $form->isValid()
            && $this->addViolations($form, $this->webhookManager->checkTrigger($this->getActor(), $webhook))
        ) {
            try {
                $this->webhookManager->trigger($this->getActor(), $webhook);
                $this->addFlash('confirm', $this->translator->trans(
                    'webhook.%item%.will_be_triggered_in.%seconds%',
                    [
                        '%item%' => $this->getEntityName($webhook),
                        '%seconds%' => $webhook->getThrottleSeconds(),
                    ]
                ));

                return $this->redirect($this->urlGenerator->generate(
                    $this->getDefaultRouteName(),
                    $this->getDefaultRouteParameters()
                ));
            } catch (ValidationFailedException $exception) {
                // The rate limiter refused the trigger.
                $this->addViolations($form, new CheckResult($exception->getViolations()));
            }
        }

        $this->assignation['form'] = $form->createView();
        $this->assignation['item'] = $webhook;

        return $this->render(
            $this->getTemplateFolder().'/trigger.html.twig',
            $this->assignation,
        );
    }

    /**
     * Bulk deletion deletes each webhook with WebhookManager, inside the transaction of the bulk action.
     */
    #[\Override]
    protected function removeItem(PersistableInterface $item): void
    {
        if (!$item instanceof Webhook) {
            throw new \InvalidArgumentException('Item should be instance of '.Webhook::class);
        }
        $this->webhookManager->delete($this->getActor(), $item);
    }

    /**
     * WebhookManager logs each removal: bulk actions only show the message.
     */
    #[\Override]
    protected function publishBulkConfirmMessage(Request $request, string $message, PersistableInterface $item): void
    {
        $this->addFlash('confirm', $message);
    }

    #[\Override]
    protected function supports(PersistableInterface $item): bool
    {
        return $item instanceof Webhook;
    }

    #[\Override]
    protected function getNamespace(): string
    {
        return 'webhook';
    }

    #[\Override]
    protected function createEmptyItem(Request $request): PersistableInterface
    {
        return new Webhook();
    }

    #[\Override]
    protected function getTemplateFolder(): string
    {
        return '@RoadizRozier/admin/webhooks';
    }

    #[\Override]
    protected function getRequiredRole(): string
    {
        return 'ROLE_ACCESS_WEBHOOKS';
    }

    #[\Override]
    protected function getEntityClass(): string
    {
        return Webhook::class;
    }

    #[\Override]
    protected function getFormType(): string
    {
        return WebhookType::class;
    }

    #[\Override]
    protected function getDefaultRouteName(): string
    {
        return 'webhooksHomePage';
    }

    #[\Override]
    protected function getEditRouteName(): string
    {
        return 'webhooksEditPage';
    }

    #[\Override]
    protected function getEntityName(PersistableInterface $item): string
    {
        if ($item instanceof Webhook) {
            return (string) $item;
        }

        return '';
    }

    #[\Override]
    protected function getBulkDeleteRouteName(): string
    {
        return 'webhooksBulkDeletePage';
    }

    /**
     * Edition, deletion and bulk deletion share this check: WebhookManager votes the requested action, before any
     * form is shown or any item of a bulk action is deleted.
     */
    #[\Override]
    protected function denyAccessUnlessItemGranted(PersistableInterface $item): void
    {
        if (!$item instanceof Webhook) {
            throw new \InvalidArgumentException('Item should be instance of '.Webhook::class);
        }
        $route = $this->container->get('request_stack')->getCurrentRequest()?->attributes->get('_route');
        if (\in_array($route, ['webhooksDeletePage', $this->getBulkDeleteRouteName()], true)) {
            $this->webhookManager->checkDelete($this->getActor(), $item);

            return;
        }
        $this->webhookManager->checkUpdate($this->getActor(), $item, WebhookInput::fromWebhook($item));
    }

    private function findWebhook(int|string $id): Webhook
    {
        $webhook = $this->getRepository()->find($id);
        if (!$webhook instanceof Webhook) {
            throw $this->createNotFoundException();
        }

        return $webhook;
    }

    private function addConfirmFlash(string $message, Webhook $webhook): void
    {
        // WebhookManager logs the change: the message is only shown.
        $this->addFlash('confirm', $this->translator->trans($message, [
            '%item%' => $this->getEntityName($webhook),
            '%namespace%' => $this->translator->trans($this->getNamespace()),
        ]));
    }

    private function getActor(): Actor
    {
        $token = $this->container->get('security.token_storage')->getToken()
            ?? throw $this->createAccessDeniedException('An authenticated user is required.');

        return Actor::fromToken($token);
    }
}
