<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Behavior\Fixtures\State;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\ApiBundle\Admin\Version\AdminVersionReverterInterface;
use RZ\Roadiz\ApiBundle\Tests\Behavior\Fixtures\Entity\BehaviorThing;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Repository\UserLogEntryRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;

/**
 * Restores the `title` of a BehaviorThing version (ROLE_ACCESS_VERSIONS and EDIT voted on behalf of the actor).
 */
final readonly class BehaviorThingVersionReverter implements AdminVersionReverterInterface
{
    public function __construct(
        private UserLogEntryRepository $userLogEntryRepository,
        private ActorAuthorizationChecker $authorizationChecker,
        private EntityManagerInterface $entityManager,
    ) {
    }

    #[\Override]
    public function supports(string $class): bool
    {
        return is_a($class, BehaviorThing::class, true);
    }

    #[\Override]
    public function check(Actor $actor, object $subject, int $version): CheckResult
    {
        \assert($subject instanceof BehaviorThing);
        $this->authorizationChecker->denyAccessUnlessGranted($actor, 'ROLE_ACCESS_VERSIONS');
        $this->authorizationChecker->denyAccessUnlessGranted($actor, 'EDIT', $subject);
        $title = $this->title($subject, $version);

        return new CheckResult(changes: $title === $subject->title ? [] : ['title' => ['from' => $subject->title, 'to' => $title]]);
    }

    #[\Override]
    public function revert(Actor $actor, object $subject, int $version): void
    {
        \assert($subject instanceof BehaviorThing);
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->check($actor, $subject, $version);
        $subject->title = $this->title($subject, $version);
        $this->entityManager->flush();
    }

    private function title(BehaviorThing $subject, int $version): string
    {
        $title = $this->userLogEntryRepository->findVersionState($subject, (string) $subject->id, $version)[1]['title'] ?? null;

        return \is_string($title) ? $title : $subject->title;
    }
}
