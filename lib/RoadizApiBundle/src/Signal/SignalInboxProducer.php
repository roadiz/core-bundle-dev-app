<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Signal;

use RZ\Roadiz\ApiBundle\Admin\Listing\AdminListingRegistry;
use RZ\Roadiz\ApiBundle\Entity\InboxEntry;
use RZ\Roadiz\ApiBundle\Entity\View;
use RZ\Roadiz\ApiBundle\Inbox\InboxEntryDescription;
use RZ\Roadiz\ApiBundle\Inbox\InboxProducerInterface;
use RZ\Roadiz\ApiBundle\Repository\ViewRepository;
use RZ\Roadiz\ApiBundle\Security\ViewVoter;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;

/**
 * Inbox entries of signals (SignalEvaluator): the source is the view of the signal, the label its name, the link
 * its items. Hidden from a reader who may no longer read the view or its listing: the count was evaluated with the
 * recipient's roles (SignalEvaluator), which a token without administration does not hold.
 */
final readonly class SignalInboxProducer implements InboxProducerInterface
{
    public const string TYPE = 'signal';

    public function __construct(
        private ViewRepository $viewRepository,
        private ActorAuthorizationChecker $authorizationChecker,
        private AdminListingRegistry $listings,
    ) {
    }

    #[\Override]
    public function getType(): string
    {
        return self::TYPE;
    }

    #[\Override]
    public function getSourceClass(): string
    {
        return View::class;
    }

    #[\Override]
    public function describe(Actor $actor, InboxEntry $entry): ?InboxEntryDescription
    {
        $view = $this->viewRepository->find((int) $entry->getSourceId());
        if (
            null === $view
            || !$this->authorizationChecker->isGranted($actor, ViewVoter::READ, $view)
            || true !== $this->listings->get($view->getResourceClass(), $view->getOperation())?->isGranted($actor)
        ) {
            return null;
        }

        return new InboxEntryDescription($view->getName(), '/api/admin/views/'.$view->getId().'/items');
    }
}
