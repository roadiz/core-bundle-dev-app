<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminPreferences;
use RZ\Roadiz\ApiBundle\Entity\UserPreferences;
use RZ\Roadiz\ApiBundle\Repository\UserPreferencesRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\User;

/**
 * `GET|PUT /api/admin/me/preferences`: the current user's preferences, an empty object until saved.
 *
 * @implements ProviderInterface<AdminPreferences>
 *
 * @internal
 */
final readonly class PreferencesProvider implements ProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private UserPreferencesRepository $userPreferencesRepository,
    ) {
    }

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): AdminPreferences
    {
        $user = $this->adminAuthentication->getUser();

        return self::toResource($user, $this->userPreferencesRepository->findOneByUser($user));
    }

    public static function toResource(User $user, ?UserPreferences $userPreferences): AdminPreferences
    {
        return new AdminPreferences(
            $user,
            new \ArrayObject($userPreferences?->getPreferences() ?? []),
            $userPreferences?->getUpdatedAt()->format(\DATE_ATOM),
        );
    }
}
