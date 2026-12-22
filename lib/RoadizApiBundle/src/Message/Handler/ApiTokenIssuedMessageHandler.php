<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Message\Handler;

use RZ\Roadiz\ApiBundle\Entity\ApiToken;
use RZ\Roadiz\ApiBundle\Message\ApiTokenIssuedMessage;
use RZ\Roadiz\ApiBundle\Notifier\ApiTokenIssuedNotification;
use RZ\Roadiz\ApiBundle\Repository\ApiTokenRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Notifier\NotifierInterface;
use Symfony\Component\Notifier\Recipient\Recipient;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @internal
 */
#[AsMessageHandler]
final readonly class ApiTokenIssuedMessageHandler
{
    public function __construct(
        private ApiTokenRepository $apiTokenRepository,
        private NotifierInterface $notifier,
        private TranslatorInterface $translator,
    ) {
    }

    public function __invoke(ApiTokenIssuedMessage $message): void
    {
        $token = $this->apiTokenRepository->find($message->getTokenId());
        if (!$token instanceof ApiToken) {
            throw new UnrecoverableMessageHandlingException('API token not found.');
        }
        $email = $token->getUser()->getEmail();
        if (null === $email || '' === $email) {
            throw new UnrecoverableMessageHandlingException('API token owner has no email address.');
        }

        $this->notifier->send(
            new ApiTokenIssuedNotification(
                $token,
                $this->translator->trans('api_token.issued.subject', locale: $token->getUser()->getLocale()),
            ),
            new Recipient($email),
        );
    }
}
