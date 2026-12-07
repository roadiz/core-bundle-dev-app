<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Node;

use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\UrlAlias;
use RZ\Roadiz\CoreBundle\Event\UrlAlias\UrlAliasCreatedEvent;
use RZ\Roadiz\CoreBundle\Event\UrlAlias\UrlAliasDeletedEvent;
use RZ\Roadiz\CoreBundle\Event\UrlAlias\UrlAliasUpdatedEvent;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Adds, changes and removes the URL aliases of node-sources on behalf of an actor, who must be granted
 * NodeVoter::EDIT_BASE_CONTENT on the node-source: like its title, an alias defines its public URL.
 *
 * Aliases are slugified, then validated on a detached alias: not blank, at most 250 characters, not already used
 * by another alias or node name. Changes are saved in one transaction; UrlAlias*Event are dispatched after the
 * flush, inside the transaction. The meta fields are changed by NodesSourcesUpdater, redirections by
 * RedirectionManager.
 */
final readonly class NodeSeoManager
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
     * @throws AccessDeniedException when the actor may not change the node-source base content
     */
    public function checkAddAlias(Actor $actor, NodesSources $source, string $alias): CheckResult
    {
        return $this->plan($actor, $source, null, $alias)[0];
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not change the node-source base content
     * @throws ValidationFailedException when the alias is invalid or already used
     */
    public function addAlias(Actor $actor, NodesSources $source, string $alias): UrlAlias
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        [$result, $urlAlias] = $this->plan($actor, $source, null, $alias);
        $result->throwIfInvalid($alias);

        return $this->transactionRunner->run(function () use ($actor, $source, $urlAlias): UrlAlias {
            $source->addUrlAlias($urlAlias);
            $manager = $this->manager();
            $manager->persist($urlAlias);
            $manager->flush();
            $this->eventDispatcher->dispatch(new UrlAliasCreatedEvent($urlAlias));
            $this->log($actor, $this->translator->trans('url_alias.%alias%.created.%translation%', [
                '%alias%' => $urlAlias->getAlias(),
                '%translation%' => $source->getTranslation()->getName(),
            ]), $source);

            return $urlAlias;
        });
    }

    /**
     * @throws AccessDeniedException when the actor may not change the node-source base content
     */
    public function checkUpdateAlias(Actor $actor, UrlAlias $urlAlias, string $alias): CheckResult
    {
        return $this->plan($actor, $urlAlias->getNodeSource(), $urlAlias, $alias)[0];
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not change the node-source base content
     * @throws ValidationFailedException when the alias is invalid or already used
     */
    public function updateAlias(Actor $actor, UrlAlias $urlAlias, string $alias): UrlAlias
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        [$result, $copy] = $this->plan($actor, $urlAlias->getNodeSource(), $urlAlias, $alias);
        $result->throwIfInvalid($alias);
        if ([] === $result->changes) {
            return $urlAlias;
        }

        return $this->transactionRunner->run(function () use ($actor, $urlAlias, $copy): UrlAlias {
            $urlAlias->setAlias($copy->getAlias());
            $this->manager()->flush();
            $this->eventDispatcher->dispatch(new UrlAliasUpdatedEvent($urlAlias));
            $this->log($actor, $this->translator->trans('url_alias.%alias%.updated', [
                '%alias%' => $urlAlias->getAlias(),
            ]), $urlAlias->getNodeSource());

            return $urlAlias;
        });
    }

    /**
     * @throws AccessDeniedException when the actor may not change the node-source base content
     */
    public function checkAliasRemoval(Actor $actor, UrlAlias $urlAlias): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeVoter::EDIT_BASE_CONTENT, $urlAlias->getNodeSource());

        return new CheckResult(changes: [
            self::path($urlAlias) => ['from' => $urlAlias->getAlias(), 'to' => null],
        ]);
    }

    /**
     * @throws ReadOnlyActorException when the actor is read-only
     * @throws AccessDeniedException  when the actor may not change the node-source base content
     */
    public function removeAlias(Actor $actor, UrlAlias $urlAlias): void
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkAliasRemoval($actor, $urlAlias);

        $this->transactionRunner->run(function () use ($actor, $urlAlias): void {
            $source = $urlAlias->getNodeSource();
            $source->getUrlAliases()->removeElement($urlAlias);
            $manager = $this->manager();
            $manager->remove($urlAlias);
            $manager->flush();
            $this->eventDispatcher->dispatch(new UrlAliasDeletedEvent($urlAlias));
            $this->log($actor, $this->translator->trans('url_alias.%alias%.deleted', [
                '%alias%' => $urlAlias->getAlias(),
            ]), $source);
        });
    }

    /**
     * @return array{CheckResult, UrlAlias} the check result and the detached alias holding the new value
     */
    private function plan(Actor $actor, NodesSources $source, ?UrlAlias $urlAlias, string $alias): array
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeVoter::EDIT_BASE_CONTENT, $source);
        $copy = (new UrlAlias())->setNodeSource($source)->setAlias($alias);
        if (null !== $urlAlias && $urlAlias->getAlias() === $copy->getAlias()) {
            return [new CheckResult(), $copy];
        }

        return [
            new CheckResult($this->validator->validate($copy), [
                self::path($urlAlias) => ['from' => $urlAlias?->getAlias(), 'to' => $copy->getAlias()],
            ]),
            $copy,
        ];
    }

    private static function path(?UrlAlias $urlAlias): string
    {
        return sprintf('url_aliases/%s/alias', $urlAlias?->getId() ?? 'new');
    }

    private function log(Actor $actor, string $message, NodesSources $source): void
    {
        $context = ['entity' => $source];
        if ($actor->isSystem()) {
            $context['username'] = 'system';
        }
        $this->logger->info($message, $context);
    }

    private function manager(): ObjectManager
    {
        return $this->managerRegistry->getManagerForClass(UrlAlias::class)
            ?? throw new \LogicException('No entity manager for URL aliases.');
    }
}
