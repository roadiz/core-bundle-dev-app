<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\DeleteOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use Doctrine\Common\Collections\ArrayCollection;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminRealm;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminRealmInput;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Realm\RealmInput;
use RZ\Roadiz\CoreBundle\Realm\RealmManager;
use RZ\Roadiz\CoreBundle\Repository\UserRepository;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * Realm writes through RealmManager, which votes RealmManagementVoter, validates the values as the back-office form
 * and logs each write (see AdminDryRun):
 *
 * - `POST /api/admin/realms`: create, 201 with the realm;
 * - `PATCH /api/admin/realms/{id}`: a merge-patch of `name`, `type`, `behaviour`, `plainPassword`, `role`,
 *   `serializationGroup` and `users` (user ids, else 404), 200 with the realm;
 * - `DELETE /api/admin/realms/{id}`: delete, its nodes leave it, 204.
 *
 * The password is write-only: never answered, nor in a dry run, where a given password is always reported as a change
 * without values; a violation never holds it.
 *
 * @implements ProcessorInterface<AdminRealmInput|AdminRealm, AdminRealm|JsonResponse|null>
 */
final readonly class RealmProcessor implements ProcessorInterface
{
    private const array FIELDS = ['name', 'type', 'behaviour', 'role', 'serializationGroup'];

    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private RealmManager $realmManager,
        private UserRepository $userRepository,
        private AdminMergePatch $mergePatch,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminRealm|JsonResponse|null
    {
        $actor = $this->adminAuthentication->getActor();
        if ($data instanceof AdminRealmInput) {
            $input = $this->references(
                new RealmInput($data->name, $data->type, $data->behaviour, null, $data->role, $data->serializationGroup),
                ['plainPassword' => $data->plainPassword, 'users' => $data->users],
            );

            return AdminDryRun::run(
                $context,
                fn () => $this->realmManager->checkCreate($actor, $input),
                fn () => AdminRealm::fromEntity($this->realmManager->create($actor, $input)),
            );
        }
        if (!$data instanceof AdminRealm) {
            throw new \LogicException(\sprintf('Expected %s or %s.', AdminRealmInput::class, AdminRealm::class));
        }
        $realm = $data->getEntity();
        if ($operation instanceof DeleteOperationInterface) {
            return AdminDryRun::run(
                $context,
                fn () => $this->realmManager->checkDelete($actor, $realm),
                function () use ($actor, $realm): null {
                    $this->realmManager->delete($actor, $realm);

                    return null;
                },
            );
        }
        $patch = AdminMergePatch::body($context['request'] ?? null);
        $input = $this->references(
            $this->mergePatch->apply(RealmInput::fromRealm($realm), $patch, self::FIELDS),
            array_intersect_key($patch, ['plainPassword' => true, 'users' => true]),
        );

        return AdminDryRun::run(
            $context,
            fn () => $this->realmManager->checkUpdate($actor, $realm, $input),
            fn () => AdminRealm::fromEntity($this->realmManager->update($actor, $realm, $input)),
        );
    }

    /**
     * Sets the given `plainPassword` (string or null) and `users` (user ids), trims the name and sets a blank role or
     * serialization group to null, as the back-office form does.
     *
     * @param array<string, mixed> $references
     */
    private function references(RealmInput $input, array $references): RealmInput
    {
        if (\array_key_exists('plainPassword', $references)) {
            $password = $references['plainPassword'];
            // The invalid value is not attached to the violation: it may be a password.
            $input->plainPassword = null === $password || \is_string($password) ? $password : throw self::invalid('plainPassword', 'This value should be of type string|null.');
        }
        if (\array_key_exists('users', $references)) {
            $ids = $references['users'];
            if (!\is_array($ids) || !array_is_list($ids)) {
                throw self::invalid('users', 'This value should be of type list<int>.');
            }
            $input->users = new ArrayCollection(array_map(function (mixed $id): User {
                if (!\is_int($id)) {
                    throw self::invalid('users', 'This value should be of type list<int>.');
                }

                return $this->userRepository->find($id) ?? throw new NotFoundHttpException(\sprintf('User %d not found.', $id));
            }, $ids));
        }
        $input->name = trim($input->name);
        $input->role = self::text($input->role);
        $input->serializationGroup = self::text($input->serializationGroup);

        return $input;
    }

    private static function text(?string $text): ?string
    {
        $text = null !== $text ? trim($text) : null;

        return '' !== $text ? $text : null;
    }

    private static function invalid(string $path, string $message): ValidationException
    {
        return new ValidationException(new ConstraintViolationList([new ConstraintViolation($message, null, [], null, $path, null)]));
    }
}
