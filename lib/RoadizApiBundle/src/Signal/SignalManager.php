<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Signal;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\ApiBundle\Entity\Signal;
use RZ\Roadiz\ApiBundle\Entity\View;
use RZ\Roadiz\ApiBundle\Inbox\InboxManager;
use RZ\Roadiz\ApiBundle\Inbox\InboxPriority;
use RZ\Roadiz\ApiBundle\Repository\InboxEntryRepository;
use RZ\Roadiz\ApiBundle\Repository\SignalRepository;
use RZ\Roadiz\ApiBundle\Security\ViewVoter;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Turns a view into a signal and back, on behalf of an actor, and lets each user subscribe to or mute a signal.
 *
 * Editing a signal needs ViewVoter::EDIT on its view. A signal of a personal view only targets its owner; targeting
 * other users or groups needs a shared view and ROLE_ACCESS_SHARED_VIEWS. Targeting grants no right: each recipient
 * is evaluated with their own rights (SignalEvaluator).
 * The views a user owns carry at most MAX_SIGNALS_PER_USER signals: creating another one is a violation.
 *
 * @internal
 */
final readonly class SignalManager
{
    /** Maximum number of signals on the views a user owns: each one is evaluated on schedule by the worker. */
    public const int MAX_SIGNALS_PER_USER = 20;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private SignalRepository $signalRepository,
        private InboxEntryRepository $inboxEntryRepository,
        private InboxManager $inboxManager,
        private ActorAuthorizationChecker $authorizationChecker,
        private TransactionRunner $transactionRunner,
        private ValidatorInterface $validator,
    ) {
    }

    public function find(View $view): ?Signal
    {
        return $this->signalRepository->findOneByView($view);
    }

    /**
     * Whether $user receives the signal: targeted, member of a targeted group or subscribed, and not muted.
     */
    public function isReceivedBy(Signal $signal, User $user): bool
    {
        return $this->signalRepository->isReceivedBy($signal, $user);
    }

    /**
     * State of the signal of each view for the actor's user, without evaluating it: whether they receive it or muted
     * it, and their open inbox entry and its count, told only when the actor may read the items of the view
     * (ViewVoter::READ_ITEMS, as SignalInboxProducer). One query per kind of state, whatever the number of views.
     *
     * @param list<View> $views
     *
     * @return array<int, array{recipient: bool, muted: bool, open: bool, count: int|null}> by view id, views without
     *                                                                                      signal left out
     */
    public function readerStates(Actor $actor, array $views): array
    {
        $user = self::user($actor);
        $signals = $this->signalRepository->findByViews($views);
        if ([] === $signals) {
            return [];
        }
        $signalIds = array_values(array_map(fn (Signal $signal) => (int) $signal->getId(), $signals));
        $received = array_flip($this->signalRepository->findIdsReceivedBy($user, $signalIds));
        $muted = array_flip($this->signalRepository->findIdsMutedBy($user, $signalIds));
        $counts = $this->inboxEntryRepository->findOpenCountsBySources(
            $user,
            SignalInboxProducer::TYPE,
            View::class,
            array_map(strval(...), array_keys($signals)),
        );

        $states = [];
        foreach ($signals as $viewId => $signal) {
            $open = \array_key_exists((string) $viewId, $counts)
                && $this->authorizationChecker->isGranted($actor, ViewVoter::READ_ITEMS, $signal->getView());
            $states[$viewId] = [
                'recipient' => isset($received[(int) $signal->getId()]),
                'muted' => isset($muted[(int) $signal->getId()]),
                'open' => $open,
                'count' => $open ? $counts[(string) $viewId] : null,
            ];
        }

        return $states;
    }

    /**
     * @throws AccessDeniedException when the actor may not edit the view, or target other users without
     *                               ROLE_ACCESS_SHARED_VIEWS
     */
    public function checkSave(Actor $actor, View $view, SignalInput $input): CheckResult
    {
        return $this->resolve($actor, $view, $input)[0];
    }

    /**
     * Creates the signal of the view, or replaces its definition (subscriptions and mutes are kept).
     *
     * @throws ReadOnlyActorException|AccessDeniedException|ValidationFailedException
     */
    public function save(Actor $actor, View $view, SignalInput $input): Signal
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        [$result, $users, $groups] = $this->resolve($actor, $view, $input);
        $result->throwIfInvalid($input);

        return $this->transactionRunner->run(function () use ($view, $input, $users, $groups): Signal {
            $signal = $this->find($view);
            if (null === $signal) {
                $signal = new Signal($view);
                $this->entityManager->persist($signal);
            }
            $signal->define(SignalFrequency::from($input->frequency), InboxPriority::from($input->priority), $users, $groups);
            $this->entityManager->flush();

            return $signal;
        });
    }

    /**
     * @throws AccessDeniedException when the actor may not edit the view
     */
    public function checkDelete(Actor $actor, Signal $signal): CheckResult
    {
        $view = $signal->getView();
        $this->authorizationChecker->denyAccessUnlessGranted($actor, ViewVoter::EDIT, $view);

        return new CheckResult(changes: ['views/'.$view->getId().'/signal' => ['from' => $signal->getFrequency()->value, 'to' => null]]);
    }

    /**
     * Deletes the signal and the inbox entries it raised; the view is kept.
     *
     * @throws ReadOnlyActorException|AccessDeniedException
     */
    public function delete(Actor $actor, Signal $signal): void
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkDelete($actor, $signal);

        $this->transactionRunner->run(function () use ($signal): void {
            $this->inboxManager->removeForSource(SignalInboxProducer::TYPE, $signal->getView());
            $this->entityManager->remove($signal);
            $this->entityManager->flush();
        });
    }

    /**
     * The actor's user receives the signal, even when not targeted, as long as they may read its view.
     *
     * @throws ReadOnlyActorException|AccessDeniedException
     */
    public function subscribe(Actor $actor, Signal $signal): void
    {
        $user = $this->ownUser($actor, $signal);
        $this->transactionRunner->run(function () use ($signal, $user): void {
            $signal->subscribe($user);
            $this->entityManager->flush();
        });
    }

    /**
     * The actor's user no longer receives the signal, even when targeted; their open entry is resolved.
     *
     * @throws ReadOnlyActorException|AccessDeniedException
     */
    public function mute(Actor $actor, Signal $signal): void
    {
        $user = $this->ownUser($actor, $signal);
        $this->transactionRunner->run(function () use ($signal, $user): void {
            $signal->mute($user);
            $this->inboxManager->resolve($user, SignalInboxProducer::TYPE, $signal->getView());
        });
    }

    /**
     * @return array{CheckResult, list<User>, list<Group>}
     */
    private function resolve(Actor $actor, View $view, SignalInput $input): array
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, ViewVoter::EDIT, $view);
        $user = self::user($actor);
        $violations = $this->validator->validate($input);
        if (0 !== $violations->count()) {
            return [new CheckResult($violations), [], []];
        }

        $userIds = array_values(array_unique($input->users));
        $groupIds = array_values(array_unique($input->groups));
        if ([] === $userIds && [] === $groupIds) {
            $userIds = [(int) $user->getId()];
        }
        // Scope first: ids are only looked up for an actor allowed to target other users (no enumeration).
        if ([] !== $groupIds || [(int) $user->getId()] !== $userIds) {
            if (!$view->isShared()) {
                $violations->add(new ConstraintViolation('The signal of a personal view only targets its owner.', null, [], $input, 'users', $input->users));

                return [new CheckResult($violations), [], []];
            }
            $this->authorizationChecker->denyAccessUnlessGranted($actor, ViewVoter::SHARED_VIEWS_ROLE);
        }
        $users = [] !== $userIds ? $this->entityManager->getRepository(User::class)->findBy(['id' => $userIds]) : [];
        $groups = [] !== $groupIds ? $this->entityManager->getRepository(Group::class)->findBy(['id' => $groupIds]) : [];
        if (\count($users) !== \count($userIds)) {
            $violations->add(new ConstraintViolation('A user does not exist.', null, [], $input, 'users', $input->users));
        }
        if (\count($groups) !== \count($groupIds)) {
            $violations->add(new ConstraintViolation('A group does not exist.', null, [], $input, 'groups', $input->groups));
        }

        $signal = $this->find($view);
        $owner = $view->getOwner();
        // ponytail: soft cap, concurrent creations may exceed it by a few signals; a lock per owner if it matters.
        if (null === $signal && null !== $owner && $this->signalRepository->countByViewOwner($owner) >= self::MAX_SIGNALS_PER_USER) {
            $violations->add(new ConstraintViolation(\sprintf('The owner of this view already has %d signals, the maximum: delete one first.', self::MAX_SIGNALS_PER_USER), null, [], $input, '', null));
        }
        $path = 'views/'.$view->getId().'/signal/';
        $changes = [];
        foreach ([
            'frequency' => [$signal?->getFrequency()->value, $input->frequency],
            'priority' => [$signal?->getPriority()->value, $input->priority],
            'users' => [self::ids($signal?->getUsers()), self::ids($users)],
            'groups' => [self::ids($signal?->getGroups()), self::ids($groups)],
        ] as $field => [$from, $to]) {
            if ($from !== $to) {
                $changes[$path.$field] = ['from' => $from, 'to' => $to];
            }
        }

        return [new CheckResult($violations, $changes), array_values($users), array_values($groups)];
    }

    private function ownUser(Actor $actor, Signal $signal): User
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->authorizationChecker->denyAccessUnlessGranted($actor, ViewVoter::READ, $signal->getView());

        return self::user($actor);
    }

    private static function user(Actor $actor): User
    {
        $user = $actor->token?->getUser();
        if (!$user instanceof User || null === $user->getId()) {
            throw new \LogicException('A signal is read or edited by a user.');
        }

        return $user;
    }

    /**
     * @param iterable<User|Group>|null $entities
     *
     * @return list<int>|null sorted ids
     */
    private static function ids(?iterable $entities): ?array
    {
        if (null === $entities) {
            return null;
        }
        $ids = [];
        foreach ($entities as $entity) {
            $ids[] = (int) $entity->getId();
        }
        sort($ids);

        return $ids;
    }
}
