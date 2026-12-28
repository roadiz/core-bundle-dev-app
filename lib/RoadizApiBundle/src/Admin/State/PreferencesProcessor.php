<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminPreferences;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminPreferencesInput;
use RZ\Roadiz\ApiBundle\Preferences\UserPreferencesManager;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Security\Actor;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * `PUT /api/admin/me/preferences`: replaces the current user's preferences (UserPreferencesManager).
 *
 * @implements ProcessorInterface<AdminPreferencesInput, AdminPreferences>
 *
 * @internal
 */
final readonly class PreferencesProcessor implements ProcessorInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private TokenStorageInterface $tokenStorage,
        private UserPreferencesManager $userPreferencesManager,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminPreferences
    {
        if (!$data instanceof AdminPreferencesInput) {
            throw new \LogicException(\sprintf('Expected %s.', AdminPreferencesInput::class));
        }
        $user = $this->adminAuthentication->getUser();
        $token = $this->tokenStorage->getToken() ?? throw new \LogicException('No security token.');

        try {
            $userPreferences = $this->userPreferencesManager->update(Actor::fromToken($token), $user, $data->preferences);
        } catch (ValidationFailedException $exception) {
            throw new ValidationException($exception->getViolations());
        }

        return PreferencesProvider::toResource($user, $userPreferences);
    }
}
