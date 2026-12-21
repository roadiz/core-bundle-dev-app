<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\DeleteOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminUser;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminUserInput;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Repository\GroupRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\User\UserDetailsInput;
use RZ\Roadiz\CoreBundle\User\UserInput;
use RZ\Roadiz\CoreBundle\User\UserManager;
use RZ\Roadiz\CoreBundle\User\UserSecurityInput;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * `/api/admin/users`: UserManager, which votes UserVoter, refuses to give a group the actor could not give itself, to
 * act on a superadmin unless superadmin, or to leave no active superadmin, and validates the values.
 *
 * - `POST` creates a user (201), invited by email without `plainPassword`;
 * - `PATCH /{id}` is a merge-patch of the identity (`email`, `username`, `locale`, `plainPassword`, `currentPassword`:
 *   UserManager::update, UserVoter::EDIT) and of the details (`publicName`, `firstName`, `lastName`, `company`,
 *   `pictureUrl`: UserManager::updateDetails, UserVoter::EDIT_DETAIL), each only voted when one of its properties is
 *   sent, both saved in one transaction;
 * - `PATCH /{id}/security` is a merge-patch of `enabled`, `locked`, `expiresAt` and `credentialsExpiresAt`;
 * - `DELETE /{id}` removes the user (204).
 *
 * As the back-office forms, strings are trimmed (passwords excepted), empty details are null and `locale` is `en`,
 * `fr` or null, only checked when it changes. Passwords are write-only: never answered, nor part of a dry run or of a
 * violation. Credential changes revoke the personal tokens of the user (ApiTokenRevocationListener). See AdminDryRun.
 *
 * @implements ProcessorInterface<AdminUser|AdminUserInput, AdminUser|JsonResponse|null>
 */
