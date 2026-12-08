<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Redirection;

use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Redirection;
use RZ\Roadiz\CoreBundle\Event\Redirection\PostCreatedRedirectionEvent;
use RZ\Roadiz\CoreBundle\Event\Redirection\PostDeletedRedirectionEvent;
use RZ\Roadiz\CoreBundle\Event\Redirection\PostUpdatedRedirectionEvent;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\RedirectionVoter;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Creates, updates and removes redirections on behalf of an actor.
 *
 * Every redirection is voted by RedirectionVoter (CREATE, EDIT, DELETE). A redirection to a node-source also requires
 * NodeVoter::READ on that node-source, unless the actor is granted NodeVoter::EDIT_BASE_CONTENT on it, which is
 * enough on its own as its URL is base content. An update is voted on the redirection before and after the change. Values are validated on a detached copy (unique query, type 301 or 302).
 * Changes are saved in one transaction; the Post*RedirectionEvent are dispatched after the flush, inside the
 * transaction.
 */
final readonly class RedirectionManager
{
    public function __construct(
        private ValidatorInterface $validator,
        private ManagerRegistry $managerRegistry,
        private ActorAuthorizationChecker $authorizationChecker,
        private TransactionRunner $transactionRunner,
        private EventDispatcherInterface $eventDispatcher,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @throws AccessDeniedException when the actor may not create the redirection
     */
    public function checkCreate(Actor $actor, RedirectionInput $input): CheckResult
    {
        return $this->plan($actor, null, $input)[0];
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not create the redirection
     * @throws ValidationFailedException when a value is invalid
     */
    public function create(Actor $actor, RedirectionInput $input): Redirection
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        [$result, $redirection] = $this->plan($actor, null, $input);
        $result->throwIfInvalid($input);

        return $this->transactionRunner->run(function () use ($actor, $redirection): Redirection {
            $manager = $this->manager();
            $manager->persist($redirection);
            $manager->flush();
            $this->eventDispatcher->dispatch(new PostCreatedRedirectionEvent($redirection));
            $this->log($actor, 'redirection.%query%.created', $redirection);

            return $redirection;
        });
    }

    /**
     * @throws AccessDeniedException when the actor may not change the redirection
     */
    public function checkUpdate(Actor $actor, Redirection $redirection, RedirectionInput $input): CheckResult
    {
        return $this->plan($actor, $redirection, $input)[0];
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not change the redirection
     * @throws ValidationFailedException when a value is invalid
     */
    public function update(Actor $actor, Redirection $redirection, RedirectionInput $input): Redirection
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        [$result] = $this->plan($actor, $redirection, $input);
        $result->throwIfInvalid($input);
        if ([] === $result->changes) {
            return $redirection;
        }

        return $this->transactionRunner->run(function () use ($actor, $redirection, $input): Redirection {
            self::apply($redirection, $input);
            $this->manager()->flush();
            $this->eventDispatcher->dispatch(new PostUpdatedRedirectionEvent($redirection));
            $this->log($actor, 'redirection.%query%.updated', $redirection);

            return $redirection;
        });
    }

    /**
     * @throws AccessDeniedException when the actor may not remove the redirection
     */
    public function checkRemoval(Actor $actor, Redirection $redirection): CheckResult
    {
        $this->authorize($actor, $redirection, RedirectionVoter::DELETE);

        return new CheckResult(changes: [
            self::path($redirection).'query' => ['from' => $redirection->getQuery(), 'to' => null],
        ]);
    }

    /**
     * @throws ReadOnlyActorException when the actor is read-only
     * @throws AccessDeniedException  when the actor may not remove the redirection
     */
    public function remove(Actor $actor, Redirection $redirection): void
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkRemoval($actor, $redirection);

        $this->transactionRunner->run(function () use ($actor, $redirection): void {
            $manager = $this->manager();
            $manager->remove($redirection);
            $manager->flush();
            $this->eventDispatcher->dispatch(new PostDeletedRedirectionEvent($redirection));
            $this->log($actor, 'redirection.%query%.deleted', $redirection);
        });
    }

    /**
     * @return array{CheckResult, Redirection} the check result and the detached redirection holding the new values
     */
    private function plan(Actor $actor, ?Redirection $redirection, RedirectionInput $input): array
    {
        $copy = self::apply(new Redirection(), $input);
        if (null === $redirection) {
            $this->authorize($actor, $copy, RedirectionVoter::CREATE);
        } else {
            $this->authorize($actor, $redirection, RedirectionVoter::EDIT);
            $this->authorize($actor, $copy, RedirectionVoter::EDIT);
        }

        $violations = new ConstraintViolationList();
        foreach ($this->validator->validate($copy) as $violation) {
            if (self::isOwnDuplicate($violation, $redirection)) {
                continue;
            }
            $violations->add($violation);
        }

        $from = null !== $redirection ? self::values($redirection) : [];
        $changes = [];
        foreach (self::values($copy) as $field => $to) {
            if (($from[$field] ?? null) !== $to) {
                $changes[self::path($redirection).$field] = ['from' => $from[$field] ?? null, 'to' => $to];
            }
        }

        return [new CheckResult($violations, $changes), $copy];
    }

    private function authorize(Actor $actor, Redirection $redirection, string $attribute): void
    {
        $target = $redirection->getRedirectNodeSource();
        if (null !== $target && $this->authorizationChecker->isGranted($actor, NodeVoter::EDIT_BASE_CONTENT, $target)) {
            return;
        }
        $this->authorizationChecker->denyAccessUnlessGranted($actor, $attribute, $redirection);
        if (null !== $target) {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeVoter::READ, $target);
        }
    }

    private static function apply(Redirection $redirection, RedirectionInput $input): Redirection
    {
        return $redirection
            ->setQuery($input->query)
            ->setRedirectUri($input->redirectUri)
            ->setType($input->type)
            ->setRedirectNodeSource($input->redirectNodeSource);
    }

    /**
     * @return array{query: string, redirectUri: string|null, type: int, redirectNodeSource: int|string|null}
     */
    private static function values(Redirection $redirection): array
    {
        return [
            'query' => $redirection->getQuery(),
            'redirectUri' => $redirection->getRedirectUri(),
            'type' => $redirection->getType(),
            'redirectNodeSource' => $redirection->getRedirectNodeSource()?->getId(),
        ];
    }

    private static function path(?Redirection $redirection): string
    {
        return sprintf('redirections/%s/', $redirection?->getId() ?? 'new');
    }

    private function log(Actor $actor, string $message, Redirection $redirection): void
    {
        $context = ['entity' => $redirection->getRedirectNodeSource() ?? $redirection];
        if ($actor->isSystem()) {
            $context['username'] = 'system';
        }
        $this->logger->info($this->translator->trans($message, ['%query%' => $redirection->getQuery()]), $context);
    }

    private function manager(): ObjectManager
    {
        return $this->managerRegistry->getManagerForClass(Redirection::class)
            ?? throw new \LogicException('No entity manager for redirections.');
    }

    /**
     * Whether $violation is a uniqueness violation found only on $stored itself: the validated copy is not the stored
     * entity, and the database collation may ignore case and accents.
     */
    private static function isOwnDuplicate(ConstraintViolationInterface $violation, ?object $stored): bool
    {
        $found = $violation->getCause();
        if (null === $stored || UniqueEntity::NOT_UNIQUE_ERROR !== $violation->getCode() || !is_iterable($found)) {
            return false;
        }
        foreach ($found as $entity) {
            if ($entity !== $stored) {
                return false;
            }
        }

        return true;
    }
}
