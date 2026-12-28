<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Preferences;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\ApiBundle\Entity\UserPreferences;
use RZ\Roadiz\ApiBundle\Repository\UserPreferencesRepository;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\UserVoter;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Replaces the back-office preferences of a user, on behalf of an actor (UserVoter::EDIT on the user).
 *
 * The document is opaque: any JSON object whose encoded size does not exceed
 * `roadiz_api.admin.preferences_max_size` bytes.
 *
 * @internal
 */
final readonly class UserPreferencesManager
{
    public function __construct(
        private ManagerRegistry $managerRegistry,
        private UserPreferencesRepository $userPreferencesRepository,
        private ActorAuthorizationChecker $authorizationChecker,
        private TransactionRunner $transactionRunner,
        #[Autowire(param: 'roadiz_api.admin.preferences_max_size')]
        private int $maxSize,
    ) {
    }

    /**
     * @param array<mixed> $preferences decoded JSON document
     *
     * @throws AccessDeniedException when the actor may not edit the user
     */
    public function checkUpdate(Actor $actor, User $user, array $preferences): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, UserVoter::EDIT, $user);

        $violations = new ConstraintViolationList();
        if ([] !== $preferences && array_is_list($preferences)) {
            $violations->add(new ConstraintViolation('This value should be a JSON object.', null, [], $preferences, 'preferences', $preferences));
        }
        $size = \strlen(json_encode($preferences, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));
        if ($size > $this->maxSize) {
            $violations->add(new ConstraintViolation(
                \sprintf('The preferences take %d bytes, more than the maximum of %d bytes.', $size, $this->maxSize),
                null,
                [],
                $preferences,
                'preferences',
                $size,
            ));
        }

        return new CheckResult($violations);
    }

    /**
     * @param array<mixed> $preferences decoded JSON document
     *
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not edit the user
     * @throws ValidationFailedException when the document is not a JSON object or is too large
     */
    public function update(Actor $actor, User $user, array $preferences): UserPreferences
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkUpdate($actor, $user, $preferences)->throwIfInvalid($preferences);

        return $this->transactionRunner->run(function () use ($user, $preferences): UserPreferences {
            $userPreferences = $this->userPreferencesRepository->findOneByUser($user);
            if (null === $userPreferences) {
                $userPreferences = new UserPreferences($user);
                $this->managerRegistry->getManagerForClass(UserPreferences::class)?->persist($userPreferences);
            }
            /* @var array<string, mixed> $preferences */
            $userPreferences->setPreferences($preferences);

            return $userPreferences;
        });
    }
}
