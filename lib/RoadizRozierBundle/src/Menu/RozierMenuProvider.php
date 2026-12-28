<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Menu;

use RZ\Roadiz\CoreBundle\Backoffice\BackofficeMenuEntry;
use RZ\Roadiz\CoreBundle\Backoffice\BackofficeMenuProviderInterface;
use RZ\Roadiz\CoreBundle\Entity\Attribute;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Entity\Redirection;
use RZ\Roadiz\CoreBundle\Entity\Setting;
use RZ\Roadiz\CoreBundle\Entity\SettingGroup;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Entity\Webhook;
use RZ\Roadiz\RozierBundle\RozierServiceRegistry;
use Symfony\Component\Routing\Exception\ExceptionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Describes the entries of `roadiz_rozier.entries`, as displayed in the Rozier menu, to the clients of the
 * administration API.
 *
 * The listing of an entry is its `listing` option or, for a page of Rozier, the one showing the same items (LISTINGS).
 */
final readonly class RozierMenuProvider implements BackofficeMenuProviderInterface
{
    /** Rozier route => listing and its filters. */
    private const array LISTINGS = [
        'nodesHomePage' => [Node::class, []],
        'nodesHomeDraftPage' => [Node::class, ['status' => ['draft']]],
        'nodesHomePendingPage' => [Node::class, ['status' => ['pending']]],
        'nodesHomeArchivedPage' => [Node::class, ['status' => ['archived']]],
        'nodesHomeDeletedPage' => [Node::class, ['status' => ['deleted']]],
        'nodesHomeShadowPage' => [Node::class, ['shadow' => 'true']],
        'searchNodePage' => [Node::class, []],
        'documentsHomePage' => [Document::class, []],
        'documentsPrivateHomePage' => [Document::class, ['private' => 'true']],
        'documentsUnusedPage' => [Document::class, ['orphan' => 'true']],
        'documentsDuplicatesPage' => [Document::class, ['duplicate' => 'true']],
        'tagsHomePage' => [Tag::class, []],
        'attributesHomePage' => [Attribute::class, []],
        'redirectionsHomePage' => [Redirection::class, []],
        'webhooksHomePage' => [Webhook::class, []],
        'realmsHomePage' => [Realm::class, []],
        'usersHomePage' => [User::class, []],
        'groupsHomePage' => [Group::class, []],
        'customFormsHomePage' => [CustomForm::class, []],
        'settingsHomePage' => [Setting::class, []],
        'settingGroupsHomePage' => [SettingGroup::class, []],
    ];

    public function __construct(
        private RozierServiceRegistry $rozier,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    #[\Override]
    public function getMenuEntries(): iterable
    {
        foreach ($this->rozier->getBackofficeMenuEntries() as $key => $entry) {
            $children = [];
            foreach ($entry['subentries'] as $childKey => $child) {
                // Replaced by the setting groups shown in the menu, as in admin_menu.html.twig.
                $children = 'setting.groups.dynamic' === $child['name']
                    ? [...$children, ...$this->settingGroups($child['roles'])]
                    : [...$children, $this->entry($childKey, $child)];
            }

            yield $this->entry($key, $entry, $children);
        }
    }

    /**
     * @param array{name: string, route: string|null, path: string|null, roles: list<string>, listing: string|null, filters: array<string, mixed>} $entry
     * @param list<BackofficeMenuEntry>                                                                                                            $children
     */
    private function entry(int|string $key, array $entry, array $children = []): BackofficeMenuEntry
    {
        [$listing, $filters] = null !== $entry['listing']
            ? [$entry['listing'], $entry['filters']]
            : self::LISTINGS[$entry['route'] ?? ''] ?? [null, []];

        return new BackofficeMenuEntry(
            \is_int($key) ? $entry['name'] : $key,
            $entry['name'],
            array_values($entry['roles']),
            $listing,
            $filters,
            $entry['path'] ?? (null !== $entry['route'] ? $this->link($entry['route']) : null),
            $children,
        );
    }

    /**
     * @param array<string> $roles
     *
     * @return list<BackofficeMenuEntry>
     */
    private function settingGroups(array $roles): array
    {
        return array_values(array_map(fn (SettingGroup $group) => new BackofficeMenuEntry(
            'setting_group_'.$group->getId(),
            $group->getName(),
            array_values($roles),
            Setting::class,
            ['group' => (string) $group->getId()],
            $this->link('settingGroupsSettingsPage', ['settingGroupId' => $group->getId()]),
        ), $this->rozier->getSettingGroups()));
    }

    /**
     * Null when the project does not import the route: the entry stays usable without its page.
     *
     * @param array<string, mixed> $parameters
     */
    private function link(string $route, array $parameters = []): ?string
    {
        try {
            return $this->urlGenerator->generate($route, $parameters);
        } catch (ExceptionInterface) {
            return null;
        }
    }
}
