<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\CustomForm\Message\Handler;

use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\CustomForm\Message\CustomFormWebhookMessage;
use RZ\Roadiz\CoreBundle\CustomForm\Webhook\CustomFormWebhookProviderRegistry;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Message\HttpFailure;
use RZ\Roadiz\CoreBundle\Repository\CustomFormAnswerRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

/**
 * Handler for CustomFormWebhookMessage.
 * Sends the webhook to the configured provider.
 */
#[AsMessageHandler]
final readonly class CustomFormWebhookMessageHandler
{
    public function __construct(
        private CustomFormAnswerRepository $customFormAnswerRepository,
        private CustomFormWebhookProviderRegistry $providerRegistry,
        private LoggerInterface $messengerLogger,
    ) {
    }

    public function __invoke(CustomFormWebhookMessage $message): void
    {
        $answer = $this->customFormAnswerRepository->find($message->getCustomFormAnswerId());

        // Deleted since, with its custom form or not: nothing to send.
        if (!$answer instanceof CustomFormAnswer) {
            $this->messengerLogger->info('CustomForm webhook skipped: the answer no longer exists', [
                'answer_id' => $message->getCustomFormAnswerId(),
            ]);

            return;
        }

        // The configuration is read now: it may have changed, or been disabled, since the answer was submitted.
        $customForm = $answer->getCustomForm();
        $providerName = $customForm->getWebhookProvider();
        if (!$customForm->isWebhookEnabled() || null === $providerName) {
            $this->messengerLogger->info('CustomForm webhook skipped: it is disabled', [
                'answer_id' => $message->getCustomFormAnswerId(),
            ]);

            return;
        }

        $provider = $this->providerRegistry->getProvider($providerName);

        if (!$provider) {
            throw new UnrecoverableMessageHandlingException(sprintf('Webhook provider "%s" not found', $providerName));
        }

        if (!$provider->isConfigured()) {
            throw new UnrecoverableMessageHandlingException(sprintf('Webhook provider "%s" is not properly configured', $providerName));
        }

        try {
            $success = $provider->sendWebhook(
                $answer,
                $customForm->getWebhookFieldMapping() ?? [],
                $customForm->getWebhookExtraConfig() ?? []
            );
        } catch (UnrecoverableMessageHandlingException $e) {
            throw $e;
        } catch (\Throwable $e) {
            // The exception is kept with the failed message: without the original one, which may hold a credential.
            $error = HttpFailure::describe($e);
            $this->messengerLogger->error('Failed to send CustomForm webhook', [
                'answer_id' => $message->getCustomFormAnswerId(),
                'provider' => $providerName,
                'error' => $error,
            ]);

            // Wrong configuration or answer (e.g. no email): sending it again gives the same result.
            if ($e instanceof \InvalidArgumentException && !$e instanceof ExceptionInterface) {
                throw new UnrecoverableMessageHandlingException(sprintf('Failed to send webhook: %s', $error));
            }

            // Not a recoverable exception, which Messenger retries without limit: follow the transport retry strategy.
            throw new \RuntimeException(sprintf('Failed to send webhook: %s', $error));
        }

        if (!$success) {
            throw new \RuntimeException(sprintf('Webhook provider "%s" returned false', $providerName));
        }

        $this->messengerLogger->info('CustomForm webhook sent successfully', [
            'answer_id' => $message->getCustomFormAnswerId(),
            'provider' => $providerName,
        ]);
    }
}
