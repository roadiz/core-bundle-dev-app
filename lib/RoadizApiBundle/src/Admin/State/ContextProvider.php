<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use RZ\Roadiz\ApiBundle\Admin\Listing\AdminListingRegistry;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminContext;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Backoffice\BackofficeMenuEntry;
use RZ\Roadiz\CoreBundle\Backoffice\BackofficeMenuProviderInterface;
use RZ\Roadiz\CoreBundle\Bag\Settings;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\TwigExtension\RoadizExtension;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * `GET /api/admin/context`: identity, features and URL rules of the website, and the menu entries of every
 * BackofficeMenuProviderInterface the token holds a role for, labelled in the language of the user.
 *
 * @implements ProviderInterface<AdminContext>
 *
 * @internal
 */
final readonly class ContextProvider implements ProviderInterface
{
    /** Feature => optional bundle providing it. */
    private const array FEATURES = [
        'rozier' => 'RoadizRozierBundle',
        'solr' => 'RoadizSolrBundle',
        'twoFactor' => 'RoadizTwoFactorBundle',
        'users' => 'RoadizUserBundle',
    ];

    /**
     * @param array<string, class-string>               $bundles
     * @param iterable<BackofficeMenuProviderInterface> $menuProviders
     */
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private ActorAuthorizationChecker $authorizationChecker,
        private AdminListingRegistry $listings,
        private Settings $settings,
        private TranslatorInterface $translator,
        #[Autowire(param: 'kernel.bundles')]
        private array $bundles,
        #[Autowire(param: 'roadiz_core.force_locale')]
        private bool $forceLocale,
        #[Autowire(param: 'roadiz_core.force_locale_with_url_aliases')]
        private bool $forceLocaleWithUrlAliases,
        #[AutowireIterator(BackofficeMenuProviderInterface::TAG)]
        private iterable $menuProviders,
    ) {
    }

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): AdminContext
    {
        $user = $this->adminAuthentication->getUser();
        $name = $this->settings->get('site_name', null);
        $mainColor = $this->settings->get('main_color', null);
        $entries = [];
        foreach ($this->menuProviders as $provider) {
            foreach ($provider->getMenuEntries() as $entry) {
                $entries[] = $entry;
            }
        }

        return new AdminContext(
            $user,
            [
                'name' => \is_string($name) && '' !== $name ? $name : null,
                'mainColor' => RoadizExtension::isSafeCssColorValue($mainColor) ? $mainColor : null,
            ],
            array_map(fn (string $bundle) => isset($this->bundles[$bundle]), self::FEATURES),
            ['forceLocale' => $this->forceLocale, 'forceLocaleWithUrlAliases' => $this->forceLocaleWithUrlAliases],
            $this->menu($entries, $this->adminAuthentication->getActor(), $user->getLocale()),
        );
    }

    /**
     * @param list<BackofficeMenuEntry> $entries
     *
     * @return list<array{key: string, label: string, listing: string|null, filters: \ArrayObject<string, mixed>, link: string|null, children: list<array<string, mixed>>}>
     */
    private function menu(array $entries, Actor $actor, ?string $locale): array
    {
        $menu = [];
        $keys = [];
        foreach ($entries as $entry) {
            // Before the roles: an entry replaced by another provider never shows up for the users the new one excludes.
            if (isset($keys[$entry->key])) {
                continue;
            }
            $keys[$entry->key] = true;
            if (!$this->isGranted($entry, $actor)) {
                continue;
            }
            $children = $this->menu($entry->children, $actor, $locale);
            if ([] === $children && null === $entry->listing && null === $entry->link && [] !== $entry->children) {
                // A section whose every child is hidden.
                continue;
            }
            $readable = null !== $entry->listing
                && true === $this->listings->get(...explode('::', $entry->listing, 2))?->isGranted($actor);
            $menu[] = [
                'key' => $entry->key,
                'label' => $this->translator->trans($entry->label, locale: $locale),
                'listing' => $readable ? $entry->listing : null,
                'filters' => new \ArrayObject($readable ? $entry->filters : []),
                'link' => $entry->link,
                'children' => $children,
            ];
        }

        return $menu;
    }

    private function isGranted(BackofficeMenuEntry $entry, Actor $actor): bool
    {
        return [] === $entry->roles
            || array_any($entry->roles, fn (string $role) => $this->authorizationChecker->isGranted($actor, $role));
    }
}
