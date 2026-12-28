<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Message\Handler;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Node\NodeTranslationInput;
use RZ\Roadiz\CoreBundle\Node\NodeTranslatorService;
use RZ\Roadiz\CoreBundle\Repository\AllStatusesNodeRepository;
use RZ\Roadiz\CoreBundle\Repository\AllStatusesNodesSourcesRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\LogTrail;
use RZ\Roadiz\RozierBundle\Message\TranslateNodeMessage;
use RZ\Roadiz\RozierBundle\TranslateAssistant\Exception\TranslateAssistantException;
use RZ\Roadiz\RozierBundle\TranslateAssistant\Exception\TranslateAssistantTransportException;
use RZ\Roadiz\RozierBundle\TranslateAssistant\Exception\TranslateAssistantUsageException;
use RZ\Roadiz\RozierBundle\TranslateAssistant\NodesSourcesTranslator;
use RZ\Roadiz\RozierBundle\TranslateAssistant\NullTranslateAssistant;
use RZ\Roadiz\RozierBundle\TranslateAssistant\TranslateAssistantInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Translates one node with the translate assistant for the user who asked for it, then sends one message per child.
 * The user's token is set for the translation, so versions and logs are attributed to them, then restored.
 *
 * The user is reloaded and voted again through NodeTranslatorService: a message whose user no longer exists, is
 * disabled or may no longer translate the node is refused without retry. So is a message without user (queued
 * before 2.8): nobody can be voted for it, and the system actor would bypass every vote.
 */
#[AsMessageHandler]
final readonly class TranslateNodeMessageHandler
{
    public function __construct(
        private NodeTranslatorService $nodeTranslatorService,
        private NodesSourcesTranslator $nodesSourcesTranslator,
        private TranslateAssistantInterface $translateAssistant,
        private AllStatusesNodeRepository $allStatusesNodeRepository,
        private AllStatusesNodesSourcesRepository $allStatusesNodesSourcesRepository,
        private ManagerRegistry $managerRegistry,
        private NodeTypes $nodeTypesBag,
        private MessageBusInterface $bus,
        private LogTrail $logTrail,
        private TranslatorInterface $translator,
        private TokenStorageInterface $tokenStorage,
    ) {
    }

    public function __invoke(TranslateNodeMessage $message): void
    {
        if ($this->translateAssistant instanceof NullTranslateAssistant) {
            throw new UnrecoverableMessageHandlingException('No translate-assistant provider is configured');
        }

        /** @var Node|null $node */
        $node = $this->allStatusesNodeRepository->find($message->getNodeId());
        if (null === $node) {
            throw new UnrecoverableMessageHandlingException('Node does not exist');
        }

        $entityManager = $this->managerRegistry->getManagerForClass(NodesSources::class);
        if (!$entityManager instanceof EntityManagerInterface) {
            throw new UnrecoverableMessageHandlingException('No entity manager for NodesSources');
        }

        $sourceTranslation = $entityManager->find(Translation::class, $message->getSourceTranslationId());
        $destinationTranslation = $entityManager->find(Translation::class, $message->getDestinationTranslationId());
        if (!$sourceTranslation instanceof Translation || !$destinationTranslation instanceof Translation) {
            throw new UnrecoverableMessageHandlingException('Translation does not exist');
        }

        $token = $this->token($entityManager, $message);
        // Versions and logs written for this message are the user's. The token never outlives the message: workers
        // handle the next one with the same token storage.
        $previousToken = $this->tokenStorage->getToken();
        $this->tokenStorage->setToken($token);
        try {
            $this->translate($message, $node, $sourceTranslation, $destinationTranslation, Actor::fromToken($token));
        } finally {
            $this->tokenStorage->setToken($previousToken);
        }
    }

    private function translate(
        TranslateNodeMessage $message,
        Node $node,
        Translation $sourceTranslation,
        Translation $destinationTranslation,
        Actor $actor,
    ): void {
        // Already translated (resumed subtree): skip the node, still translate its children.
        if (null === $this->allStatusesNodesSourcesRepository->findOneByNodeAndTranslation($node, $destinationTranslation)) {
            try {
                // Never translate offspring here: children get their own message, so a failing child cannot roll
                // back its siblings.
                $this->nodeTranslatorService->translate(
                    $actor,
                    $node,
                    new NodeTranslationInput($sourceTranslation, $destinationTranslation),
                    fn (NodesSources $source) => $this->nodesSourcesTranslator->translate(
                        $source,
                        $this->nodeTypesBag->get($source->getNodeTypeName())?->getFields()
                            ?? throw new UnrecoverableMessageHandlingException(sprintf('Node-type "%s" does not exist', $source->getNodeTypeName())),
                        $sourceTranslation->getLocale(),
                        $destinationTranslation->getLocale(),
                    ),
                );
            } catch (AccessDeniedException|ValidationFailedException $exception) {
                throw new UnrecoverableMessageHandlingException($exception->getMessage(), previous: $exception);
            } catch (TranslateAssistantException $exception) {
                // Rolled back: there is no partial source to clean up.
                throw $this->asMessengerFailure($exception, $node);
            }
        }

        if ($message->isTranslateChildren()) {
            /** @var Node $child */
            foreach ($node->getChildren() as $child) {
                $this->bus->dispatch(new TranslateNodeMessage(
                    $child->getId(),
                    $sourceTranslation->getId(),
                    $destinationTranslation->getId(),
                    true,
                    $message->getUserId(),
                ));
            }
        }
    }

    private function token(EntityManagerInterface $entityManager, TranslateNodeMessage $message): UsernamePasswordToken
    {
        if (null === $message->getUserId()) {
            throw new UnrecoverableMessageHandlingException('Translation message has no user to vote for');
        }
        $user = $entityManager->find(User::class, $message->getUserId());
        if (!$user instanceof User || !$user->isEnabled() || !$user->isAccountNonLocked() || !$user->isAccountNonExpired()) {
            throw new UnrecoverableMessageHandlingException('Translation user does not exist or is disabled');
        }

        // Every role of the user: only the back-office session dispatches this message, never a personal token whose
        // roles could be restricted (read-only, without administration).
        return new UsernamePasswordToken($user, 'main', $user->getRoles());
    }

    /**
     * Decides, from the exception type alone, whether Messenger should try again — and warns the
     * editor either way.
     *
     * There is no Request in a worker, so LogTrail writes to the log table only (no flash): that
     * is what makes the warning reachable from the back-office history.
     */
    private function asMessengerFailure(TranslateAssistantException $exception, Node $node): \Throwable
    {
        // The failed transaction closed the entity manager: the log table needs an open one.
        $manager = $this->managerRegistry->getManager();
        if ($manager instanceof EntityManagerInterface && !$manager->isOpen()) {
            $this->managerRegistry->resetManager();
        }
        $retryable = $exception instanceof TranslateAssistantTransportException;

        $this->logTrail->publishErrorMessage(
            null,
            $this->translator->trans(
                $retryable
                    ? 'translate_assistant.error.provider_unreachable'
                    : ($exception instanceof TranslateAssistantUsageException
                        ? 'translate_assistant.error.quota_exceeded'
                        : 'translate_assistant.error.check_integration'),
                ['%name%' => $node->getNodeName()]
            ),
            $node
        );

        // Quota and credential failures cannot heal within a retry window, and each attempt is
        // billed: stop now instead of burning the retries.
        return $retryable
            ? $exception
            : new UnrecoverableMessageHandlingException($exception->getMessage(), previous: $exception);
    }
}
