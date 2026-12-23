<?php

declare(strict_types=1);

namespace App\Tests\Helper;

use App\GeneratedEntity\NSPage;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostLoadEventArgs;
use Doctrine\ORM\Events;
use RZ\Roadiz\CoreBundle\Entity\User;

/**
 * A reference whose clone loses its id, as many project entities do. No entity of the dev app is both such an entity
 * and a many-to-one target: listenTo() replaces the main user of the pages Doctrine loads. For requests reading only.
 */
final class IdResettingUser extends User
{
    public static function of(User $user): self
    {
        $copy = new self();
        $copy->id = $user->getId();
        $copy->setUsername($user->getUsername());
        $copy->setEmail($user->getEmail());

        return $copy;
    }

    public static function listenTo(EntityManagerInterface $manager): object
    {
        $listener = new class {
            public function postLoad(PostLoadEventArgs $event): void
            {
                $page = $event->getObject();
                if ($page instanceof NSPage && $page->getMainUser() instanceof User) {
                    $page->setMainUser(IdResettingUser::of($page->getMainUser()));
                }
            }
        };
        // Pages already managed would not be loaded again.
        $manager->clear();
        $manager->getEventManager()->addEventListener(Events::postLoad, $listener);

        return $listener;
    }

    public function __clone()
    {
        $this->id = null;
    }
}
