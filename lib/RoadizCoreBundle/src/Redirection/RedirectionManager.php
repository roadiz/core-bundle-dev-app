<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Redirection;

use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Effect\UniqueViolations;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\Redirection;
use RZ\Roadiz\CoreBundle\Event\Redirection\PostCreatedRedirectionEvent;
use RZ\Roadiz\CoreBundle\Event\Redirection\PostDeletedRedirectionEvent;
use RZ\Roadiz\CoreBundle\Event\Redirection\PostUpdatedRedirectionEvent;
use RZ\Roadiz\CoreBundle\Routing\PathResolverInterface;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\RedirectionVoter;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Creates, updates and removes redirections on behalf of an actor.
 *
 * Every redirection is voted by RedirectionVoter (CREATE, EDIT, DELETE). A redirection to a node-source also requires
 * NodeVoter::READ on that node-source, unless the actor is granted NodeVoter::EDIT_BASE_CONTENT on it, which is
 * enough on its own as its URL is base content. An update is voted on the redirection before and after the change.
 *
 * Redirections are matched before pages: an actor who is not granted by RedirectionVoter may not give a redirection the
 * path of a page whose node-source it may not edit (a violation on "query"). The path is resolved as a request for it
 * would be (case, trailing slash, parent segments, locale prefix), published pages and home page included.
 *
 * Values are validated on a detached copy (unique query, type 301 or 302).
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
        #[Autowire(service: 'roadiz_core.path_resolvers.nodes_sources')]
        private PathResolverInterface $nodesSourcesPathResolver,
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
    public function checkDelete(Actor $actor, Redirection $redirection): CheckResult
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
    public function delete(Actor $actor, Redirection $redirection): void
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkDelete($actor, $redirection);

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

        $violations = UniqueViolations::withoutOwnDuplicates($this->validator->validate($copy), $redirection);
        if (
            $copy->getQuery() !== $redirection?->getQuery()
            && !$this->authorizationChecker->isGranted($actor, null === $redirection ? RedirectionVoter::CREATE : RedirectionVoter::EDIT, $copy)
            && $this->isPathOfAnotherPage($actor, $copy->getQuery())
        ) {
            $violations->add(new ConstraintViolation(
                $this->translator->trans('redirection.query.path_of_another_page', [], 'validators'),
                'redirection.query.path_of_another_page',
                [],
                $copy,
                'query',
                $copy->getQuery(),
            ));
        }

        $from = null !== $redirection ? self::values($redirection) : [];
        $changes = CheckResult::diff(self::path($redirection), $from, self::values($copy));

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

    /**
     * Whether the path is the address of a page the actor may not edit.
     */
    private function isPathOfAnotherPage(Actor $actor, string $path): bool
    {
        try {
            // Same formats and same path as NodeUrlMatcher: both match the decoded path of the request.
            $source = $this->nodesSourcesPathResolver->resolvePath($path, ['xml', 'json', 'pdf', 'html'], allowRootPaths: true, allowNonReachableNodes: false)->getResource();
        } catch (ResourceNotFoundException) {
            return false;
        }

        return $source instanceof NodesSources && !$this->authorizationChecker->isGranted($actor, NodeVoter::EDIT_BASE_CONTENT, $source);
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
        $this->logger->info($this->translator->trans($message, ['%query%' => $redirection->getQuery()]), $actor->logContext($redirection->getRedirectNodeSource() ?? $redirection));
    }

    private function manager(): ObjectManager
    {
        return $this->managerRegistry->getManagerForClass(Redirection::class)
            ?? throw new \LogicException('No entity manager for redirections.');
    }
}
