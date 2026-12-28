<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Explorer\Provider;

use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Explorer\AbstractDoctrineExplorerProvider;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('roadiz.explorer_provider')]
final class UsersProvider extends AbstractDoctrineExplorerProvider
{
    #[\Override]
    protected function getProvidedClassname(): string
    {
        return User::class;
    }

    #[\Override]
    protected function getDefaultCriteria(): array
    {
        return [];
    }

    #[\Override]
    protected function getDefaultOrdering(): array
    {
        return ['username' => 'ASC'];
    }

    #[\Override]
    public function supports(mixed $item): bool
    {
        if ($item instanceof User) {
            return true;
        }

        return false;
    }
}

// Defined with the class: instanceof and type declarations never autoload the former name.
class_alias(UsersProvider::class, 'RZ\Roadiz\RozierBundle\Explorer\Provider\UsersProvider');
