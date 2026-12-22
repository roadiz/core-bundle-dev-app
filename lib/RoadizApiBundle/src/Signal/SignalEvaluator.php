<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Signal;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\ApiBundle\Entity\Signal;
use RZ\Roadiz\ApiBundle\Entity\View;
use RZ\Roadiz\ApiBundle\Inbox\InboxManager;
use RZ\Roadiz\ApiBundle\Inbox\InboxRaise;
use RZ\Roadiz\ApiBundle\Message\SignalRaisedMessage;
use RZ\Roadiz\ApiBundle\Repository\InboxEntryRepository;
use RZ\Roadiz\ApiBundle\Repository\SignalRepository;
use RZ\Roadiz\ApiBundle\Security\ViewVoter;
use RZ\Roadiz\ApiBundle\View\ViewManager;
use RZ\Roadiz\CoreBundle\Effect\DeferredEffects;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Evaluates a signal for its recipients, each with their own rights (chroot included): the listing of the view
 * counted for the recipient raises their inbox entry when it has items, and resolves it otherwise. A recipient
 * whose account is inactive or password expired, or who may not read the view or its listing, gets no entry.
 *
 * When an entry is created (not when reopened within the reopen window), a SignalRaisedMessage is dispatched once the entries are committed.
 *
 * Each entry is raised in its own transaction (InboxManager): a concurrent evaluation creating the same entry makes
 * raise() throw. A recipient whose evaluation fails is logged and skipped (all the next ones once the entity manager
 * is closed); the recipients whose entry was already created are still notified, then the first failure is thrown so
 * that Messenger retries the scheduled evaluation (evaluations are idempotent: no entry is notified twice).
 *
 * @internal
 */
final readonly class SignalEvaluator
{
    public function __construct(
        private ViewManager $viewManager,
        private InboxManager $inboxManager,
        private InboxEntryRepository $inboxEntryRepository,
        private SignalRepository $signalRepository,
        private ActorAuthorizationChecker $authorizationChecker,
        private DeferredEffects $deferredEffects,
        private MessageBusInterface $messageBus,
        private EntityManagerInterface $entityManager,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Evaluates the signal for every recipient, and resolves the entries of former recipients.
     */
    public function evaluate(Signal $signal): void
    {
        $view = $signal->getView();
        $recipients = $this->signalRepository->findRecipients($signal);
        $raised = [];
        $failure = null;
        foreach ($recipients as $id => $user) {
            try {
                // Never stored in the token storage: this actor only votes and counts for the recipient. Scheduled, no
                // personal token triggers it: the recipient's own roles. SignalInboxProducer hides the entry from a
                // token without administration that may not read the listing.
                $actor = Actor::fromToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
                if ($this->update($signal, $user, $this->count($actor, $user, $view))) {
                    $raised[] = $id;
                }
            } catch (\Throwable $exception) {
                $failure ??= $exception;
                $this->logger->warning('Signal evaluation failed for a recipient: {message}', [
                    'message' => $exception->getMessage(),
                    'viewId' => $view->getId(),
                    'userId' => $id,
                    'exception' => $exception,
                ]);
                // ponytail: a failed flush closes the entity manager, the other recipients wait for the retry.
                if (!$this->entityManager->isOpen()) {
                    break;
                }
            }
        }
        // Their entries are committed: notify them before anything else may fail.
        $this->notify($signal, $raised);
        if ($this->entityManager->isOpen()) {
            foreach ($this->inboxEntryRepository->findOpenBySource(SignalInboxProducer::TYPE, View::class, (string) $view->getId()) as $entry) {
                if (!isset($recipients[(int) $entry->getUser()->getId()])) {
                    $this->inboxManager->resolve($entry->getUser(), SignalInboxProducer::TYPE, $view);
                }
            }
        }
        if (null !== $failure) {
            throw $failure;
        }
    }

    /**
     * Evaluates the signal for the actor only: their entry is raised or resolved when they are a recipient.
     *
     * @return int|null number of items of the view for the actor, null when unavailable to them
     *
     * @throws ReadOnlyActorException|AccessDeniedException when the actor may not read the view
     */
    public function evaluateFor(Actor $actor, Signal $signal): ?int
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $view = $signal->getView();
        $this->authorizationChecker->denyAccessUnlessGranted($actor, ViewVoter::READ, $view);
        $user = $actor->token?->getUser();
        if (!$user instanceof User || null === $user->getId()) {
            throw new \LogicException('A signal is evaluated for a user.');
        }

        $count = $this->count($actor, $user, $view);
        // Unavailable to this token (e.g. without administration) but maybe not to the user: their entry is left to
        // the scheduled evaluation, which counts with their own roles.
        if (null !== $count && $this->signalRepository->isReceivedBy($signal, $user) && $this->update($signal, $user, $count)) {
            $this->notify($signal, [$user->getId()]);
        }

        return $count;
    }

    /**
     * @return int|null null when the view is unavailable to the user
     */
    private function count(Actor $actor, User $user, View $view): ?int
    {
        if (
            !$user->isEnabled() || !$user->isAccountNonLocked() || !$user->isAccountNonExpired() || !$user->isCredentialsNonExpired()
            || !$this->authorizationChecker->isGranted($actor, 'ROLE_BACKEND_USER')
            || !$this->authorizationChecker->isGranted($actor, ViewVoter::READ, $view)
        ) {
            return null;
        }

        return $this->viewManager->count($actor, $view);
    }

    /**
     * @return bool whether a new episode started (entry created; a reopened entry is a bounce within the reopen window and is not notified)
     */
    private function update(Signal $signal, User $user, ?int $count): bool
    {
        if (null === $count || 0 === $count) {
            $this->inboxManager->resolve($user, SignalInboxProducer::TYPE, $signal->getView());

            return false;
        }

        return InboxRaise::CREATED === $this->inboxManager->raise($user, SignalInboxProducer::TYPE, $signal->getView(), $count, $signal->getPriority());
    }

    /**
     * @param list<int> $recipientIds
     */
    private function notify(Signal $signal, array $recipientIds): void
    {
        if ([] === $recipientIds) {
            return;
        }
        $view = $signal->getView();
        $message = new SignalRaisedMessage(
            (int) $view->getId(),
            $view->getName(),
            $recipientIds,
            '/api/admin/views/'.$view->getId().'/items',
        );
        $send = fn () => $this->messageBus->dispatch($message);
        // Not afterCommit(): it also runs when the outcome of the commit is unknown.
        $this->deferredEffects->isInTransaction() ? $this->deferredEffects->defer($send) : $send();
    }
}
