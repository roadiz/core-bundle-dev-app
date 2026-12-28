<?php

declare(strict_types=1);

namespace App\Tests\Helper;

use Psr\Container\ContainerInterface;
use RZ\Roadiz\Core\AbstractEntities\PersistableInterface;
use RZ\Roadiz\CoreBundle\Entity\Redirection;
use RZ\Roadiz\CoreBundle\ListManager\EntityListManagerFactoryInterface;
use RZ\Roadiz\CoreBundle\Security\LogTrail;
use RZ\Roadiz\RozierBundle\Controller\AbstractAdminController;
use RZ\Roadiz\RozierBundle\Form\RedirectionType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * A third-party AbstractAdminController recording its writes, whose hooks call an application service when $service.
 *
 * @extends AbstractAdminController<Redirection>
 */
final class RedirectionHooksController extends AbstractAdminController
{
    /** @var list<string> */
    public array $calls = [];
    private bool $service = false;

    public static function create(ContainerInterface $container, bool $service): self
    {
        $controller = new self(
            $container->get('router'),
            $container->get(EntityListManagerFactoryInterface::class),
            $container->get('doctrine'),
            $container->get('translator'),
            $container->get(LogTrail::class),
            $container->get('event_dispatcher'),
        );
        $controller->setContainer($container);
        $controller->service = $service;

        return $controller;
    }

    #[\Override]
    protected function handleItemUpdate(PersistableInterface $item): void
    {
        $this->service ? $this->calls[] = 'service update' : parent::handleItemUpdate($item);
    }

    #[\Override]
    protected function handleItemDeletion(PersistableInterface $item): void
    {
        $this->service ? $this->calls[] = 'service delete' : parent::handleItemDeletion($item);
    }

    #[\Override]
    protected function publishItemConfirmMessage(Request $request, string $message, PersistableInterface $item): void
    {
        if ($this->service) {
            $this->addFlash('confirm', $message);

            return;
        }
        $this->calls[] = 'logged';
        parent::publishItemConfirmMessage($request, $message, $item);
    }

    #[\Override]
    protected function createCreateEvent(PersistableInterface $item): ?Event
    {
        return $this->record('create');
    }

    #[\Override]
    protected function createPostCreateEvent(PersistableInterface $item): ?Event
    {
        return $this->record('created');
    }

    #[\Override]
    protected function createUpdateEvent(PersistableInterface $item): ?Event
    {
        return $this->record('update');
    }

    #[\Override]
    protected function createPostUpdateEvent(PersistableInterface $item): ?Event
    {
        return $this->record('updated');
    }

    #[\Override]
    protected function createDeleteEvent(PersistableInterface $item): ?Event
    {
        return $this->record('delete');
    }

    #[\Override]
    protected function createPostDeleteEvent(PersistableInterface $item): ?Event
    {
        return $this->record('deleted');
    }

    private function record(string $call): null
    {
        $this->calls[] = $call;

        return null;
    }

    #[\Override]
    protected function supports(PersistableInterface $item): bool
    {
        return $item instanceof Redirection;
    }

    #[\Override]
    protected function getNamespace(): string
    {
        return 'redirection';
    }

    #[\Override]
    protected function createEmptyItem(Request $request): Redirection
    {
        return new Redirection();
    }

    #[\Override]
    protected function getTemplateFolder(): string
    {
        return '@RoadizRozier/redirections';
    }

    #[\Override]
    protected function getRequiredRole(): string
    {
        return 'ROLE_ACCESS_REDIRECTIONS';
    }

    #[\Override]
    protected function getEntityClass(): string
    {
        return Redirection::class;
    }

    #[\Override]
    protected function getFormType(): string
    {
        return RedirectionType::class;
    }

    #[\Override]
    protected function getDefaultRouteName(): string
    {
        return 'redirectionsHomePage';
    }

    #[\Override]
    protected function getEditRouteName(): string
    {
        return 'redirectionsEditPage';
    }

    #[\Override]
    protected function getEntityName(PersistableInterface $item): string
    {
        return $item instanceof Redirection ? $item->getQuery() : '';
    }
}
