<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * A back-office account (`/api/admin/users`), personal data: identifiers, details, account state, direct roles,
 * groups and chroot. Passwords, confirmation tokens and two-factor secrets are never exposed.
 */
final readonly class AdminUser implements AdminResourceInterface
{
    /**
     * @param list<string>                          $roles
     * @param list<array{id: int, name: string}>    $groups
     * @param array{id: int, nodeName: string}|null $chroot
     */
    public function __construct(
        private User $user,
        public int $id,
        /** Login identifier, unique. */
        public string $username,
        /** Unique, receives the invitation and password reset links. */
        public ?string $email,
        /** Back-office language (`en`, `fr`), null for the site default. */
        public ?string $locale,
        public ?string $publicName,
        public ?string $firstName,
        public ?string $lastName,
        public ?string $company,
        public ?string $pictureUrl,
        /** Whether the account has a password: false for an invited or single sign-on account. */
        public bool $hasPassword,
        public bool $enabled,
        public bool $locked,
        public ?\DateTime $expiresAt,
        public ?\DateTime $credentialsExpiresAt,
        /** Not part of the ETag. */
        public ?\DateTime $lastLogin,
        /** Roles given to the user itself, groups excepted. */
        public array $roles,
        /** Groups of the user, sorted by name. */
        public array $groups,
        /** Node chroot of the user: only this node and its descendants are readable to it. */
        public ?array $chroot,
        public ?\DateTime $createdAt,
        public ?\DateTime $updatedAt,
    ) {
    }

    public static function fromEntity(User $user): self
    {
        $groups = array_map(fn (Group $group) => ['id' => (int) $group->getId(), 'name' => $group->getName()], $user->getGroups()->toArray());
        usort($groups, fn (array $a, array $b) => [$a['name'], $a['id']] <=> [$b['name'], $b['id']]);
        $chroot = $user->getChroot();

        return new self(
            $user,
            $user->getId() ?? throw new \LogicException('Only persisted users are exposed.'),
            $user->getUsername(),
            $user->getEmail(),
            $user->getLocale(),
            $user->getPublicName(),
            $user->getFirstName(),
            $user->getLastName(),
            $user->getCompany(),
            $user->getPictureUrl(),
            '' !== $user->getPassword(),
            $user->isEnabled(),
            $user->isLocked(),
            $user->getExpiresAt(),
            $user->getCredentialsExpiresAt(),
            $user->getLastLogin(),
            array_values($user->getUserRoles()),
            $groups,
            null !== $chroot ? ['id' => (int) $chroot->getId(), 'nodeName' => $chroot->getNodeName()] : null,
            $user->getCreatedAt(),
            $user->getUpdatedAt(),
        );
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): User
    {
        return $this->user;
    }
}
