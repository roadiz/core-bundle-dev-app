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

        if (!$answer instanceof CustomFormAnswer) {
            throw new UnrecoverableMessageHandlingException(sprintf('CustomFormAnswer #%d not found', $message->getCustomFormAnswerId()));
        }

        $providerName = $message->getProviderName();
        $fieldMapping = $message->getFieldMapping();
        $extraConfig = $message->getExtraConfig();
        // Messages queued before 2.7.71 hold their configuration. Otherwise, it is read now: it may have changed, or
        // been disabled, since the answer was submitted.
        if ([] === $fieldMapping && [] === $extraConfig) {
            $customForm = $answer->getCustomForm();
            if (!$customForm->isWebhookEnabled() || null === $customForm->getWebhookProvider()) {
                $this->messengerLogger->info('CustomForm webhook skipped: it is disabled', [
                    'answer_id' => $message->getCustomFormAnswerId(),
                ]);

                return;
            }
            $providerName = $customForm->getWebhookProvider();
            $fieldMapping = $customForm->getWebhookFieldMapping() ?? [];
            $extraConfig = $customForm->getWebhookExtraConfig() ?? [];
        }

        $provider = $this->providerRegistry->getProvider($providerName);

        if (!$provider) {
            throw new UnrecoverableMessageHandlingException(sprintf('Webhook provider "%s" not found', $providerName));
        }

        if (!$provider->isConfigured()) {
            throw new UnrecoverableMessageHandlingException(sprintf('Webhook provider "%s" is not properly configured', $providerName));
        }

        try {
            $success = $provider->sendWebhook($answer, $fieldMapping, $extraConfig);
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
