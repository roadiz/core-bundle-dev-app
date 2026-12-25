<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Importer;

use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Repository\GroupRepository;
use RZ\Roadiz\CoreBundle\Serializer\Normalizer\GroupNormalizer;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class GroupsImporter implements EntityImporterInterface
{
    private const string SUPERADMIN = 'ROLE_SUPERADMIN';

    public function __construct(
        private SerializerInterface $serializer,
        private ?GroupRepository $groupRepository = null,
        private ?TranslatorInterface $translator = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    #[\Override]
    public function supports(string $entityClass): bool
    {
        return Group::class === $entityClass;
    }

    /**
     * What import() skips by default, to show before running it.
     *
     * @return list<string> translated messages
     */
    public function getWarnings(string $serializedData): array
    {
        return array_map(
            fn (Group $group): string => $this->translator?->trans('group.%group%.import.superadmin_skipped', ['%group%' => $group->getName()]) ?? $group->getName(),
            array_values($this->findGroupsKeptFromSuperAdmin(\json_decode($serializedData, true)))
        );
    }

    /**
     * @param bool $grantSuperAdmin whether ROLE_SUPERADMIN is given to existing groups having members who are not
     *                              superadmins, once a superadmin has decided it. By default the role is skipped, with
     *                              a warning: nobody decides in a console import.
     */
    #[\Override]
    public function import(string $serializedData, bool $grantSuperAdmin = false): bool
    {
        if (!$grantSuperAdmin) {
            foreach ($this->getWarnings($serializedData) as $warning) {
                $this->logger?->warning($warning);
            }
            $serializedData = $this->withoutSkippedRoles($serializedData);
        }

        $this->serializer->deserialize(
            $serializedData,
            Group::class.'[]',
            'json',
            [
                'groups' => ['group:import'],
                GroupNormalizer::PERSIST_NEW_ENTITIES => true,
            ]
        );

        return true;
    }

    private function withoutSkippedRoles(string $serializedData): string
    {
        $entries = \json_decode($serializedData, true);
        $keptGroups = $this->findGroupsKeptFromSuperAdmin($entries);
        if ([] === $keptGroups) {
            return $serializedData;
        }
        foreach (array_keys($keptGroups) as $index) {
            $entries[$index]['roles'] = array_values(array_filter(
                $entries[$index]['roles'],
                fn (mixed $role): bool => self::SUPERADMIN !== $role
            ));
        }

        return \json_encode($entries, \JSON_THROW_ON_ERROR);
    }

    /**
     * @param mixed $entries decoded import file
     *
     * @return array<Group> existing groups by index of their entry
     */
    private function findGroupsKeptFromSuperAdmin(mixed $entries): array
    {
        $groups = [];
        foreach (\is_array($entries) ? $entries : [] as $index => $entry) {
            if (
                !\is_array($entry)
                || !\is_string($entry['name'] ?? null)
                || !\is_array($entry['roles'] ?? null)
                || !\in_array(self::SUPERADMIN, $entry['roles'], true)
            ) {
                continue;
            }
            $group = $this->groupRepository?->findOneByName($entry['name']);
            if (
                null !== $group
                && !\in_array(self::SUPERADMIN, $group->getRoles(), true)
                && $this->hasMemberNotSuperAdmin($group)
            ) {
                $groups[$index] = $group;
            }
        }

        return $groups;
    }

    private function hasMemberNotSuperAdmin(Group $group): bool
    {
        foreach ($this->groupRepository?->findMembers($group) ?? [] as $member) {
            if (!$member->isSuperAdmin()) {
                return true;
            }
        }

        return false;
    }
}