final readonly class UserProcessor implements ProcessorInterface
{
    public const string SECURITY_OPERATION = 'admin_user_security_patch';
    /** Back-office languages of the user form (RozierBundle UserType). */
    private const array LOCALES = ['en', 'fr'];
    private const array IDENTITY_FIELDS = ['email', 'username', 'locale'];
    private const array PASSWORD_FIELDS = ['plainPassword', 'currentPassword'];
    private const array DETAILS_FIELDS = ['publicName', 'firstName', 'lastName', 'company', 'pictureUrl'];
    private const array SECURITY_FIELDS = ['enabled', 'locked', 'expiresAt', 'credentialsExpiresAt'];

    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private UserManager $userManager,
        private GroupRepository $groupRepository,
        private AdminMergePatch $mergePatch,
        private TransactionRunner $transactionRunner,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminUser|JsonResponse|null
    {
        $actor = $this->adminAuthentication->getActor();

        if ($data instanceof AdminUserInput) {
            return $this->create($actor, $data, $context);
        }
        if (!$data instanceof AdminUser) {
            throw new \LogicException(\sprintf('Expected %s.', AdminUser::class));
        }
        $user = $data->getEntity();

        if ($operation instanceof DeleteOperationInterface) {
            return AdminDryRun::run(
                $context,
                fn () => $this->userManager->checkDelete($actor, $user),
                function () use ($actor, $user): null {
                    $this->userManager->delete($actor, $user);

                    return null;
                },
            );
        }

        $patch = AdminMergePatch::body($context['request'] ?? null);
        if (self::SECURITY_OPERATION === $operation->getName()) {
            $input = $this->mergePatch->apply(UserSecurityInput::fromUser($user), $patch, self::SECURITY_FIELDS);

            return AdminDryRun::run(
                $context,
                fn () => $this->userManager->checkUpdateSecurity($actor, $user, $input),
                fn () => AdminUser::fromEntity($this->userManager->updateSecurity($actor, $user, $input)),
            );
        }

        return $this->update($actor, $user, $patch, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function create(Actor $actor, AdminUserInput $data, array $context): AdminUser|JsonResponse
    {
        $input = new UserInput(trim($data->email), trim($data->username), self::locale($data->locale), $data->plainPassword);
        $groups = array_map($this->group(...), array_values(array_unique($data->groups)));
        $check = fn () => self::merge(
            $this->userManager->checkCreate($actor, $input, $groups),
            self::localeCheck(null, $input->locale),
        );

        return AdminDryRun::run($context, $check, function () use ($actor, $input, $groups, $check): AdminUser {
            $check()->throwIfInvalid(null);

            return AdminUser::fromEntity($this->userManager->create($actor, $input, $groups));
        });
    }

    /**
     * @param array<string, mixed> $patch
     * @param array<string, mixed> $context
     */
    private function update(Actor $actor, User $user, array $patch, array $context): AdminUser|JsonResponse
    {
        $identity = null;
        if ([] !== array_intersect_key($patch, array_flip([...self::IDENTITY_FIELDS, ...self::PASSWORD_FIELDS]))) {
            $identity = $this->mergePatch->apply(UserInput::fromUser($user), $patch, self::IDENTITY_FIELDS);
            $identity->email = trim($identity->email);
            $identity->username = trim($identity->username);
            $identity->locale = self::locale($identity->locale);
            [$identity->plainPassword, $identity->currentPassword] = self::passwords($patch);
        }
        $details = null;
        if ([] !== array_intersect_key($patch, array_flip(self::DETAILS_FIELDS))) {
            $details = $this->mergePatch->apply(UserDetailsInput::fromUser($user), $patch, self::DETAILS_FIELDS);
            foreach (self::DETAILS_FIELDS as $field) {
                $value = null !== $details->{$field} ? trim($details->{$field}) : null;
                $details->{$field} = '' !== $value ? $value : null;
            }
        }

        $check = fn () => self::merge(
            null !== $identity ? $this->userManager->checkUpdate($actor, $user, $identity) : new CheckResult(),
            null !== $identity ? self::localeCheck($user->getLocale(), $identity->locale) : new CheckResult(),
            null !== $details ? $this->userManager->checkUpdateDetails($actor, $user, $details) : new CheckResult(),
        );

        return AdminDryRun::run($context, $check, function () use ($actor, $user, $identity, $details, $check): AdminUser {
            $check()->throwIfInvalid(null);

            return AdminUser::fromEntity($this->transactionRunner->run(function () use ($actor, $user, $identity, $details): User {
                if (null !== $identity) {
                    $this->userManager->update($actor, $user, $identity);
                }
                if (null !== $details) {
                    $this->userManager->updateDetails($actor, $user, $details);
                }

                return $user;
            }));
        });
    }

    /**
     * Passwords are strings or null; a violation never holds the sent value.
     *
     * @param array<string, mixed> $patch
     *
     * @return array{string|null, string|null}
     *
     * @throws ValidationException when a password is not a string
     */
    private static function passwords(#[\SensitiveParameter] array $patch): array
    {
        $violations = new ConstraintViolationList();
        $values = [];
        foreach (self::PASSWORD_FIELDS as $field) {
            $value = $patch[$field] ?? null;
            if (null !== $value && !\is_string($value)) {
                $violations->add(new ConstraintViolation('This value should be of type string|null.', null, [], null, $field, null));
                $value = null;
            }
            $values[] = $value;
        }
        if (\count($violations) > 0) {
            throw new ValidationException($violations);
        }

        return [$values[0], $values[1]];
    }

    /**
     * A back-office language, only checked when it changes: a stored value set elsewhere is kept.
     */
    private static function localeCheck(?string $stored, ?string $locale): CheckResult
    {
        if ($locale === $stored || null === $locale || \in_array($locale, self::LOCALES, true)) {
            return new CheckResult();
        }

        return new CheckResult(new ConstraintViolationList([
            new ConstraintViolation('The value you selected is not a valid choice.', null, [], null, 'locale', $locale),
        ]));
    }

    private static function locale(?string $locale): ?string
    {
        $locale = null !== $locale ? trim($locale) : null;

        return '' !== $locale ? $locale : null;
    }

    /**
     * @throws NotFoundHttpException when the group does not exist
     */
    private function group(mixed $id): Group
    {
        $group = \is_int($id) ? $this->groupRepository->find($id) : null;

        return $group instanceof Group ? $group : throw new NotFoundHttpException(\sprintf('Group %s not found.', \is_scalar($id) ? (string) $id : ''));
    }

    private static function merge(CheckResult ...$results): CheckResult
    {
        $violations = new ConstraintViolationList();
        $changes = [];
        $warnings = [];
        foreach ($results as $result) {
            $violations->addAll($result->violations);
            $changes += $result->changes;
            $warnings = [...$warnings, ...$result->warnings];
        }

        return new CheckResult($violations, $changes, $warnings);
    }
}
